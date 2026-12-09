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
use App\Supplier\Driver\HuishengDriver;
use App\Supplier\Driver\PikoudaiDriver;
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
 * 天津惠省驱动：和皮口袋同一套平台，多一种面值下单（docs/天津惠省虚拟商品分销平台接口文档.md）。
 * 签名、结果判定、查单、回调的细节在 PikoudaiDriverTest 里测，这里只测惠省自己的部分和整条链路。
 *
 * @internal
 * @coversNothing
 */
class HuishengDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://hs.test',
        'merchant_no' => '81447134257641295872',
        'secret' => 'hs_secret',
        'mode' => 'face',
        'notify_url' => 'https://pb.test/notify/supplier/hs',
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

    public function testRegisteredWithRequiredModeOfThree()
    {
        $driver = ApplicationContext::getContainer()->get(SupplierDriverRegistry::class)->find('huisheng');
        $this->assertInstanceOf(HuishengDriver::class, $driver);
        $this->assertSame('天津惠省（话费）', $driver->name());

        $mode = array_values(array_filter($driver->configSchema(), static fn (array $f) => $f['key'] === 'mode'))[0];
        $this->assertTrue($mode['required']);
        $this->assertSame(['face', 'product', 'any'], array_column($mode['options'], 'value'));

        // 皮口袋不受影响：接入方式选填，只有产品编码 / 任意充两种
        $pikoudai = array_values(array_filter($this->pikoudai()->configSchema(), static fn (array $f) => $f['key'] === 'mode'))[0];
        $this->assertFalse($pikoudai['required']);
        $this->assertSame(['product', 'any'], array_column($pikoudai['options'], 'value'));
    }

    public function testFaceValueMode()
    {
        $this->respond(['code' => 1000, 'message' => '成功', 'data' => ['orderNo' => 'H0001', 'merchantOrderNo' => 'A0001', 'price' => 48.5]]);
        $result = $this->driver()->recharge($this->request(['charge_mode' => '慢充'] + self::CONFIG, 'ctcc', 50));

        $this->assertSame(RechargeStatus::Processing, $result->status);
        $this->assertSame('H0001', $result->supplierOrderNo);
        $sent = $this->http->requests[0];
        $this->assertSame('https://hs.test/api/order/phone', $sent['url']);
        $payload = $sent['payload'];
        $this->assertSame('A0001', $payload['merchant_order_no']);
        $this->assertSame(50, $payload['face_value']);
        $this->assertSame(1, $payload['num']);
        $this->assertSame('电信', $payload['isp_name']);
        $this->assertSame('13800138000', $payload['equity_number']);
        $this->assertSame(self::CONFIG['notify_url'], $payload['notify_url']);
        $this->assertSame('慢充', $payload['charge_mode']);
        $this->assertArrayNotHasKey('product_no', $payload);
        $this->assertArrayNotHasKey('amount', $payload);
        // charge_mode 不参与签名
        $signed = $payload;
        unset($signed['charge_mode']);
        $this->assertSame(PikoudaiDriver::sign($signed, 'hs_secret'), $payload['sign']);

        // 广电不传 isp_name；不是 1000 判失败
        $this->http->requests = [];
        $this->respond(['code' => 1011, 'message' => '禁止进单']);
        $result = $this->driver()->recharge($this->request(self::CONFIG, 'cbn', 100));
        $this->assertSame(RechargeStatus::Failed, $result->status);
        $this->assertStringContainsString('[1011] 禁止进单', $result->message);
        $this->assertArrayNotHasKey('isp_name', $this->http->requests[0]['payload']);
        $this->assertArrayNotHasKey('charge_mode', $this->http->requests[0]['payload']);

        // 1003 订单号重复、1007 系统繁忙：判失败换下一家，不转异常（2026-12-09 定）
        foreach (['1003' => '订单号重复', '1007' => '系统繁忙'] as $code => $label) {
            $code = (string) $code;
            $this->respond(['code' => (int) $code, 'message' => '']);
            $result = $this->driver()->recharge($this->request(self::CONFIG, 'cmcc', 100));
            $this->assertSame(RechargeStatus::Failed, $result->status, $code);
            $this->assertFalse($result->callFailed, $code);
            $this->assertStringContainsString("[{$code}] {$label}", $result->message);
        }
    }

    public function testProductAndAnyModes()
    {
        $this->respond(['code' => 1000, 'message' => '成功', 'data' => ['orderNo' => 'H0002']]);
        $this->driver()->recharge($this->request(['mode' => 'product'] + self::CONFIG, 'cmcc', 100));
        $this->assertSame('https://hs.test/api/order/phone-by-product', $this->http->requests[0]['url']);
        $this->assertSame('31637273772136468485', $this->http->requests[0]['payload']['product_no']);

        $this->respond(['code' => 1000, 'message' => '成功', 'data' => ['orderNo' => 'H0003']]);
        $this->driver()->recharge($this->request(['mode' => 'any'] + self::CONFIG, 'cmcc', 100));
        $this->assertSame('https://hs.test/api/order/phone-any', $this->http->requests[1]['url']);
        $this->assertSame(100, $this->http->requests[1]['payload']['amount']);

        // 皮口袋配了面值下单（后台选不到）也不走 /api/order/phone，按产品编码下单
        $this->respond(['code' => 1000, 'message' => '成功', 'data' => ['orderNo' => 'P0001']]);
        $this->pikoudai()->recharge($this->request(self::CONFIG, 'cmcc', 100));
        $this->assertSame('https://hs.test/api/order/phone-by-product', $this->http->requests[2]['url']);
    }

    public function testOrderSubmittedAndCompletedByCallback()
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'huisheng', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $product = $this->createProduct([$supplierProduct->id => 1]);
        $merchant = $this->createMerchant('200.00');
        $this->openProduct($merchant, $product, ['cmcc' => '99.50']);
        $mobile = $this->createSegment('cmcc', '广东');

        $this->respond(['code' => 1000, 'message' => '成功', 'data' => ['orderNo' => 'H0004', 'merchantOrderNo' => 'x', 'price' => 98.8]]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        ApplicationContext::getContainer()->get(OrderProcessService::class)->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);
        $this->assertSame('H0004', $attempt->supplier_order_no);
        $this->assertStringEndsWith('/api/order/phone', $this->http->requests[0]['url']);
        $this->assertSame(100, $this->http->requests[0]['payload']['face_value']);
        $this->assertSame('移动', $this->http->requests[0]['payload']['isp_name']);

        $params = ['MerchantOrderNo' => $attempt->attempt_no, 'MerchantNo' => self::CONFIG['merchant_no'], 'Payment' => '98.80', 'Status' => 'Success', 'ChannelExtraInfo' => ''];
        $forged = $params + ['Sign' => PikoudaiDriver::sign($params, 'pkd_secret')];
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $forged));
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $params + ['Sign' => PikoudaiDriver::sign($params, 'hs_secret')]));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
    }

    /**
     * @param array<string, string> $config
     */
    private function request(array $config, string $operator, int $faceValue): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', $faceValue, $operator, '广东', '31637273772136468485', $config);
    }

    private function driver(): HuishengDriver
    {
        return ApplicationContext::getContainer()->get(HuishengDriver::class);
    }

    private function pikoudai(): PikoudaiDriver
    {
        return ApplicationContext::getContainer()->get(PikoudaiDriver::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(array $body): void
    {
        $this->http->responses = [['status' => 200, 'body' => json_encode($body, JSON_UNESCAPED_UNICODE)]];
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
     * @param array<string, string> $params
     * @return array{0: int, 1: string}
     */
    private function supplierCallback(Supplier $supplier, array $params): array
    {
        $response = $this->client->request('POST', "/notify/supplier/{$supplier->code}", ['json' => $params, 'headers' => ['Content-Type' => 'application/json']]);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }
}
