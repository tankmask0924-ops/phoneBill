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
use App\Supplier\Driver\LzpayDriver;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\RechargeStatus;
use App\Supplier\SupplierDriverRegistry;
use App\Supplier\UnclearResultException;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ApplicationInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSourceFactory;
use Hyperf\HttpMessage\Server\Request;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\HttpTestCase;
use HyperfTest\Support\FakeHttpClient;
use HyperfTest\Support\FakeOrderDispatcher;

use function Hyperf\Support\make;

/**
 * LZPAY 驱动：按字段顺序拼接的 md5 签名、下单、查单、订单关闭、回调（docs/LZPAY-TOPUP-API.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class LzpayDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://lz.test/',
        'account' => '717b46d48',
        'secret' => 'lz_secret',
        'timeout' => '864000',
        'notify_url' => 'https://pb.test/notify/supplier/lz',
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
        $this->assertInstanceOf(LzpayDriver::class, make(SupplierDriverRegistry::class)->find('lzpay'));
        $this->assertNull($this->driver()->balance(self::CONFIG), '上游没有余额接口');
    }

    public function testDecodeAcceptsPythonStyleReplies()
    {
        $this->assertSame(['success' => true, 'code' => 0, 'message' => 'success', 'data' => 'LZ1'], LzpayDriver::decode("{'success': True, 'code': 0, 'message': 'success', 'data': 'LZ1'}"));
        $this->assertSame(['success' => false, 'code' => 1, 'data' => null], LzpayDriver::decode("{'success': False, 'code': 1, 'data': None}"));
        $this->assertNull(LzpayDriver::decode('<html>'));
    }

    public function testRechargeSendsSignedJsonAndMapsReplies()
    {
        $this->respondRaw("{'success': True, 'code': 0, 'message': 'success', 'data': 'LZ2026030614255469797A6EB407A3CE'}");
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, 'LZ2026030614255469797A6EB407A3CE'], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_JSON', 'https://lz.test/api/public/mobile_topup_offer/upload'], [$sent['method'], $sent['url']]);
        $payload = $sent['payload'];
        $this->assertSame(
            ['account' => '717b46d48', 'orderId' => 'A0001', 'tel' => '13800138000', 'product' => 'P1', 'price' => 100, 'timeout' => '864000', 'notify' => self::CONFIG['notify_url']],
            array_diff_key($payload, ['time' => 1, 'sign' => 1]),
        );
        $this->assertMatchesRegularExpression('/^\d{13}$/', $payload['time']);
        $this->assertSame(md5('717b46d48A000113800138000P1100864000' . self::CONFIG['notify_url'] . $payload['time'] . 'lz_secret'), $payload['sign']);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true));

        // 明确失败：判失败换下一家；提示重复的按处理中
        $this->respondRaw('{"success": false, "code": 1, "message": "话单产品不存在", "data": ""}');
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Failed, '上游拒单：[1] 话单产品不存在'], [$result->status, $result->message]);
        $this->respondRaw('{"success": false, "code": 1, "message": "订单号重复", "data": ""}');
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed]);

        // HTTP 不是 200、没拿到返回：转人工
        foreach ([[502, '{"success": false, "code": 1}'], [200, '<html></html>'], [200, '{"message":"x"}']] as [$status, $raw]) {
            $this->http->responses = [['status' => $status, 'body' => $raw]];
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->callFailed], $raw);
        }
        // 没配超时时间：不发请求，判失败
        $this->http->requests = [];
        $this->assertSame(RechargeStatus::Failed, $this->driver()->recharge(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'P1', ['timeout' => ''] + self::CONFIG))->status);
        $this->assertSame([], $this->http->requests);
        // 连不上
        $this->http->responses = [['exception' => 'cURL error 28: timed out']];
        try {
            $this->driver()->recharge($this->request());
            $this->fail('应该抛异常');
        } catch (UnclearResultException $e) {
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['orderId']);
        }
    }

    public function testQueryMapsOfferStatus()
    {
        $base = ['error' => 0, 'msg' => 'ok', 'notify_status' => 2, 'phone' => '13800138000', 'amount' => '100', 'carrier' => '移动', 'province' => '广东', 'rate' => '0.03'];
        $cases = [
            [['offer_status' => 2, 'paid_amount' => '100'], RechargeStatus::Success],
            [['offer_status' => 2, 'paid_amount' => '0'], RechargeStatus::Success],
            [['offer_status' => 2, 'paid_amount' => '50'], RechargeStatus::Processing],
            [['offer_status' => 3, 'paid_amount' => '0'], RechargeStatus::Failed],
            [['offer_status' => 1, 'paid_amount' => '0'], RechargeStatus::Processing],
            [['offer_status' => 0, 'paid_amount' => '0'], RechargeStatus::Processing],
        ];
        foreach ($cases as [$fields, $expected]) {
            $result = $this->queryWith($fields + $base);
            $this->assertSame($expected, $result->status, json_encode($fields));
            $this->assertSame((string) $fields['offer_status'] === '3', $result->abnormalIfSucceeded);
        }
        $this->assertStringContainsString('50 / 100', (string) $this->queryWith(['offer_status' => 2, 'paid_amount' => '50'] + $base)->message);
        $sent = $this->http->requests[0];
        $this->assertSame('https://lz.test/api/public/mobile_topup_offer/query', $sent['url']);
        $this->assertSame(['account' => '717b46d48', 'orderId' => 'A0001', 'sign' => md5('717b46d48A0001lz_secret')], $sent['payload']);

        // 报错：只记录
        $result = $this->queryWith(['error' => 1, 'msg' => 'IP不在白名单中']);
        $this->assertSame(RechargeStatus::Processing, $result->status);
        $this->assertStringContainsString('IP不在白名单中', (string) $result->message);
    }

    public function testCancel()
    {
        $this->respondRaw('{"success": true, "code": 0, "message": "操作成功", "data": null}');
        $this->assertSame(CancelStatus::Accepted, $this->driver()->cancel($this->request())->status);
        $sent = $this->http->requests[0];
        $this->assertSame('https://lz.test/api/public/mobile_topup_offer/revoke', $sent['url']);
        $this->assertSame(['account' => '717b46d48', 'orderId' => 'A0001', 'sign' => md5('717b46d48A0001lz_secret')], $sent['payload']);

        $this->respondRaw("{'success': False, 'code': 1, 'message': '订单已完成', 'data': ''}");
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($this->request())->status);
        $this->respondRaw('<html>502</html>', 502);
        $this->assertSame(CancelStatus::Unclear, $this->driver()->cancel($this->request())->status);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respondRaw('{"success": true, "code": 0, "message": "success", "data": "LZ001"}');
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame('LZ001', $attempt->supplier_order_no);

        // 签名不对、没签名、商户号不对：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, 2, 2);
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['account' => 'other'] + $params)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 充值中、充值成功但待到账：照常应答，订单不变
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 1, 0))));
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 2, 1))));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功已到账：订单成功，记下官方流水号
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($params)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertStringContainsString('110101100020261212', (string) OrderAttempt::find($attempt->id)->message);

        // 成功后又回调已退款：不退款，订单转异常人工处理
        $balance = (string) Merchant::find($merchant->id)->balance;
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 2, 3))));
        $this->assertSame([Order::STATUS_ABNORMAL, true], [Order::find($order->id)->status, Order::find($order->id)->manual_only]);
        $this->assertSame($balance, (string) Merchant::find($merchant->id)->balance, '不退款');
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respondRaw('{"success": true, "code": 0, "message": "success", "data": "LZ001"}');
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 3, 0))));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
    }

    public function testCallbackSignKeepsDecimalPriceAsSent()
    {
        // price 是带小数的 JSON 数字（100.50），按报文原样参与签名，不能被 json_decode 变成 100.5
        $params = ['price' => 100.5] + $this->callbackParams('A0001', 2, 2);
        $values = array_map(static fn (string $f) => $params[$f], ['account', 'orderId', 'ptOrderNum', 'tel', 'product', 'price', 'status', 'arrival', 'time']);
        $values[5] = '100.50';
        $params['sign'] = LzpayDriver::sign($values, 'lz_secret');
        $raw = str_replace('"price":100.5,', '"price":100.50,', (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('"price":100.50,', $raw);
        $request = new Request('POST', '/notify/supplier/lz', ['Content-Type' => 'application/json'], new SwooleStream($raw));

        $callback = $this->driver()->parseCallback($request, self::CONFIG);
        $this->assertSame([true, 'success', 'A0001', 'LZ001', RechargeStatus::Success], [$callback->verified, $callback->reply, $callback->attemptNo, $callback->supplierOrderNo, $callback->result?->status]);
    }

    /**
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function scenario(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'lzpay', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.50');
        $supplierProduct->update(['external_code' => 'P1']);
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
     * 照文档「充值回调」的字段造一份回调（数字字段按 JSON 数字发）。
     *
     * @return array<string, mixed>
     */
    private function callbackParams(string $attemptNo, int $status, int $arrival): array
    {
        return [
            'account' => '717b46d48', 'orderId' => $attemptNo, 'ptOrderNum' => 'LZ001', 'tel' => '13800138000', 'product' => 'P1', 'price' => 100,
            'offOrderNum' => 'T100P2584921731082172769', 'status' => $status, 'arrival' => $arrival, 'time' => 1765500000000, 'official_no' => '110101100020261212011954499811',
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function signed(array $params): array
    {
        $values = array_map(static fn (string $f) => $params[$f], ['account', 'orderId', 'ptOrderNum', 'tel', 'product', 'price', 'status', 'arrival', 'time']);

        return $params + ['sign' => LzpayDriver::sign($values, 'lz_secret')];
    }

    /**
     * @param array<string, mixed> $params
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
    private function queryWith(array $body): RechargeResult
    {
        $this->http->requests = [];
        $this->respondRaw((string) json_encode($body, JSON_UNESCAPED_UNICODE));

        return $this->driver()->query($this->request());
    }

    private function request(): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'P1', self::CONFIG);
    }

    private function driver(): LzpayDriver
    {
        return ApplicationContext::getContainer()->get(LzpayDriver::class);
    }

    private function respondRaw(string $body, int $status = 200): void
    {
        $this->http->responses = [['status' => $status, 'body' => $body]];
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
