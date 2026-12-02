<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\Supplier\Driver;

use App\Enum\Operator;
use App\Network\HttpClient;
use App\Supplier\CallbackResult;
use App\Supplier\CancelResult;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\SupportsCancel;
use App\Supplier\UnclearResultException;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * 盈蜂核销话费接口，文档见 docs/盈蜂核销话费接口文档.md（最后是对接方式、结果判定表和待确认事项）。只接话费：充值、查单、回调、撤单；
 * 上游没有余额和商品列表接口。
 *
 * - orderid 传提交单号 attempt_no，tel 传手机号，money 传面值，teltype 按运营商（1 电信 2 移动 3 联通），notify 传自动生成的回调地址；
 * - timeout（话单过期时间，秒，上游按它区分快充、慢充等话单类型）取**供应商商品编码**，编码不是正整数时用后台配的默认过期时间；
 *   ordertype、telname 不传；
 * - 签名：参与签名的参数按名 ASCII 升序拼 k=v&...，末尾拼 &key=密钥，md5 小写，sign 不参与；
 * - 下单 code=200 受理；400、40000～40005（参数缺失、商户问题、余额不足、IP、签名）判失败换下一家；500 / 520 / 522 等网络问题、
 *   其他 code、没拿到返回转异常人工处理（文档要求按查单结果处理）；
 * - 查单 data：1 成功，2 失败，0 充值中；3 订单不存在（文档：上传失败，可以重提或失败给下级）提交满 2 分钟判失败，不满只记录；
 * - 回调 status：1 成功，2 已退款、3 已超时 / 已失败判失败，0 和其他处理中；订单已经成功后又来「已退款」转异常人工处理；回 success。
 * - 撤单 /api/v2/order/audit/cancel（mchid + orderid）：code=200 只是受理（最终以话单回调为准），5xx 网络问题拿不准，其他是拒绝；
 */
class YingfengDriver implements SupplierDriverInterface, SupportsCancel
{
    private const PATH_ADD = '/api/v2/order/audit/add';

    private const PATH_QUERY = '/api/v2/order/audit/query';

    private const PATH_CANCEL = '/api/v2/order/audit/cancel';

    private const CODE_OK = '200';

    /** 下单明确失败（没建单）的 code：参数缺失、商户不存在 / 已禁用、余额不足、IP 白名单、签名 */
    private const FAILED_CODES = ['400', '40000', '40001', '40002', '40003', '40004', '40005'];

    /** 运营商编码 */
    private const TEL_TYPES = ['ctcc' => '1', 'cmcc' => '2', 'cucc' => '3'];

