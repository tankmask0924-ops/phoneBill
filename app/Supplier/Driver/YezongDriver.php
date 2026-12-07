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
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\UnclearResultException;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 叶总（订单中控平台）开放 API，文档见 docs/叶总.md（最后是对接方式、结果判定表和待确认事项）。
 * 下单、查单、余额、回调，全部 POST JSON；上游没有撤单和商品列表接口。
 *
 * - out_order_no 传提交单号 attempt_no，product_code 传供应商商品编码（上游「产品大厅」的编码，面值、运营商由它决定），
 *   account 传手机号，notify_url 传自动生成的回调地址；上游 order_no 存为供应商订单号；
 * - 签名：去掉 sign，按名 ASCII 升序拼 k=v&...，末尾直接拼 ApiSecret（前面没有 &），md5 小写；空值不发；
 * - 下单 code=0 按 data.status 判定；4010 重复提交（上游复用原订单）按 data.status，没有就处理中；
 *   4001～4008（签名、时间戳、参数、账号、商品、授权、余额、黑名单）没建单，判失败换下一家；
 *   5000 系统异常、其他 code、没拿到返回转异常人工处理；
 * - status：success 成功，failed 失败，resold（已返销）失败、订单已经成功的转异常人工处理，recharging / aftersale 和其他处理中；
 * - 查单 4009 订单不存在：提交满 2 分钟判失败，不满只记录；
 * - 回调 POST JSON，同一套签名验签，回纯文本 OK。
 */
class YezongDriver implements SupplierDriverInterface
{
    private const PATH_CREATE = '/api/open/order/create';

    private const PATH_QUERY = '/api/open/order/query';

    private const PATH_BALANCE = '/api/open/balance/query';

    private const CODE_OK = '0';

    /** 同一 out_order_no 重复提交：上游复用首次的订单，绝不能当失败 */
    private const CODE_DUPLICATE = '4010';

    private const CODE_NOT_FOUND = '4009';

    /** 下单明确没建单的 code：签名、时间戳、缺参数、api_key 无效、商品无效、未授权、余额不足、黑名单 */
    private const FAILED_CODES = ['4001', '4002', '4003', '4004', '4005', '4006', '4007', '4008'];

    private const STATUS_SUCCESS = 'success';

    private const STATUS_FAILED = 'failed';

    /** 已返销：原成功订单被冲正，资金已退回上游余额 */
    private const STATUS_RESOLD = 'resold';

