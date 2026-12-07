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
use App\Supplier\Driver\YezongDriver;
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
 * 叶总（订单中控）驱动：k=v& 拼接后直接接 secret 的小写 md5 签名、下单、查单、余额、回调（docs/叶总.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class YezongDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'http://yz.test/',
        'api_key' => 'AK_TEST',
        'api_secret' => 'yz_secret',
        'notify_url' => 'https://pb.test/notify/supplier/yz',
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
        $this->assertInstanceOf(YezongDriver::class, make(SupplierDriverRegistry::class)->find('yezong'));
    }

    public function testSignMatchesDocumentExample()
    {
        // 文档第 3 节演算示例的参数和拼接串（文档的示例 secret 格式像 Twilio 密钥，GitHub 不让推，这里换一个）
        $this->assertSame(md5('account=13812340370&api_key=AK20260828ABCDEF12&out_order_no=TEST202608280001&product_code=HF_UNICOM_100&timestamp=1700000000demo_secret'), YezongDriver::sign([
            'api_key' => 'AK20260828ABCDEF12',
            'out_order_no' => 'TEST202608280001',
            'product_code' => 'HF_UNICOM_100',
            'account' => '13812340370',
            'timestamp' => '1700000000',
            'sign' => 'x',
        ], 'demo_secret'));
        // 数字值按字符串算
        $this->assertSame(md5('a=1&b=2s'), YezongDriver::sign(['b' => 2, 'a' => '1'], 's'));
    }

    public function testRechargeSendsSignedJsonAndMapsReplies()
    {
        $this->respond(['code' => 0, 'msg' => 'ok', 'data' => ['order_no' => '2189762338855362561', 'out_order_no' => 'A0001', 'status' => 'recharging', 'price' => 9850]]);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, '2189762338855362561'], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_JSON', 'http://yz.test/api/open/order/create'], [$sent['method'], $sent['url']]);
        $payload = $sent['payload'];
        $this->assertSame(
            ['product_code' => 'HF_CMCC_100', 'account' => '13800138000', 'out_order_no' => 'A0001', 'notify_url' => self::CONFIG['notify_url'], 'api_key' => 'AK_TEST'],
            array_diff_key($payload, ['timestamp' => 1, 'sign' => 1]),
        );
        $this->assertEqualsWithDelta(time(), (int) $payload['timestamp'], 5);
        $this->assertSame(YezongDriver::sign($payload, 'yz_secret'), $payload['sign']);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true));

        // 重复提交：按原订单的状态，没有数据时处理中
        $this->respond(['code' => 4010, 'msg' => '订单已存在', 'data' => ['order_no' => 'P1', 'status' => 'success']]);
        $this->assertSame(RechargeStatus::Success, $this->driver()->recharge($this->request())->status);
        $this->respond(['code' => 4010, 'msg' => '订单已存在']);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed]);

        // 明确没建单：判失败换下一家
        foreach (['4001' => '签名错误', '4005' => '产品编码无效或已下架', '4007' => '余额不足', '4008' => '账号黑名单'] as $code => $msg) {
            $this->respond(['code' => (int) $code, 'msg' => $msg]);
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$msg}"], [$result->status, $result->message]);
        }
        // 5000、其他 code、没拿到返回：转人工
        foreach ([[200, '{"code":5000,"msg":"服务器内部错误"}'], [200, '{"code":9999}'], [502, '<html></html>'], [200, '{"msg":"x"}']] as [$status, $raw]) {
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
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['out_order_no']);
        }
    }

    public function testQueryMapsStates()
    {
        $submittedAt = time() - 30;
        foreach (['success' => RechargeStatus::Success, 'failed' => RechargeStatus::Failed, 'resold' => RechargeStatus::Failed, 'recharging' => RechargeStatus::Processing, 'aftersale' => RechargeStatus::Processing] as $state => $expected) {
            $result = $this->queryWith(['code' => 0, 'msg' => 'ok', 'data' => ['order_no' => 'P1', 'out_order_no' => 'A0001', 'status' => $state, 'voucher' => $state === 'success' ? '运营商流水号：10086' : '']], $submittedAt);
            $this->assertSame([$expected, false, 'P1'], [$result->status, $result->notFound, $result->supplierOrderNo], $state);
            $this->assertSame($state === 'resold', $result->abnormalIfSucceeded, $state);
        }
        $this->assertSame('凭证：运营商流水号：10086', $this->queryWith(['code' => 0, 'data' => ['out_order_no' => 'A0001', 'status' => 'success', 'voucher' => '运营商流水号：10086']], $submittedAt)->message);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_JSON', 'http://yz.test/api/open/order/query'], [$sent['method'], $sent['url']]);
        $this->assertSame(['out_order_no' => 'A0001', 'api_key' => 'AK_TEST'], array_diff_key($sent['payload'], ['timestamp' => 1, 'sign' => 1]));

        // 订单不存在：不满 2 分钟只记录，满了判失败
        $this->assertSame([RechargeStatus::Processing, true], [($r = $this->queryWith(['code' => 4009, 'msg' => '订单不存在'], $submittedAt))->status, $r->notFound]);
        $this->assertSame([RechargeStatus::Failed, true], [($r = $this->queryWith(['code' => 4009, 'msg' => '订单不存在'], time() - 121))->status, $r->notFound]);
        // 报错、订单号对不上：处理中
        foreach ([['code' => 4001, 'msg' => '签名错误'], ['code' => 0, 'data' => ['out_order_no' => 'OTHER', 'status' => 'success']], ['code' => 5000]] as $body) {
            $result = $this->queryWith($body, $submittedAt);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound]);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testBalance()
    {
        $this->respond(['code' => 0, 'msg' => 'OK', 'data' => ['user_id' => 10086, 'balance' => '12580.00', 'currency' => 'CNY']]);
        $this->assertSame('12580.00', $this->driver()->balance(self::CONFIG));
        $this->assertSame('http://yz.test/api/open/balance/query', $this->http->requests[0]['url']);
        $this->assertSame(['api_key', 'timestamp', 'sign'], array_keys($this->http->requests[0]['payload']));

        $this->respond(['code' => 4004, 'msg' => 'api_key 无效']);
        $this->expectException(RuntimeException::class);
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => 0, 'data' => ['order_no' => 'P20261207001', 'status' => 'recharging']]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame('HF_CMCC_100', $this->http->requests[0]['payload']['product_code']);

        // 签名不对、没签名：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, 'success');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 售后中（非终态）：照常应答，订单不变
        $this->assertSame([200, 'OK'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 'aftersale'))));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功：订单成功，记下上游订单号和凭证
        $this->assertSame([200, 'OK'], $this->supplierCallback($supplier, $this->signed($params)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $attempt = OrderAttempt::find($attempt->id);
        $this->assertSame('P20261207001', $attempt->supplier_order_no);
        $this->assertStringContainsString('1008620261207', (string) $attempt->message);

        // 成功后又回调已返销：不退款，订单转异常人工处理
        $balance = (string) Merchant::find($merchant->id)->balance;
        $this->assertSame([200, 'OK'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, 'resold'))));
        $this->assertSame([Order::STATUS_ABNORMAL, true], [Order::find($order->id)->status, Order::find($order->id)->manual_only]);
        $this->assertSame($balance, (string) Merchant::find($merchant->id)->balance, '不退款');
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => 0, 'data' => ['order_no' => 'P20261207001', 'status' => 'recharging']]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        // 失败回调不带 voucher / provider_order_no，带 msg；timestamp 是数字
        $params = ['out_order_no' => $attempt->attempt_no, 'order_no' => 'P20261207001', 'status' => 'failed', 'status_text' => '已失败', 'account' => '13800138000', 'timestamp' => time(), 'msg' => '订单超时未完成，系统自动关闭'];
        $this->assertSame([200, 'OK'], $this->supplierCallback($supplier, $this->signed($params)));
        $attempt = OrderAttempt::find($attempt->id);
        $this->assertSame(OrderAttempt::STATUS_FAILED, $attempt->status);
        $this->assertStringContainsString('系统自动关闭', (string) $attempt->message);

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
        $supplier->update(['driver' => 'yezong', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.50');
        $supplierProduct->update(['external_code' => 'HF_CMCC_100']);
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
     * 照文档第 6 节的字段造一份回调。
     *
     * @return array<string, mixed>
     */
    private function callbackParams(string $attemptNo, string $status): array
    {
        $params = ['out_order_no' => $attemptNo, 'order_no' => 'P20261207001', 'status' => $status, 'status_text' => '已成功', 'account' => '13800138000', 'timestamp' => (string) time()];
        if ($status === 'success') {
            $params += ['voucher' => '运营商流水号：1008620261207', 'provider_order_no' => '20261207141657002'];
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function signed(array $params): array
    {
        return $params + ['sign' => YezongDriver::sign($params, 'yz_secret')];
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
    private function queryWith(array $body, int $submittedAt): RechargeResult
    {
        $this->http->requests = [];
        $this->respond($body);

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF_CMCC_100', self::CONFIG, 'P1', null, $submittedAt));
    }

    private function request(): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF_CMCC_100', self::CONFIG);
    }

    private function driver(): YezongDriver
    {
        return ApplicationContext::getContainer()->get(YezongDriver::class);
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
