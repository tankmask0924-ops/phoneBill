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
use App\Security\OpenApiSigner;
use App\Supplier\CallbackResult;
use App\Supplier\CancelResult;
use App\Supplier\ProvidesUpstreamProducts;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\SupportsCancel;
use App\Supplier\UnclearResultException;
use App\Supplier\UpstreamProduct;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 上游是另一套本系统（phoneBill）：我们是它的商户，走它的商户开放接口，文档就是本项目的 docs/api.md。
 * 下单、查单、余额、商品列表、结果通知都接。
 *
 * - merchant_order_no 传提交单号 attempt_no，product_code 传供应商商品编码（上游的商品编码），mobile 传手机号，
 *   notify_url 传自动生成的回调地址；上游 order_no 存为供应商订单号；
 * - 公共参数 app_key、秒级 timestamp、nonce；签名和上游同一套（App\Security\OpenApiSigner：去掉 sign 和空值，
 *   按名升序拼 k=v&...，AppSecret 做 HMAC-SHA256 小写十六进制）；下单 POST JSON，其他 GET；
 * - 下单 code=OK 按 data.status 判定；其他 code 文档写明都是没建单、没扣款，判失败换下一家；
 *   HTTP 不是 200、返回无法解析或没有 code（结果未知）转异常人工处理；
 * - 查单 / 通知 status：success 成功，failed 失败（已退款），processing 和其他处理中（上游异常、超时、人工处理中的单
 *   对商户都显示 processing）；查单 ORDER_NOT_FOUND 文档写明是没建成：提交满 2 分钟判失败，不满只记录（防下单请求还在路上）；
 * - 结果通知：POST JSON，验签、核对 app_key、时间戳和服务器相差不超过 5 分钟，通过回 success。
 * - 撤单 /open/v1/cancel 按 merchant_order_no（就是提交单号）：OK 受理（撤单中或已撤单，结果以查单 / 回调为准），其他 code 是拒绝；
 */
class PhoneBillDriver implements SupplierDriverInterface, ProvidesUpstreamProducts, SupportsCancel
{
    private const PATH_RECHARGE = '/open/v1/recharge';

    private const PATH_ORDER = '/open/v1/order';

    private const PATH_BALANCE = '/open/v1/balance';

    private const PATH_PRODUCTS = '/open/v1/products';

    private const PATH_CANCEL = '/open/v1/cancel';

    private const CODE_OK = 'OK';

    private const CODE_ORDER_NOT_FOUND = 'ORDER_NOT_FOUND';

    private const STATUS_SUCCESS = 'success';

    private const STATUS_FAILED = 'failed';

    /** 查不到订单时，提交满多少秒才判失败 */
    private const NOT_FOUND_FAIL_AFTER = 120;

    /** 结果通知的时间戳允许误差（秒），和上游开放接口的签名有效期一样 */
    private const TIMESTAMP_TOLERANCE = 300;

    #[Inject]
    protected HttpClient $http;

    #[Inject]
    protected OpenApiSigner $signer;

    public function code(): string
    {
        return 'phonebill';
    }

    public function name(): string
    {
        return '本系统 phoneBill（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '平台域名', 'type' => 'text', 'required' => true, 'placeholder' => 'https://上游平台域名（不含 /open/v1）'],
            ['key' => 'app_key', 'label' => 'AppKey', 'type' => 'text', 'required' => true],
            ['key' => 'app_secret', 'label' => 'AppSecret', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, 'POST', self::PATH_RECHARGE, [
            'product_code' => $request->externalCode,
            'mobile' => $request->mobile,
            'merchant_order_no' => $request->attemptNo,
            'notify_url' => $request->config['notify_url'] ?? '',
        ], 10.0);
        $reply = $this->decode($response);
        if ($reply === null) {
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] !== self::CODE_OK) {
            // 文档：除 OK 外的 code 都表示订单没建、没扣款
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }
        $order = is_array($reply['data'] ?? null) ? $reply['data'] : [];

