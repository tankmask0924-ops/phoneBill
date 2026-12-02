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

use App\Network\HttpClient;
use App\Supplier\CallbackResult;
use App\Supplier\CancelResult;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\SupportsCancel;
use App\Supplier\UnclearResultException;
use DateTimeImmutable;
use DateTimeZone;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 智界奕充值接口，文档见 docs/智界奕.md（最后是对接方式、结果判定表和待确认事项）。只接话费：下单、查单、余额、回调、撤单（拦截充值）；
 * 不接退单、短信验证，上游没有商品列表接口。
 *
 * - mchOrderNo 传提交单号 attempt_no，productId 传供应商商品编码（面额编码或面额 ID），account 传手机号，
 *   money 传面值（元），notifyUrl 传自动生成的回调地址；num 不传（话费直充）；
 * - 全部接口表单 POST、返回 JSON；签名：去掉 sign、notifyUrl 和空值，按名 ASCII 升序拼 k=v&...，末尾拼 &key=密钥，md5 小写；
 *   回调同样验签（certificate 不参与）；
 * - 下单 code=1 受理；99 订单已存在、9999 系统异常按处理中（文档要求查单，不能判失败）；其他 code 判失败换下一家；
 *   网络异常、返回无法解析或没有 code 转异常人工处理；
 * - 查单 / 回调 status 2 成功、3 失败、其他处理中（文档要求卡单）；查单 code=3 订单不存在：提交满 2 分钟判失败（文档说下单
 *   2 分钟后可以安全置失败），不满只记录；createTime 传提交时间（北京时间）；其他 code 只记录。
 * - 撤单走拦截充值 /stopOrder（mchOrderNo + createTime，同查单）：code=1 且 stop_status=1 算受理，不一定拦截成功，结果等回调 / 查单；
 */
class ZhijieyiDriver implements SupplierDriverInterface, SupportsCancel
{
    private const PATH_CREATE = '/create';

    private const PATH_QUERY = '/queryOrder';

    private const PATH_BALANCE = '/queryBalance';

    private const PATH_STOP = '/stopOrder';

    private const CODE_OK = '1';

    /** 查单：订单不存在 */
    private const CODE_NOT_FOUND = '3';

    /** 下单：订单已存在（商户订单号重复），上游已有这笔单 */
    private const CODE_DUPLICATE = '99';

    /** 下单：系统异常，文档要求主动查单，不能直接失败 */
    private const CODE_SYSTEM_ERROR = '9999';

    private const STATUS_SUCCESS = '2';

    private const STATUS_FAILED = '3';

    /** 查不到订单时，提交满多少秒才判失败 */
    private const NOT_FOUND_FAIL_AFTER = 120;

