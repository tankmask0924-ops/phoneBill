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

namespace HyperfTest\Cases\Supplier;

use App\Model\Merchant;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\Product;
use App\Model\Supplier;
use App\Network\HttpClient;
use App\Security\Encrypter;
use App\Security\OpenApiSigner;
use App\Service\Order\OrderDispatcher;
use App\Service\Order\OrderProcessService;
use App\Supplier\CancelStatus;
use App\Supplier\Driver\DuobaoyuDriver;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\RechargeStatus;
use App\Supplier\SupplierDriverRegistry;
use App\Supplier\UnclearResultException;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ApplicationInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSourceFactory;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\HttpTestCase;
use HyperfTest\Support\FakeHttpClient;
use HyperfTest\Support\FakeOrderDispatcher;
use RuntimeException;

use function Hyperf\Support\make;

/**
 * 多宝鱼 Turbot 驱动：RFC3986 canonical_body + HMAC-SHA256 签名、下单、查单、撤单、余额、回调（docs/多宝鱼Turbot-API接口文档.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class DuobaoyuDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://dby.test/',
        'user_id' => '01JUSER',
        'api_secret' => 'dby_secret',
        'notify_url' => 'https://pb.test/notify/supplier/dby',
    ];

    private FakeHttpClient $http;

    protected function setUp(): void
    {
        ApplicationContext::setContainer(new Container((new DefinitionSourceFactory())()));
        ApplicationContext::getContainer()->get(ApplicationInterface::class);
        $this->http = new FakeHttpClient();
        ApplicationContext::getContainer()->set(OrderDispatcher::class, new FakeOrderDispatcher());
        ApplicationContext::getContainer()->set(HttpClient::class, $this->http);
        $this->client = make(Client::class);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCatalog();
        parent::tearDown();
    }

    public function testRegistered()
    {
        $this->assertInstanceOf(DuobaoyuDriver::class, make(SupplierDriverRegistry::class)->find('duobaoyu'));
    }

    public function testSignMatchesDocumentExample()
    {
        // 文档「签名说明」的 canonical_body / signing_string 示例；ext、signature 不参与
        $canonical = 'customer_product_code=HF100-CNY&external_order_no=C202603080001&external_user_id=client-user-1001&nonce=0dff4b4c2b8e4f40a4b7&notify_url=http%3A%2F%2Fclient.example.com%2Fcallback%2Forder&target=13800138000&timestamp=1760000000&user_id=01JUSER...';
        $this->assertSame(hash_hmac('sha256', "POST\n/api/public/v1/orders\n" . $canonical, 's'), DuobaoyuDriver::sign('/api/public/v1/orders', [
            'user_id' => '01JUSER...',
            'timestamp' => '1760000000',
            'nonce' => '0dff4b4c2b8e4f40a4b7',
            'external_order_no' => 'C202603080001',
            'external_user_id' => 'client-user-1001',
            'customer_product_code' => 'HF100-CNY',
            'target' => '13800138000',
            'notify_url' => 'http://client.example.com/callback/order',
            'ext' => ['area' => '广东'],
            'signature' => 'x',
        ], 's'));
        // 空字符串也参与；空格编码成 %20
        $this->assertSame(hash_hmac('sha256', "POST\n/\na=&b=x%20y", 'k'), DuobaoyuDriver::sign('/', ['b' => 'x y', 'a' => ''], 'k'));
        $this->assertSame(['/notify/supplier/dby', '/'], [DuobaoyuDriver::notifyPath(self::CONFIG['notify_url']), DuobaoyuDriver::notifyPath('https://pb.test')]);
    }

    public function testRechargeSendsSignedJsonAndMapsReplies()
    {
        $this->respond(200, ['code' => 'OK', 'message' => 'success', 'data' => ['order_no' => '20260308000001', 'external_order_no' => 'A0001', 'status' => 'PENDING', 'idempotency_hit' => false]]);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, '20260308000001'], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_JSON', 'https://dby.test/api/public/v1/orders'], [$sent['method'], $sent['url']]);
        $payload = $sent['payload'];
        $this->assertSame(
            ['external_order_no' => 'A0001', 'customer_product_code' => 'HF100-CNY', 'target' => '13800138000', 'notify_url' => self::CONFIG['notify_url'], 'user_id' => '01JUSER'],
            array_diff_key($payload, ['timestamp' => 1, 'nonce' => 1, 'signature' => 1]),
        );
        $this->assertSame(32, strlen($payload['nonce']));
        $this->assertTrue(array_reduce($payload, static fn (bool $ok, $v) => $ok && is_string($v), true), '顶层都是字符串');
        $this->assertSame(DuobaoyuDriver::sign('/api/public/v1/orders', $payload, 'dby_secret'), $payload['signature']);
        $this->assertArrayNotHasKey('signature', json_decode((string) $result->request, true));

        // 接口域名带路径前缀时，PATH 也带上
        $this->http->requests = [];
        $this->driver()->recharge(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF100-CNY', ['api_url' => 'https://dby.test/gw'] + self::CONFIG));
        $payload = $this->http->requests[0]['payload'];
        $this->assertSame('https://dby.test/gw/api/public/v1/orders', $this->http->requests[0]['url']);
        $this->assertSame(DuobaoyuDriver::sign('/gw/api/public/v1/orders', $payload, 'dby_secret'), $payload['signature']);

        // 命中幂等：按原订单当前状态
        $this->respond(200, ['code' => 'OK', 'data' => ['order_no' => 'P1', 'status' => 'SUCCESS', 'idempotency_hit' => true]]);
        $this->assertSame(RechargeStatus::Success, $this->driver()->recharge($this->request())->status);

        // 明确没建单：判失败换下一家
        foreach ([[400, 'INVALID_REQUEST', '余额不足'], [401, 'SIGNATURE_INVALID', '签名不合法'], [403, 'IP_NOT_ALLOWED', '当前IP 1.2.3.4']] as [$status, $code, $msg]) {
            $this->respond($status, ['code' => $code, 'message' => $msg]);
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Failed, "上游拒单：HTTP {$status} [{$code}] {$msg}"], [$result->status, $result->message]);
        }
        // 幂等冲突、系统错误、其他、没拿到返回：转人工
        foreach ([[409, '{"code":"IDEMPOTENCY_CONFLICT","message":"x"}'], [500, '{"code":"INTERNAL_ERROR"}'], [200, '{"code":"WHAT"}'], [502, '<html></html>'], [200, '{"message":"x"}']] as [$status, $raw]) {
            $this->http->responses = [['status' => $status, 'body' => $raw]];
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->callFailed], $raw);
        }
        // 连不上
        $this->http->responses = [['exception' => 'cURL error 28: timed out']];
        try {
            $this->driver()->recharge($this->request());
            $this->fail('应该抛异常');
        } catch (UnclearResultException $e) {
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['external_order_no']);
        }
    }

    public function testQueryMapsStates()
    {
        $submittedAt = time() - 30;
        $states = [
            'SUCCESS' => RechargeStatus::Success,
            'FAILED' => RechargeStatus::Failed,
            'CANCELLED' => RechargeStatus::Failed,
            'CHARGEBACK' => RechargeStatus::Failed,
            'REFUNDED' => RechargeStatus::Failed,
            'PENDING' => RechargeStatus::Processing,
            'PROCESSING' => RechargeStatus::Processing,
        ];
        foreach ($states as $state => $expected) {
            $result = $this->queryWith(200, ['code' => 'OK', 'data' => ['order_no' => 'P1', 'external_order_no' => 'A0001', 'status' => $state, 'serial_no' => 'SER001']], $submittedAt);
            $this->assertSame([$expected, false, 'P1'], [$result->status, $result->notFound, $result->supplierOrderNo], $state);
            $this->assertSame(in_array($state, ['CHARGEBACK', 'REFUNDED'], true), $result->abnormalIfSucceeded, $state);
        }
        $this->assertSame('渠道流水号：SER001', $this->queryWith(200, ['code' => 'OK', 'data' => ['external_order_no' => 'A0001', 'status' => 'SUCCESS', 'serial_no' => 'SER001']], $submittedAt)->message);
        $sent = $this->http->requests[0];
        $this->assertSame('https://dby.test/api/public/v1/orders/query', $sent['url']);
        $this->assertSame(['external_order_no' => 'A0001', 'user_id' => '01JUSER'], array_diff_key($sent['payload'], ['timestamp' => 1, 'nonce' => 1, 'signature' => 1]));
        $this->assertSame(DuobaoyuDriver::sign('/api/public/v1/orders/query', $sent['payload'], 'dby_secret'), $sent['payload']['signature']);

        // 订单不存在：不满 2 分钟只记录，满了判失败
        $this->assertSame([RechargeStatus::Processing, true], [($r = $this->queryWith(404, ['code' => 'ORDER_NOT_FOUND'], $submittedAt))->status, $r->notFound]);
        $this->assertSame([RechargeStatus::Failed, true], [($r = $this->queryWith(404, ['code' => 'ORDER_NOT_FOUND'], time() - 121))->status, $r->notFound]);
        // 报错、订单号对不上：处理中
        foreach ([[401, ['code' => 'SIGNATURE_INVALID']], [200, ['code' => 'OK', 'data' => ['external_order_no' => 'OTHER', 'status' => 'SUCCESS']]], [500, ['code' => 'INTERNAL_ERROR']]] as [$status, $body]) {
            $result = $this->queryWith($status, $body, $submittedAt);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound]);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testCancelMapsCancelStatus()
    {
        $this->respond(200, ['code' => 'OK', 'message' => '撤单请求已受理，最终结果等待回调', 'data' => ['order_no' => 'P1', 'status' => 'PROCESSING', 'cancel_status' => 'ACCEPTED']]);
        $this->assertSame(CancelStatus::Accepted, $this->driver()->cancel($this->request())->status);
        $sent = $this->http->requests[0];
        $this->assertSame('https://dby.test/api/public/v1/orders/cancel', $sent['url']);
        $this->assertSame(['external_order_no' => 'A0001', 'user_id' => '01JUSER'], array_diff_key($sent['payload'], ['timestamp' => 1, 'nonce' => 1, 'signature' => 1]));

        $cases = [
            [200, ['code' => 'OK', 'data' => ['status' => 'CANCELLED', 'cancel_status' => 'DONE']], CancelStatus::Accepted],
            [200, ['code' => 'OK', 'data' => ['status' => 'SUCCESS', 'cancel_status' => 'REJECTED']], CancelStatus::Rejected],
            [404, ['code' => 'ORDER_NOT_FOUND'], CancelStatus::Rejected],
            [200, ['code' => 'OK', 'data' => []], CancelStatus::Unclear],
            [500, ['code' => 'INTERNAL_ERROR'], CancelStatus::Unclear],
        ];
        foreach ($cases as [$status, $body, $expected]) {
            $this->respond($status, $body);
            $this->assertSame($expected, $this->driver()->cancel($this->request())->status, json_encode($body));
        }
    }

    public function testBalance()
    {
        $this->respond(200, ['code' => 'OK', 'data' => ['user_id' => '01JUSER', 'balance' => '100.000000', 'credit_limit' => '50.000000', 'frozen_balance' => '0', 'available_amount' => '150.000000']]);
        $this->assertSame('100.00', $this->driver()->balance(self::CONFIG));
        $this->assertSame('https://dby.test/api/public/v1/account/info', $this->http->requests[0]['url']);
        $this->assertSame(['user_id', 'timestamp', 'nonce', 'signature'], array_keys($this->http->requests[0]['payload']));

        $this->respond(403, ['code' => 'USER_DISABLED']);
        $this->expectException(RuntimeException::class);
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(200, ['code' => 'OK', 'data' => ['order_no' => 'P20261207001', 'status' => 'PENDING']]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        // 签名不对、没签名、PATH 算错、user_id 不对：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, 'SUCCESS');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['signature' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params + ['signature' => DuobaoyuDriver::sign('/', $params, 'dby_secret')]));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['user_id' => 'OTHER'] + $params)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功：订单成功，记下上游订单号和渠道流水号
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($params)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $attempt = OrderAttempt::find($attempt->id);
        $this->assertSame('P20261207001', $attempt->supplier_order_no);
        $this->assertStringContainsString('SER20261207001', (string) $attempt->message);

        // 成功后又回调已冲正：不退款，订单转异常人工处理
        $balance = (string) Merchant::find($merchant->id)->balance;
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 'CHARGEBACK'))));
        $this->assertSame([Order::STATUS_ABNORMAL, true], [Order::find($order->id)->status, Order::find($order->id)->manual_only]);
        $this->assertSame($balance, (string) Merchant::find($merchant->id)->balance, '不退款');
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(200, ['code' => 'OK', 'data' => ['order_no' => 'P20261207001', 'status' => 'PENDING']]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        // 失败时渠道单号、流水号是空字符串，也参与签名；PATH 按实际收到请求的路径算的也认（回调域名改过时）
        $params = ['channel_order_no' => '', 'serial_no' => ''] + $this->callbackParams($attempt->attempt_no, 'FAILED');
        $params['signature'] = DuobaoyuDriver::sign("/notify/supplier/{$supplier->code}", $params, 'dby_secret');
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $params));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
    }

    /**
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function scenario(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'duobaoyu', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.50');
        $supplierProduct->update(['external_code' => 'HF100-CNY']);
        $product = $this->createProduct([$supplierProduct->id => 1]);
        $merchant = $this->createMerchant('200.00');
        $this->openProduct($merchant, $product, ['cmcc' => '99.50']);

        return [$merchant, $product, $this->createSegment('cmcc', '广东'), $supplier];
    }

    private function placeOrder(Merchant $merchant, Product $product, string $mobile): Order
    {
        $params = ['product_code' => $product->code, 'mobile' => $mobile, 'merchant_order_no' => $this->uniq('M')];
        $params += ['app_key' => $merchant->app_key, 'timestamp' => (string) time(), 'nonce' => bin2hex(random_bytes(8))];
        $params['sign'] = make(OpenApiSigner::class)->sign($params, self::MERCHANT_SECRET);
        $response = $this->client->request('POST', '/open/v1/recharge', ['json' => $params, 'headers' => ['Content-Type' => 'application/json']]);
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('OK', $body['code'] ?? null, (string) $response->getBody());

        return Order::where('order_no', $body['data']['order_no'])->first();
    }

    /**
     * 照文档回调的字段造一份回调。
     *
     * @return array<string, string>
     */
    private function callbackParams(string $attemptNo, string $status): array
    {
        return [
            'user_id' => '01JUSER',
            'event' => 'ORDER_STATUS_CHANGED',
            'event_id' => '01JEVT' . $status,
            'order_no' => 'P20261207001',
            'external_order_no' => $attemptNo,
            'external_user_id' => '',
            'status' => $status,
            'target' => '13800138000',
            'customer_product_code' => 'HF100-CNY',
            'channel_order_no' => 'CH20261207001',
            'serial_no' => 'SER20261207001',
            'message' => strtolower($status),
            'occurred_at' => '2026-12-07T02:00:00Z',
            'request_id' => '01JREQ',
            'timestamp' => (string) time(),
            'nonce' => bin2hex(random_bytes(8)),
        ];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['signature' => DuobaoyuDriver::sign('/notify/supplier/dby', $params, 'dby_secret')];
    }

    /**
     * @param array<string, string> $params
     * @return array{0: int, 1: string}
     */
    private function supplierCallback(Supplier $supplier, array $params): array
    {
        $response = $this->client->request('POST', "/notify/supplier/{$supplier->code}", ['json' => $params, 'headers' => ['Content-Type' => 'application/json']]);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function queryWith(int $status, array $body, int $submittedAt): RechargeResult
    {
        $this->http->requests = [];
        $this->respond($status, $body);

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF100-CNY', self::CONFIG, 'P1', null, $submittedAt));
    }

    private function request(): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF100-CNY', self::CONFIG);
    }

    private function driver(): DuobaoyuDriver
    {
        return ApplicationContext::getContainer()->get(DuobaoyuDriver::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(int $status, array $body): void
    {
        $this->http->responses = [['status' => $status, 'body' => (string) json_encode($body, JSON_UNESCAPED_UNICODE)]];
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