        return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, 'GET', self::PATH_ORDER, ['merchant_order_no' => $request->attemptNo]);
        $reply = $this->decode($response);
        if ($reply !== null && $reply['code'] === self::CODE_ORDER_NOT_FOUND) {
            $message = '查单：上游查不到这笔订单：' . $this->describe($reply, $response);
            if ($request->submittedAt !== null && time() - $request->submittedAt >= self::NOT_FOUND_FAIL_AFTER) {
                // 文档：查单返回 ORDER_NOT_FOUND 说明订单没建成
                return RechargeResult::failed($message . '（已提交满 2 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
            }

            return RechargeResult::processing($request->supplierOrderNo, $message . '（提交不满 2 分钟，只记录）', $sent, $response['body'])->asNotFound();
        }
        $order = $reply !== null && $reply['code'] === self::CODE_OK && is_array($reply['data'] ?? null) ? $reply['data'] : null;
        if ($order === null || ! is_scalar($order['merchant_order_no'] ?? null) || (string) $order['merchant_order_no'] !== $request->attemptNo) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return $this->conclude($order, $this->orderNo($order) ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    /**
     * 撤单：OK 受理（上游撤单中或已撤单，结果以查单 / 回调为准），其他 code（商品不支持、通道不支持、已出结果等）是拒绝。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        [$sent, $response] = $this->call($request->config, 'POST', self::PATH_CANCEL, ['merchant_order_no' => $request->attemptNo]);
        $reply = $this->decode($response);
        if ($reply === null) {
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
        $given = is_string($params['sign'] ?? null) ? $params['sign'] : '';
        $secret = $config['app_secret'] ?? '';
        $scalars = array_filter($params, static fn ($v) => $v === null || is_scalar($v));
        if ($given === '' || $secret === '' || count($scalars) !== count($params) || ! $this->signer->verify($params, $secret, $given)) {
            return new CallbackResult(false, 'fail');
        }
        $timestamp = $params['timestamp'] ?? null;
        if (($params['app_key'] ?? null) !== ($config['app_key'] ?? '') || ! is_numeric($timestamp) || abs(time() - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['merchant_order_no'] ?? null) ? trim((string) $params['merchant_order_no']) : '';
        $orderNo = $this->orderNo($params);
        if ($attemptNo === '' && $orderNo === null) {
            return new CallbackResult(false, 'fail');
        }

        return new CallbackResult(true, 'success', $attemptNo === '' ? null : $attemptNo, $orderNo, $this->conclude($params, $orderNo, null, $raw));
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, 'GET', self::PATH_BALANCE, []);
        $reply = $this->decode($response);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_numeric($reply['data']['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return (string) $reply['data']['balance'];
    }

    public function upstreamProducts(array $config): array
    {
        [, $response] = $this->call($config, 'GET', self::PATH_PRODUCTS, []);
        $reply = $this->decode($response);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_array($reply['data'] ?? null)) {
            throw new RuntimeException('查询商品失败：' . $this->describe($reply, $response));
        }
        $products = [];
        foreach ($reply['data'] as $item) {
            if (is_array($item) && is_scalar($item['product_code'] ?? null) && (string) $item['product_code'] !== '') {
                $products[] = $this->toUpstreamProduct($item);
            }
        }

        return $products;
    }

    /**
     * 带上公共参数和签名发请求：下单 POST JSON，其他 GET（参数和签名都在 query string）。空值不发。
     *
     * @param array<string, string> $config
     * @param array<string, string> $business
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $method, string $path, array $business, float $timeout = 5.0): array
    {
        $params = array_filter($business, static fn (string $v) => $v !== '') + [
            'app_key' => $config['app_key'] ?? '',
            'timestamp' => (string) time(),
            'nonce' => bin2hex(random_bytes(16)),
        ];
        $sent = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $params['sign'] = $this->signer->sign($params, $config['app_secret'] ?? '');
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $method === 'POST' ? $this->http->postJson($url, $params, $timeout) : $this->http->get($url, $params, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 上游正常处理时 HTTP 200、JSON 里有 code；HTTP 不是 200、无法解析、没有 code 都算结果未知（文档 2.3）。
     *
     * @param array{status: int, body: string} $response
     * @return null|array<string, mixed>
     */
    private function decode(array $response): ?array
    {
        if ($response['status'] !== 200) {
            return null;
        }
        $body = json_decode($response['body'], true);
        if (! is_array($body) || ! is_string($body['code'] ?? null) || $body['code'] === '') {
            return null;
        }

        return $body;
    }

    /**
     * 按订单 status 判定：success 成功，failed 失败（上游已退款），其他（processing）处理中。
     *
     * @param array<string, mixed> $order
     */
    private function conclude(array $order, ?string $orderNo, ?string $sent, string $raw): RechargeResult
    {
        $status = is_scalar($order['status'] ?? null) ? (string) $order['status'] : '';
        if ($status === self::STATUS_SUCCESS) {
            return RechargeResult::success($orderNo, null, $sent, $raw);
        }
        if ($status === self::STATUS_FAILED) {
            $reason = is_scalar($order['fail_reason'] ?? null) ? trim((string) $order['fail_reason']) : '';

            return RechargeResult::failed('上游充值失败' . ($reason === '' ? '' : "：{$reason}"), $orderNo, $sent, $raw);
        }

        return RechargeResult::processing($orderNo, null, $sent, $raw);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function orderNo(array $data): ?string
    {
        return is_scalar($data['order_no'] ?? null) && (string) $data['order_no'] !== '' ? (string) $data['order_no'] : null;
    }

    /**
     * prices 是各运营商的价格：只有一个运营商时就是它的价格；有多个时进价取最高的（保守），各运营商价格写进补充说明。
     *
     * @param array<string, mixed> $item
     */
    private function toUpstreamProduct(array $item): UpstreamProduct
    {
        $operators = [];
        $prices = [];
        foreach (is_array($item['prices'] ?? null) ? $item['prices'] : [] as $code => $price) {
            $operator = Operator::tryFrom((string) $code);
            if ($operator === null || ! is_numeric($price)) {
                continue;
            }
            $operators[] = $operator->value;
            $prices[$operator->label()] = (string) $price;
        }
        $highest = null;
        foreach ($prices as $price) {
            if ($highest === null || bccomp($price, $highest, 2) > 0) {
                $highest = $price;
            }
        }
        $faceValue = $item['face_value'] ?? null;
        $note = null;
        if (count($prices) > 1) {
            $note = implode(' / ', array_map(static fn (string $label, string $price) => "{$label} {$price}", array_keys($prices), $prices));
        }

        return new UpstreamProduct(
            (string) $item['product_code'],
            is_scalar($item['name'] ?? null) ? (string) $item['name'] : '',
            $highest,
            is_numeric($faceValue) ? (int) $faceValue : null,
            $operators,
            true,
            $note,
        );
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

        return '[' . $reply['code'] . '] ' . (is_scalar($reply['message'] ?? null) ? trim((string) $reply['message']) : '');
    }
}