    /** 不参与签名的参数 */
    private const UNSIGNED = ['sign', 'notifyUrl', 'certificate'];

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'zhijieyi';
    }

    public function name(): string
    {
        return '智界奕（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口地址', 'type' => 'text', 'required' => true, 'placeholder' => 'https://api.zhijieyi.com'],
            ['key' => 'mch_id', 'label' => '商户 ID（mchId）', 'type' => 'text', 'required' => true],
            ['key' => 'key', 'label' => '商户秘钥', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_CREATE, [
            'mchOrderNo' => $request->attemptNo,
            'money' => (string) $request->faceValue,
            'productId' => $request->externalCode,
            'account' => $request->mobile,
            'notifyUrl' => $request->config['notify_url'] ?? '',
        ], 10.0);
        $reply = $this->decode($response['body']);
        if ($reply === null) {
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] === self::CODE_DUPLICATE || $reply['code'] === self::CODE_SYSTEM_ERROR) {
            return RechargeResult::processing($request->supplierOrderNo, '上游没给明确结果，按处理中等查单：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] !== self::CODE_OK) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }
        $data = is_array($reply['data'] ?? null) ? $reply['data'] : [];

        // 创单成功，结果以回调或查单为准
        return RechargeResult::processing($this->orderNo($data) ?? $request->supplierOrderNo, null, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        $submittedAt = $request->submittedAt ?? time();
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, [
            'mchOrderNo' => $request->attemptNo,
            'createTime' => self::beijingTime($submittedAt),
        ]);
        $reply = $this->decode($response['body']);
        if ($reply !== null && $reply['code'] === self::CODE_NOT_FOUND) {
            $message = '查单：上游查不到这笔订单：' . $this->describe($reply, $response);
            if ($request->submittedAt !== null && time() - $request->submittedAt >= self::NOT_FOUND_FAIL_AFTER) {
                // 文档：下单 2 分钟后查不到可以安全置为失败
                return RechargeResult::failed($message . '（已提交满 2 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
            }

            return RechargeResult::processing($request->supplierOrderNo, $message . '（提交不满 2 分钟，只记录）', $sent, $response['body'])->asNotFound();
        }
        $order = $reply !== null && $reply['code'] === self::CODE_OK && is_array($reply['data'] ?? null) ? $reply['data'] : null;
        if ($order === null || ! is_scalar($order['mchOrderNo'] ?? null) || (string) $order['mchOrderNo'] !== $request->attemptNo) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    /**
     * 撤单（拦截充值）：code=1 且 stop_status=1 受理（不一定拦得住，结果以回调 / 查单为准），9999 和没拿到返回拿不准，其他是拒绝。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_STOP, [
            'mchOrderNo' => $request->attemptNo,
            'createTime' => self::beijingTime($request->submittedAt ?? time()),
        ]);
        $reply = $this->decode($response['body']);
        if ($reply === null || $reply['code'] === self::CODE_SYSTEM_ERROR) {
            return CancelResult::unclear('撤单没拿到上游明确答复：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        $stopStatus = is_array($reply['data'] ?? null) ? ($reply['data']['stop_status'] ?? null) : ($reply['stop_status'] ?? null);
        if ($reply['code'] === self::CODE_OK && is_scalar($stopStatus) && (string) $stopStatus === '1') {
            return CancelResult::accepted($this->describe($reply, $response), $sent, $response['body']);
        }

        return CancelResult::rejected($this->describe($reply, $response), $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $raw = (string) $request->getBody();
        $params = $request->getParsedBody();
        if (! is_array($params) || $params === []) {
            $params = json_decode($raw, true);
        }
        if (! is_array($params)) {
            return new CallbackResult(false, 'fail');
        }
        $given = is_string($params['sign'] ?? null) ? strtolower($params['sign']) : '';
        $key = $config['key'] ?? '';
        if ($given === '' || $key === '' || ! hash_equals(self::sign($params, $key), $given)) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['mchOrderNo'] ?? null) ? trim((string) $params['mchOrderNo']) : '';
        $orderNo = $this->orderNo($params);
        if ($attemptNo === '' && $orderNo === null) {
            return new CallbackResult(false, 'fail');
        }

        return new CallbackResult(true, 'success', $attemptNo === '' ? null : $attemptNo, $orderNo, $this->conclude($params, $orderNo, null, $raw));
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, self::PATH_BALANCE, []);
        $reply = $this->decode($response['body']);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_numeric($reply['data']['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return (string) $reply['data']['balance'];
    }

    /**
     * 文档「签名规范」：去掉 sign、notifyUrl、certificate 和空值，按名 ASCII 升序拼 k=v&...（值不做 URL 编码），
     * 末尾拼 &key=商户秘钥，md5 小写。
     *
     * @param array<string, mixed> $params
     */
    public static function sign(array $params, string $key): string
    {
        $pairs = [];
        foreach ($params as $name => $value) {
            if (in_array((string) $name, self::UNSIGNED, true) || ! is_scalar($value) || (string) $value === '') {
                continue;
            }
            $pairs[(string) $name] = (string) $value;
        }
        ksort($pairs, SORT_STRING);
        $parts = [];
        foreach ($pairs as $name => $value) {
            $parts[] = $name . '=' . $value;
        }
        $parts[] = 'key=' . $key;

        return strtolower(md5(implode('&', $parts)));
    }

    /**
     * 秒级时间戳转北京时间 Y-m-d H:i:s（查单的 createTime，不受服务器时区影响）。
     */
    public static function beijingTime(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 带上 mchId 和签名发表单 POST；空值不发。
     *
     * @param array<string, string> $config
     * @param array<string, string> $business
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $business, float $timeout = 5.0): array
    {
        $params = array_filter(['mchId' => $config['mch_id'] ?? ''] + $business, static fn (string $v) => $v !== '');
        $sent = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->postForm($url, $params + ['sign' => self::sign($params, $config['key'] ?? '')], $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 没有 code 算没拿到返回值；code 统一成字符串。
     *
     * @return null|array<string, mixed>
     */
    private function decode(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (! is_array($body) || ! is_scalar($body['code'] ?? null) || (string) $body['code'] === '') {
            return null;
        }
        $body['code'] = (string) $body['code'];

        return $body;
    }

    /**
     * 按 status 判定：2 成功，3 失败，其他处理中（文档要求卡单，不能置成功或失败）。
     *
     * @param array<string, mixed> $order
     */
    private function conclude(array $order, ?string $orderNo, ?string $sent, string $raw): RechargeResult
    {
        $status = is_scalar($order['status'] ?? null) ? trim((string) $order['status']) : '';

        return match ($status) {
            self::STATUS_SUCCESS => RechargeResult::success($orderNo, null, $sent, $raw),
            self::STATUS_FAILED => RechargeResult::failed('上游充值失败', $orderNo, $sent, $raw),
            default => RechargeResult::processing($orderNo, null, $sent, $raw),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function orderNo(array $data): ?string
    {
        return is_scalar($data['sysOrderNo'] ?? null) && trim((string) $data['sysOrderNo']) !== '' ? trim((string) $data['sysOrderNo']) : null;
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