    /** 查不到订单时，提交满多少秒才判失败 */
    private const NOT_FOUND_FAIL_AFTER = 120;

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'yingfeng';
    }

    public function name(): string
    {
        return '盈蜂核销（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口域名', 'type' => 'text', 'required' => true, 'placeholder' => 'http://上游域名（不含 /api/v2）'],
            ['key' => 'mchid', 'label' => '商户 ID', 'type' => 'text', 'required' => true],
            ['key' => 'key', 'label' => '商户密钥', 'type' => 'secret', 'required' => true],
            ['key' => 'default_timeout', 'label' => '默认话单过期时间（秒）', 'type' => 'text', 'required' => false, 'placeholder' => '供应商商品编码不是秒数时用，如 86400（慢充）'],
            ['key' => 'format', 'label' => '提交方式', 'type' => 'select', 'required' => false, 'options' => [
                ['value' => 'form', 'label' => '表单（默认）'],
                ['value' => 'json', 'label' => 'JSON'],
            ]],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $telType = self::TEL_TYPES[$request->operator] ?? null;
        if ($telType === null) {
            return RechargeResult::failed('上游不支持这个运营商：' . (Operator::tryFrom($request->operator)?->label() ?? $request->operator));
        }
        $timeout = self::timeout($request->externalCode, $request->config['default_timeout'] ?? '');
        if ($timeout === null) {
            return RechargeResult::failed('没有配置话单过期时间：供应商商品编码要填过期秒数，或在供应商里配默认过期时间');
        }
        [$sent, $response] = $this->call($request->config, self::PATH_ADD, [
            'mchid' => $request->config['mchid'] ?? '',
            'tel' => $request->mobile,
            'teltype' => $telType,
            'orderid' => $request->attemptNo,
            'money' => (string) $request->faceValue,
            'timeout' => $timeout,
            'notify' => $request->config['notify_url'] ?? '',
            'rand' => (string) random_int(100000, 999999),
        ], 10.0);
        $reply = $this->decode($response);
        if ($reply === null || ($reply['code'] !== self::CODE_OK && ! in_array($reply['code'], self::FAILED_CODES, true))) {
            // 文档：500 / 520 / 522 等网络问题按异常处理，以查单结果为准
            return RechargeResult::callFailed('下单没有拿到明确结果，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] !== self::CODE_OK) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        // 受理成功，结果以回调或查单为准
        return RechargeResult::processing($request->supplierOrderNo, null, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, [
            'mchid' => $request->config['mchid'] ?? '',
            'orderid' => $request->attemptNo,
        ]);
        $reply = $this->decode($response);
        $state = $reply !== null && $reply['code'] === self::CODE_OK && is_scalar($reply['data'] ?? null) ? trim((string) $reply['data']) : null;

        return match ($state) {
            '1' => RechargeResult::success($request->supplierOrderNo, null, $sent, $response['body']),
            // 查单的「充值失败」也可能是成功后退款，已经成功的转异常人工处理
            '2' => RechargeResult::failed('上游充值失败', $request->supplierOrderNo, $sent, $response['body'])->asAbnormalIfSucceeded(),
            '0' => RechargeResult::processing($request->supplierOrderNo, null, $sent, $response['body']),
            '3' => $this->notFound($request, $sent, $response),
            default => RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']),
        };
    }

    /**
     * 撤单：code=200 受理（最终以回调 / 查单为准），500 / 520 / 522 等网络问题和没拿到返回拿不准，其他 code 是拒绝。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_CANCEL, [
            'mchid' => $request->config['mchid'] ?? '',
            'orderid' => $request->attemptNo,
        ]);
        $reply = $this->decode($response);
        if ($reply === null || str_starts_with($reply['code'], '5')) {
            return CancelResult::unclear('撤单没拿到上游明确答复：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return $reply['code'] === self::CODE_OK
            ? CancelResult::accepted($this->describe($reply, $response), $sent, $response['body'])
            : CancelResult::rejected($this->describe($reply, $response), $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $raw = (string) $request->getBody();
        $params = json_decode($raw, true);
        if (! is_array($params)) {
            $params = $request->getParsedBody();
        }
        if (! is_array($params)) {
            return new CallbackResult(false, 'fail');
        }
        $given = is_string($params['sign'] ?? null) ? strtolower(trim($params['sign'])) : '';
        $key = $config['key'] ?? '';
        if ($given === '' || $key === '' || ! self::callbackSignMatches($params, $key, $given)) {
            return new CallbackResult(false, 'fail');
        }
        if (($config['mchid'] ?? '') !== '' && is_scalar($params['mchid'] ?? null) && (string) $params['mchid'] !== $config['mchid']) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['orderid'] ?? null) ? trim((string) $params['orderid']) : '';
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        $orderNo = is_scalar($params['platform_orderid'] ?? null) && trim((string) $params['platform_orderid']) !== '' ? trim((string) $params['platform_orderid']) : null;
        $payNo = is_scalar($params['pay_orderid'] ?? null) ? trim((string) $params['pay_orderid']) : '';
        $status = is_scalar($params['status'] ?? null) ? trim((string) $params['status']) : '';
        $result = match ($status) {
            '1' => RechargeResult::success($orderNo, $payNo === '' ? null : mb_substr("官方支付号：{$payNo}", 0, 255), null, $raw),
            // 已退款：订单已经成功的不退款，转异常人工处理（2026-12-01 定）
            '2' => RechargeResult::failed('上游已退款', $orderNo, null, $raw)->asAbnormalIfSucceeded(),
            '3' => RechargeResult::failed('上游已超时 / 已失败', $orderNo, null, $raw),
            default => RechargeResult::processing($orderNo, null, null, $raw),
        };

        return new CallbackResult(true, 'success', $attemptNo, $orderNo, $result);
    }

    public function balance(array $config): ?string
    {
        // 上游没有余额接口
        return null;
    }

    /**
     * 文档「统一签名方式」：sign 不参与，参数按名 ASCII 升序拼 k=v&...，末尾拼 &key=商户密钥，md5 小写。
     *
     * @param array<string, mixed> $params 参与签名的参数
     */
    public static function sign(array $params, string $key): string
    {
        unset($params['sign']);
        $pairs = [];
        foreach ($params as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $pairs[(string) $name] = (string) $value;
            }
        }
        ksort($pairs, SORT_STRING);
        $parts = [];
        foreach ($pairs as $name => $value) {
            $parts[] = $name . '=' . $value;
        }
        $parts[] = 'key=' . $key;

        return md5(implode('&', $parts));
    }

    /**
     * 话单过期时间：供应商商品编码是正整数就用它，否则用后台配的默认值；都没有返回 null。
     */
    public static function timeout(string $externalCode, string $default): ?string
    {
        foreach ([trim($externalCode), trim($default)] as $value) {
            if (preg_match('/^[1-9]\d{0,8}$/', $value) === 1) {
                return $value;
            }
        }

        return null;
    }

    /**
     * 回调验签：文档说空字符串也参与签名，但成功时才有的 pay_orderid 可能是空的；带空值、去掉空值两种都认。
     *
     * @param array<string, mixed> $params
     */
    private static function callbackSignMatches(array $params, string $key, string $given): bool
    {
        $nonEmpty = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        foreach ([$params, $nonEmpty] as $candidate) {
            if (hash_equals(self::sign($candidate, $key), $given)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 查单「订单不存在」：文档说是上传失败，可以重提或失败给下级；提交不满 2 分钟只记录，防下单请求还在路上。
     *
     * @param array{status: int, body: string} $response
     */
    private function notFound(RechargeRequest $request, string $sent, array $response): RechargeResult
    {
        if ($request->submittedAt !== null && time() - $request->submittedAt >= self::NOT_FOUND_FAIL_AFTER) {
            return RechargeResult::failed('查单：上游订单不存在（已提交满 2 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
        }

        return RechargeResult::processing($request->supplierOrderNo, '查单：上游订单不存在（提交不满 2 分钟，只记录）', $sent, $response['body'])->asNotFound();
    }

    /**
     * 带签名 POST（表单或 JSON，看后台配置）。
     *
     * @param array<string, string> $config
     * @param array<string, string> $params 参与签名的参数
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $params, float $timeout = 5.0): array
    {
        $sent = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $payload = $params + ['sign' => self::sign($params, $config['key'] ?? '')];
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = ($config['format'] ?? '') === 'json'
                ? $this->http->postJson($url, $payload, $timeout)
                : $this->http->postForm($url, $payload, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 返回 JSON 且有 code 才算拿到返回（code 是字符串，统一成字符串）。
     *
     * @param array{status: int, body: string} $response
     * @return null|array<string, mixed>
     */
    private function decode(array $response): ?array
    {
        $body = json_decode($response['body'], true);
        if (! is_array($body) || ! is_scalar($body['code'] ?? null) || trim((string) $body['code']) === '') {
            return null;
        }
        $body['code'] = trim((string) $body['code']);

        return $body;
    }

    /**
     * @param null|array<string, mixed> $reply
     * @param array{status: int, body: string} $response
     */
    private function describe(?array $reply, array $response): string
    {
        if ($reply === null) {
            return 'HTTP ' . $response['status'] . ' ' . mb_substr($response['body'], 0, 100);
        }

        return '[' . $reply['code'] . '] ' . (is_scalar($reply['msg'] ?? null) ? trim((string) $reply['msg']) : '');
    }
}