    /** 查不到订单时，提交满多少秒才判失败 */
    private const NOT_FOUND_FAIL_AFTER = 120;

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'yezong';
    }

    public function name(): string
    {
        return '叶总 订单中控（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口域名', 'type' => 'text', 'required' => true, 'placeholder' => 'http://上游域名（不含 /api/open）'],
            ['key' => 'api_key', 'label' => 'ApiKey', 'type' => 'text', 'required' => true],
            ['key' => 'api_secret', 'label' => 'ApiSecret', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_CREATE, [
            'product_code' => $request->externalCode,
            'account' => $request->mobile,
            'out_order_no' => $request->attemptNo,
            'notify_url' => $request->config['notify_url'] ?? '',
        ], 10.0);
        $reply = $this->decode($response);
        $code = $reply['code'] ?? null;
        if ($code === self::CODE_OK || $code === self::CODE_DUPLICATE) {
            $order = is_array($reply['data'] ?? null) ? $reply['data'] : [];
            $message = $code === self::CODE_DUPLICATE ? '上游订单号已存在（之前已提交过），按原订单处理' : null;

            return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body'], $message);
        }
        if ($reply !== null && in_array($code, self::FAILED_CODES, true)) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        // 5000 系统异常、其他 code、没拿到返回：不知道建没建单，转异常人工处理
        return RechargeResult::callFailed('下单没有拿到明确结果，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, ['out_order_no' => $request->attemptNo]);
        $reply = $this->decode($response);
        if ($reply !== null && $reply['code'] === self::CODE_NOT_FOUND) {
            $message = '查单：上游订单不存在：' . $this->describe($reply, $response);
            if ($request->submittedAt !== null && time() - $request->submittedAt >= self::NOT_FOUND_FAIL_AFTER) {
                return RechargeResult::failed($message . '（已提交满 2 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
            }

            return RechargeResult::processing($request->supplierOrderNo, $message . '（提交不满 2 分钟，只记录）', $sent, $response['body'])->asNotFound();
        }
        $order = $reply !== null && $reply['code'] === self::CODE_OK && is_array($reply['data'] ?? null) ? $reply['data'] : null;
        $outOrderNo = is_scalar($order['out_order_no'] ?? null) ? (string) $order['out_order_no'] : '';
        if ($order === null || $outOrderNo !== $request->attemptNo) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body']);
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
        $secret = $config['api_secret'] ?? '';
        if ($given === '' || $secret === '' || ! self::callbackSignMatches($params, $secret, $given)) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['out_order_no'] ?? null) ? trim((string) $params['out_order_no']) : '';
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        $orderNo = $this->orderNo($params);

        return new CallbackResult(true, 'OK', $attemptNo, $orderNo, $this->conclude($params, $orderNo, null, $raw));
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, self::PATH_BALANCE, []);
        $reply = $this->decode($response);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_numeric($reply['data']['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return (string) $reply['data']['balance'];
    }

    /**
     * 文档第 3 节：去掉 sign，按名 ASCII 升序拼 k=v&...，末尾直接拼 ApiSecret（前面没有 &），md5 小写。
     *
     * @param array<string, mixed> $params
     */
    public static function sign(array $params, string $secret): string
    {
        unset($params['sign']);
        $pairs = [];
        foreach ($params as $name => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            if (is_scalar($value) || $value === null) {
                $pairs[(string) $name] = (string) $value;
            }
        }
        ksort($pairs, SORT_STRING);
        $parts = [];
        foreach ($pairs as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        return md5(implode('&', $parts) . $secret);
    }

    /**
     * 回调验签：文档示例是全部字段（除 sign）参与；没说空值（比如失败时的 voucher）怎么算，带空值、去掉空值两种都认。
     *
     * @param array<string, mixed> $params
     */
    private static function callbackSignMatches(array $params, string $secret, string $given): bool
    {
        $nonEmpty = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        foreach ([$params, $nonEmpty] as $candidate) {
            if (hash_equals(self::sign($candidate, $secret), $given)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 按订单 status 判定：success 成功，failed 失败，resold 已返销（失败；已经成功的转异常人工处理），
     * recharging（处理中）、aftersale（售后中，非终态）和其他都是处理中。
     *
     * @param array<string, mixed> $order
     */
    private function conclude(array $order, ?string $orderNo, ?string $sent, string $raw, ?string $message = null): RechargeResult
    {
        $status = is_scalar($order['status'] ?? null) ? strtolower(trim((string) $order['status'])) : '';
        if ($status === self::STATUS_SUCCESS) {
            $voucher = is_scalar($order['voucher'] ?? null) ? trim((string) $order['voucher']) : '';

            return RechargeResult::success($orderNo, $voucher === '' ? $message : mb_substr("凭证：{$voucher}", 0, 255), $sent, $raw);
        }
        if ($status === self::STATUS_FAILED) {
            $reason = is_scalar($order['msg'] ?? null) ? trim((string) $order['msg']) : '';

            return RechargeResult::failed(mb_substr('上游充值失败' . ($reason === '' ? '' : "：{$reason}"), 0, 255), $orderNo, $sent, $raw);
        }
        if ($status === self::STATUS_RESOLD) {
            // 返销：订单还在处理中的按失败（上游已退回余额）；已经成功的不退款，转异常人工处理
            return RechargeResult::failed('上游已返销', $orderNo, $sent, $raw)->asAbnormalIfSucceeded();
        }

        return RechargeResult::processing($orderNo, $message, $sent, $raw);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function orderNo(array $data): ?string
    {
        return is_scalar($data['order_no'] ?? null) && trim((string) $data['order_no']) !== '' ? trim((string) $data['order_no']) : null;
    }

    /**
     * 带上 api_key、秒级 timestamp 和签名 POST JSON。空值不发。
     *
     * @param array<string, string> $config
     * @param array<string, string> $business
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $business, float $timeout = 5.0): array
    {
        $params = array_filter($business, static fn (string $v) => $v !== '') + [
            'api_key' => $config['api_key'] ?? '',
            'timestamp' => (string) time(),
        ];
        $sent = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $params['sign'] = self::sign($params, $config['api_secret'] ?? '');
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->postJson($url, $params, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 返回 JSON 且有 code 才算拿到返回（code 是数字，统一成字符串）。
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
