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
use App\Supplier\Driver\JiedianDriver;
use App\Supplier\Driver\KedaDriver;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeStatus;
use App\Supplier\SupplierDriverRegistry;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ApplicationInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSourceFactory;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\HttpTestCase;
use HyperfTest\Support\FakeHttpClient;
use HyperfTest\Support\FakeOrderDispatcher;

use function Hyperf\Support\make;

/**
 * 科答权益驱动：和节点同一套平台，规则全部沿用 JiedianDriver（JiedianDriverTest 覆盖），这里只测科答自己的部分：
 * 编码、名称、选填的 requestCode，以及走科答驱动的回调（docs/科答权益API接口文.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class KedaDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://o2o.test/',
        'app_id' => 'kd_app',
        'app_key' => 'kd_key',
        'user_id' => '15',
        'category_ids' => '',
        'request_code' => '2b12c52abc9f4ab8bba8b0d0a90fa2a5',
        // 测试客户端的来源地址是 127.0.0.1
        'callback_ips' => '127.0.0.1',
        'notify_url' => 'https://pb.test/notify/supplier/kd',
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

    public function testRegisteredWithOwnCodeAndConfig()
    {
        $driver = make(SupplierDriverRegistry::class)->find('keda');
        $this->assertInstanceOf(KedaDriver::class, $driver);
        $this->assertSame(['keda', '科答权益（话费）'], [$driver->code(), $driver->name()]);
        $keys = array_column($driver->configSchema(), 'key');
        $this->assertSame(['api_url', 'app_id', 'app_key', 'user_id', 'category_ids', 'callback_ips', 'request_code'], $keys);
        $this->assertNotContains('request_code', array_column(make(SupplierDriverRegistry::class)->find('jiedian')->configSchema(), 'key'), '节点的表单不变');
    }

    public function testRequestCodeIsSentButNotSigned()
    {
        $this->respond(['code' => 200, 'msg' => '下单成功', 'data' => ['success' => true, 'orderNo' => 'K001', 'apiOrderSn' => 'A0001']]);
        $result = $this->driver()->recharge($this->request(self::CONFIG));
        $this->assertSame([RechargeStatus::Processing, 'K001'], [$result->status, $result->supplierOrderNo]);
        $payload = $this->http->requests[0]['payload'];
        $this->assertSame('https://o2o.test/prod-api/module-api/external/order/createOrder', $this->http->requests[0]['url']);
        $this->assertSame('2b12c52abc9f4ab8bba8b0d0a90fa2a5', $payload['requestCode']);
        $data = (array) $payload['data'];
        $this->assertArrayNotHasKey('requestCode', $data, 'requestCode 不放进 data');
        $this->assertSame(JiedianDriver::sign($data, 'kd_key', $payload['timestamp']), $payload['sign'], '签名只算 data');
        $this->assertSame('2b12c52abc9f4ab8bba8b0d0a90fa2a5', json_decode((string) $result->request, true)['requestCode'], '原始报文里记下');

        // 不填 requestCode：不发
        $this->http->requests = [];
        $this->driver()->recharge($this->request(['request_code' => ' '] + self::CONFIG));
        $this->assertArrayNotHasKey('requestCode', $this->http->requests[0]['payload']);

        // 余额同样带上
        $this->http->requests = [];
        $this->respond(['code' => 200, 'msg' => '操作成功', 'data' => '772333.00']);
        $this->assertSame('772333.00', $this->driver()->balance(self::CONFIG));
        $this->assertSame('2b12c52abc9f4ab8bba8b0d0a90fa2a5', $this->http->requests[0]['payload']['requestCode']);

        // 节点驱动不带 requestCode
        $this->http->requests = [];
        $this->respond(['code' => 200, 'msg' => '下单成功', 'data' => ['success' => true, 'orderNo' => 'K001']]);
        ApplicationContext::getContainer()->get(JiedianDriver::class)->recharge($this->request(self::CONFIG));
        $this->assertArrayNotHasKey('requestCode', $this->http->requests[0]['payload']);
    }

    public function testQueryDoesNotCallUpstream()
    {
        $result = $this->driver()->query($this->request(self::CONFIG));
        $this->assertSame([RechargeStatus::Processing, []], [$result->status, $this->http->requests]);
    }

    public function testCallbackThroughKedaDriver()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => 200, 'msg' => '下单成功', 'data' => ['success' => true, 'orderNo' => 'K20251208001']]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        // 来源 IP 不在上游回调 IP 里：拒绝
        $supplier->update(['config' => make(Encrypter::class)->encrypt(json_encode(['callback_ips' => '10.0.0.9'] + self::CONFIG))]);
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->callbackParams($attempt->attempt_no, '3')));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);
        $supplier->update(['config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);

        // 已完成：订单成功
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->callbackParams($attempt->attempt_no, '3')));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame('K20251208001', OrderAttempt::find($attempt->id)->supplier_order_no);

        // 成功后又回调已取消：不退款，订单转异常人工处理
        $balance = (string) Merchant::find($merchant->id)->balance;
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->callbackParams($attempt->attempt_no, '4')));
        $this->assertSame([Order::STATUS_ABNORMAL, true], [Order::find($order->id)->status, Order::find($order->id)->manual_only]);
        $this->assertSame($balance, (string) Merchant::find($merchant->id)->balance, '不退款');
    }

    /**
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function scenario(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'keda', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $supplierProduct->update(['external_code' => '31']);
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
     * @return array<string, mixed>
     */
    private function callbackParams(string $attemptNo, string $orderStatus): array
    {
        return ['orderSn' => 'K20251208001', 'apiOrderSn' => $attemptNo, 'orderPrice' => 98.8, 'orderStatus' => $orderStatus];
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
     * @param array<string, string> $config
     */
    private function request(array $config): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '31', $config);
    }

    private function driver(): KedaDriver
    {
        return ApplicationContext::getContainer()->get(KedaDriver::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(array $body): void
    {
        $this->http->responses = [['status' => 200, 'body' => (string) json_encode($body, JSON_UNESCAPED_UNICODE)]];
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
