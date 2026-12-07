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
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 多宝鱼 Turbot 公共 API v1，文档见 docs/多宝鱼Turbot-API接口文档.md（最后是对接方式、结果判定表和待确认事项）。
 * 下单、查单、撤单、余额、回调，全部 POST JSON、顶层值都是字符串；上游没有商品列表接口。和 7.12 的 Turbo TOPUP 不是一家。
 *
 * - external_order_no 传提交单号 attempt_no，customer_product_code 传供应商商品编码，target 传手机号，notify_url 传自动生成的回调地址；
 *   external_user_id、ext 不传；上游 order_no 存为供应商订单号；
 * - 签名：去掉 signature（和 ext），key / value 都 RFC3986 编码后按 key 升序拼 k=v&...，
 *   signing_string = "POST\n" + PATH + "\n" + canonical_body，HMAC-SHA256（ApiSecret）小写十六进制；
 *   PATH 是请求地址的路径，回调验签时是 notify_url 的路径；
 * - 下单 HTTP 200 + code=OK 按 data.status 判定；INVALID_REQUEST（缺字段、商品不可用、余额不足、号码不合法等）、
 *   签名 / 鉴权 / IP 类错误没建单，判失败换下一家；IDEMPOTENCY_CONFLICT（同单号已有订单）、INTERNAL_ERROR、其他、没拿到返回转异常人工处理；
 * - status：SUCCESS 成功，FAILED / CANCELLED 失败，CHARGEBACK / REFUNDED（成功后冲正、退款）失败、订单已经成功的转异常人工处理，
 *   PENDING / PROCESSING 和其他处理中；
 * - 查单 404 ORDER_NOT_FOUND：提交满 2 分钟判失败，不满只记录；
 * - 撤单按 external_order_no：cancel_status DONE / ACCEPTED 受理（结果以查单 / 回调为准），REJECTED 和 4xx 是拒绝，5xx、没拿到返回拿不准；
 * - 回调 POST JSON，验签、核对 user_id，回 success。
 */
class DuobaoyuDriver implements SupplierDriverInterface, SupportsCancel
{
    private const PATH_CREATE = '/api/public/v1/orders';

    private const PATH_QUERY = '/api/public/v1/orders/query';

    private const PATH_CANCEL = '/api/public/v1/orders/cancel';

    private const PATH_ACCOUNT = '/api/public/v1/account/info';

    private const CODE_OK = 'OK';

    private const CODE_NOT_FOUND = 'ORDER_NOT_FOUND';

    /** 下单明确没建单的错误码：参数 / 商品 / 余额 / 号码不合法、签名、nonce 重放、没开签名、用户不可用、IP 白名单、用户不存在 */
    private const FAILED_CODES = ['INVALID_REQUEST', 'SIGNATURE_INVALID', 'NONCE_REPLAY', 'SIGN_DISABLED', 'USER_DISABLED', 'IP_NOT_ALLOWED', 'USER_NOT_FOUND'];

    private const SUCCESS_STATUSES = ['SUCCESS'];

    private const FAILED_STATUSES = ['FAILED', 'CANCELLED'];

    /** 订单曾成功，后来被冲正或退款 */
    private const REVERSED_STATUSES = ['CHARGEBACK', 'REFUNDED'];

    /** 撤单受理：DONE 已撤单，ACCEPTED 已发给渠道等结果 */
    private const CANCEL_ACCEPTED = ['DONE', 'ACCEPTED'];

