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
use App\Supplier\Driver\ZhichongDriver;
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
 * 直充接口驱动：appSecret 参与排序的 md5 签名、话费直充、3 分钟后才查单、余额、商品同步、订单通知（docs/直充接口文档.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class ZhichongDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'http://1.2.3.4:8921/',
        'app_id' => 'TESTAPPID',
        'app_secret' => 'zc_secret',
        'notify_url' => 'https://pb.test/notify/supplier/zc',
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
        $this->assertInstanceOf(ZhichongDriver::class, make(SupplierDriverRegistry::class)->find('zhichong'));
    }

    public function testSignAndTimestamp()
    {
        // 文档签名示例
        $this->assertSame('27a602528936b51935e672f199031200', ZhichongDriver::sign([
            'appId' => 'TESTAPPID', 'outOrderId' => '2975857684279803', 'itemId' => '100001', 'amount' => '1',
            'callbackUrl' => 'http://127.0.0.1:8921/api/callback/test', 'timestamp' => '20260115093012001', 'uuid' => '18898810602',
            'ext1' => '', 'sign' => 'x',
        ], 'TESTAPPSECRET'));
        // 北京时间 yyyyMMddHHmmssSSS
        $this->assertSame('20260115093012001', ZhichongDriver::timestamp(1768440612.0015));
    }

    public function testRechargeSendsSignedFormAndMapsCodes()
    {
        $this->respond(['code' => '00', 'msg' => '下单成功', 'orderId' => '202601150930120001', 'outOrderId' => 'A0001', 'cost' => '98.5']);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, '202601150930120001'], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'http://1.2.3.4:8921/api/hf/order/submit'], [$sent['method'], $sent['url']]);
        $form = $sent['payload'];
        $this->assertSame(
            ['appId' => 'TESTAPPID', 'outOrderId' => 'A0001', 'uuid' => '13800138000', 'itemId' => '100001', 'itemFace' => '100', 'isp' => 'yd', 'provinceName' => '广东', 'callbackUrl' => self::CONFIG['notify_url']],
            array_diff_key($form, ['timestamp' => 1, 'sign' => 1]),
        );
        $this->assertMatchesRegularExpression('/^\d{17}$/', $form['timestamp']);
        $this->assertSame(ZhichongDriver::sign($form, 'zc_secret'), $form['sign']);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true));
        $this->assertStringNotContainsString('zc_secret', (string) $result->request);

        // 明确失败：判失败换下一家
        foreach (['-12' => '参数错误', '-14' => '鉴权失败', '-15' => '订购失败', '-18' => '余额不足'] as $code => $msg) {
            $this->respond(['code' => (string) $code, 'msg' => $msg]);
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$msg}"], [$result->status, $result->message]);
        }
        // 存疑（-16 重复下单、-99 系统异常）、文档外的码、没拿到返回：转人工
        foreach ([[200, '{"code":"-16","msg":"重复下单"}'], [200, '{"code":"-99"}'], [200, '{"code":"-30"}'], [502, '<html></html>'], [200, '']] as [$status, $raw]) {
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
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['outOrderId']);
        }
    }

    public function testQueryWaitsThreeMinutesAndMapsStatus()
    {
        // 不满 3 分钟：不发请求
        $result = $this->queryWith(['code' => '00', 'outOrderId' => 'A0001', 'orderStatus' => '2'], time() - 100);
        $this->assertSame([RechargeStatus::Processing, []], [$result->status, $this->http->requests]);

        $submittedAt = time() - 200;
        foreach (['2' => RechargeStatus::Success, '3' => RechargeStatus::Failed, '1' => RechargeStatus::Processing] as $status => $expected) {
            $result = $this->queryWith(['code' => '00', 'msg' => '查询成功', 'orderId' => 'P1', 'outOrderId' => 'A0001', 'orderStatus' => $status, 'orderDesc' => '描述', 'ext1' => 'SER1'], $submittedAt);
            $this->assertSame([$expected, false, 'P1'], [$result->status, $result->notFound, $result->supplierOrderNo], (string) $status);
        }
        $this->assertSame('流水号：SER1', $this->queryWith(['code' => '00', 'outOrderId' => 'A0001', 'orderStatus' => '2', 'ext1' => 'SER1'], $submittedAt)->message);
        $sent = $this->http->requests[0];
        $this->assertSame('http://1.2.3.4:8921/api/order/query', $sent['url']);
        $this->assertSame(['appId' => 'TESTAPPID', 'outOrderId' => 'A0001'], array_diff_key($sent['payload'], ['timestamp' => 1, 'sign' => 1]));

        // 未查询到订单（满 3 分钟）：判失败
        $result = $this->queryWith(['code' => '00', 'outOrderId' => 'A0001', 'orderStatus' => '4'], $submittedAt);
        $this->assertSame([RechargeStatus::Failed, true], [$result->status, $result->notFound]);
        // 查询失败、订单号对不上、状态不认识：处理中
        foreach ([['code' => '-14', 'msg' => '鉴权失败'], ['code' => '00', 'outOrderId' => 'OTHER', 'orderStatus' => '2'], ['code' => '00', 'outOrderId' => 'A0001', 'orderStatus' => '9']] as $body) {
            $result = $this->queryWith($body, $submittedAt);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound]);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testBalanceAndProducts()
    {
        $this->respond(['code' => '00', 'msg' => '查询成功', 'balance' => '6788.654', 'creditQuota' => '100000']);
        $this->assertSame('6788.654', $this->driver()->balance(self::CONFIG));
        $this->assertSame('http://1.2.3.4:8921/api/account/balance', $this->http->requests[0]['url']);

        $this->respond(['code' => '00', 'msg' => '查询成功', 'data' => [
            ['itemId' => '100001', 'itemName' => '移动话费100元', 'itemType' => '0', 'itemFace' => '100元', 'itemVal' => '100', 'status' => '1', 'price' => '98'],
            ['itemId' => '100002', 'itemName' => '联通话费50元', 'itemType' => '0', 'itemFace' => '50元', 'itemVal' => '50', 'status' => '0', 'price' => '49'],
            ['itemId' => '100006', 'itemName' => '测试提卡', 'itemType' => '1', 'itemFace' => '10', 'itemVal' => '10', 'status' => '1', 'price' => '10'],
        ]]);
        $products = $this->driver()->upstreamProducts(self::CONFIG);
        $this->assertCount(2, $products, '卡券不要');
        $this->assertSame(['100001', '移动话费100元', '98', 100, ['cmcc'], true, '100元'], [$products[0]->code, $products[0]->name, $products[0]->price, $products[0]->faceValue, $products[0]->operators, $products[0]->onSale, $products[0]->note]);
        $this->assertSame([['cucc'], false], [$products[1]->operators, $products[1]->onSale]);

        $this->respond(['code' => '-14', 'msg' => '鉴权失败']);
        $this->expectException(RuntimeException::class);
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => '00', 'msg' => '下单成功', 'orderId' => 'P20261212001']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        // 签名不对、没签名、appId 不对：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, '2');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['appId' => 'OTHER'] + $params)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功：订单成功，记下平台订单号和流水号
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($params)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $attempt = OrderAttempt::find($attempt->id);
        $this->assertSame('P20261212001', $attempt->supplier_order_no);
        $this->assertStringContainsString('SER20261212001', (string) $attempt->message);
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => '00', 'msg' => '下单成功', 'orderId' => 'P20261212001']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        // 失败时 ext 为空，空值不参与签名
        $params = ['ext1' => '', 'orderDesc' => '运营商维护'] + $this->callbackParams($attempt->attempt_no, '3');
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($params)));
        $attempt = OrderAttempt::find($attempt->id);
        $this->assertSame(OrderAttempt::STATUS_FAILED, $attempt->status);
        $this->assertStringContainsString('运营商维护', (string) $attempt->message);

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
        $supplier->update(['driver' => 'zhichong', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.50');
        $supplierProduct->update(['external_code' => '100001']);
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
     * 照文档「订单通知接口」的字段造一份通知。
     *
     * @return array<string, string>
     */
    private function callbackParams(string $attemptNo, string $status): array
    {
        return ['appId' => 'TESTAPPID', 'orderId' => 'P20261212001', 'outOrderId' => $attemptNo, 'orderStatus' => $status, 'orderDesc' => '充值成功', 'completeTime' => '20261212093012', 'ext1' => 'SER20261212001'];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['sign' => ZhichongDriver::sign($params, 'zc_secret')];
    }

    /**
     * @param array<string, string> $params
     * @return array{0: int, 1: string}
     */
    private function supplierCallback(Supplier $supplier, array $params): array
    {
        $response = $this->client->request('POST', "/notify/supplier/{$supplier->code}", ['form_params' => $params, 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']]);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function queryWith(array $body, int $submittedAt): RechargeResult
    {
        $this->http->requests = [];
        $this->respond($body);

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '100001', self::CONFIG, 'P1', null, $submittedAt));
    }

    private function request(): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '100001', self::CONFIG);
    }

    private function driver(): ZhichongDriver
    {
        return ApplicationContext::getContainer()->get(ZhichongDriver::class);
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