    /** 查不到订单时，提交满多少秒才判失败 */
    private const NOT_FOUND_FAIL_AFTER = 120;

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'duobaoyu';
    }

    public function name(): string
    {
        return '多宝鱼 Turbot（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口域名', 'type' => 'text', 'required' => true, 'placeholder' => 'https://上游域名（不含 /api/public/v1）'],
            ['key' => 'user_id', 'label' => '用户 ID（user_id）', 'type' => 'text', 'required' => true],
            ['key' => 'api_secret', 'label' => 'API 密钥', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_CREATE, [
            'external_order_no' => $request->attemptNo,
            'customer_product_code' => $request->externalCode,
            'target' => $request->mobile,
            'notify_url' => $request->config['notify_url'] ?? '',
        ], 10.0);
        $reply = $this->decode($response);
        if ($reply !== null && $response['status'] === 200 && $reply['code'] === self::CODE_OK) {
            $order = is_array($reply['data'] ?? null) ? $reply['data'] : [];

            return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body']);
        }
        if ($reply !== null && in_array($reply['code'], self::FAILED_CODES, true)) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        // 幂等冲突（同单号已有订单）、系统错误、其他、没拿到返回：不知道建没建单，转异常人工处理
        return RechargeResult::callFailed('下单没有拿到明确结果，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, ['external_order_no' => $request->attemptNo]);
        $reply = $this->decode($response);
        if ($reply !== null && $reply['code'] === self::CODE_NOT_FOUND) {
            $message = '查单：上游订单不存在：' . $this->describe($reply, $response);
            if ($request->submittedAt !== null && time() - $request->submittedAt >= self::NOT_FOUND_FAIL_AFTER) {
                return RechargeResult::failed($message . '（已提交满 2 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
            }

            return RechargeResult::processing($request->supplierOrderNo, $message . '（提交不满 2 分钟，只记录）', $sent, $response['body'])->asNotFound();
        }
        $order = $reply !== null && $response['status'] === 200 && $reply['code'] === self::CODE_OK && is_array($reply['data'] ?? null) ? $reply['data'] : null;
        $outOrderNo = is_scalar($order['external_order_no'] ?? null) ? trim((string) $order['external_order_no']) : '';
        if ($order === null || strcasecmp($outOrderNo, $request->attemptNo) !== 0) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    /**
     * 撤单：code=OK 时看 cancel_status，DONE / ACCEPTED 受理（结果以查单 / 回调为准），REJECTED 拒绝；
     * 4xx（参数、订单不存在、签名等）拒绝；5xx、没拿到返回拿不准。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_CANCEL, ['external_order_no' => $request->attemptNo]);
        $reply = $this->decode($response);
        if ($reply === null || $response['status'] >= 500) {
            return CancelResult::unclear('撤单没拿到上游明确答复：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        $data = is_array($reply['data'] ?? null) ? $reply['data'] : [];
        $cancelStatus = is_scalar($data['cancel_status'] ?? null) ? strtoupper(trim((string) $data['cancel_status'])) : '';
        $note = is_scalar($data['message'] ?? null) ? trim((string) $data['message']) : '';
        $message = $this->describe($reply, $response) . ($cancelStatus === '' ? '' : " cancel_status={$cancelStatus}") . ($note === '' ? '' : " {$note}");
        if ($response['status'] === 200 && $reply['code'] === self::CODE_OK && in_array($cancelStatus, self::CANCEL_ACCEPTED, true)) {
            return CancelResult::accepted($message, $sent, $response['body']);
        }
        if ($response['status'] === 200 && $reply['code'] === self::CODE_OK && $cancelStatus !== 'REJECTED') {
            return CancelResult::unclear('撤单返回了不认识的 cancel_status：' . $message, $sent, $response['body']);
        }

        return CancelResult::rejected($message, $sent, $response['body']);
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
        $given = is_string($params['signature'] ?? null) ? strtolower(trim($params['signature'])) : '';
        $secret = $config['api_secret'] ?? '';
        if ($given === '' || $secret === '' || ! self::callbackSignMatches($params, $secret, $given, $config['notify_url'] ?? '', $request->getUri()->getPath())) {
            return new CallbackResult(false, 'fail');
        }
        if (($config['user_id'] ?? '') !== '' && (! is_scalar($params['user_id'] ?? null) || (string) $params['user_id'] !== $config['user_id'])) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['external_order_no'] ?? null) ? trim((string) $params['external_order_no']) : '';
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        $orderNo = $this->orderNo($params);

        return new CallbackResult(true, 'success', $attemptNo, $orderNo, $this->conclude($params, $orderNo, null, $raw));
    }

    /**
     * 取余额 balance（不含授信额度和冻结金额）。
     */
    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, self::PATH_ACCOUNT, []);
        $reply = $this->decode($response);
        if ($reply === null || $response['status'] !== 200 || $reply['code'] !== self::CODE_OK || ! is_numeric($reply['data']['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return bcadd((string) $reply['data']['balance'], '0', 2);
    }

    /**
     * 文档「签名说明」：去掉 signature 和 ext，key / value 做 RFC3986 编码后按 key 升序拼 k=v&...，
     * signing_string = "POST\n" + PATH + "\n" + canonical_body，HMAC-SHA256 小写十六进制。
     *
     * @param array<string, mixed> $params
     */
    public static function sign(string $path, array $params, string $secret): string
    {
        unset($params['signature'], $params['ext']);
        $pairs = [];
        foreach ($params as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $pairs[rawurlencode((string) $key)] = rawurlencode((string) $value);
            }
        }
        ksort($pairs, SORT_STRING);
        $canonical = [];
        foreach ($pairs as $key => $value) {
            $canonical[] = $key . '=' . $value;
        }

        return hash_hmac('sha256', "POST\n" . $path . "\n" . implode('&', $canonical), $secret);
    }

    /**
     * 回调签名的 PATH：notify_url 的路径部分，没有路径时用 /。
     */
    public static function notifyPath(string $notifyUrl): string
    {
        $path = parse_url($notifyUrl, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    /**
     * 回调验签：PATH 按下单时传的 notify_url 的路径算；回调域名带路径前缀、或者后来改过回调域名时，再按实际收到请求的路径算一次。
     *
     * @param array<string, mixed> $params
     */
    private static function callbackSignMatches(array $params, string $secret, string $given, string $notifyUrl, string $requestPath): bool
    {
        foreach (array_unique([self::notifyPath($notifyUrl), $requestPath === '' ? '/' : $requestPath]) as $path) {
            if (hash_equals(self::sign($path, $params, $secret), $given)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function conclude(array $order, ?string $orderNo, ?string $sent, string $raw): RechargeResult
    {
        $status = is_scalar($order['status'] ?? null) ? strtoupper(trim((string) $order['status'])) : '';
        if (in_array($status, self::SUCCESS_STATUSES, true)) {
            $serial = is_scalar($order['serial_no'] ?? null) ? trim((string) $order['serial_no']) : '';

            return RechargeResult::success($orderNo, $serial === '' ? null : mb_substr("渠道流水号：{$serial}", 0, 255), $sent, $raw);
        }
        if (in_array($status, self::FAILED_STATUSES, true)) {
            return RechargeResult::failed($status === 'CANCELLED' ? '上游订单已取消' : '上游充值失败', $orderNo, $sent, $raw);
        }
        if (in_array($status, self::REVERSED_STATUSES, true)) {
            // 冲正 / 退款：订单还在处理中的按失败；已经成功的不退款，转异常人工处理
            return RechargeResult::failed($status === 'CHARGEBACK' ? '上游已冲正' : '上游已退款', $orderNo, $sent, $raw)->asAbnormalIfSucceeded();
        }

        return RechargeResult::processing($orderNo, null, $sent, $raw);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function orderNo(array $data): ?string
    {
        return is_scalar($data['order_no'] ?? null) && trim((string) $data['order_no']) !== '' ? trim((string) $data['order_no']) : null;
    }

    /**
     * 带上 user_id、秒级 timestamp、nonce 和签名 POST JSON。空值不发（出现在 JSON 里的字段都要参与签名）。
     *
     * @param array<string, string> $config
     * @param array<string, string> $business
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 signature）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $business, float $timeout = 5.0): array
    {
        $params = array_filter($business, static fn (string $v) => $v !== '') + [
            'user_id' => $config['user_id'] ?? '',
            'timestamp' => (string) time(),
            'nonce' => bin2hex(random_bytes(16)),
        ];
        $sent = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $base = rtrim($config['api_url'] ?? '', '/');
        $basePath = parse_url($base, PHP_URL_PATH);
        $params['signature'] = self::sign((is_string($basePath) ? $basePath : '') . $path, $params, $config['api_secret'] ?? '');
        try {
            $response = $this->http->postJson($base . $path, $params, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 返回 JSON 且有 code 才算拿到返回（成功和错误都是 {code, message, data}）。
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
        $body['code'] = strtoupper(trim((string) $body['code']));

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

        return 'HTTP ' . $response['status'] . ' [' . $reply['code'] . '] ' . (is_scalar($reply['message'] ?? null) ? trim((string) $reply['message']) : '');
    }
}
