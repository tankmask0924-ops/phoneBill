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
use App\Supplier\Driver\YingfengDriver;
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

use function Hyperf\Support\make;

/**
 * 盈蜂核销驱动：k=v& 拼接 + &key= 的小写 md5 签名、过期时间取供应商商品编码、下单、查单、回调（docs/盈蜂核销话费接口文档.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class YingfengDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'http://yf.test/',
        'mchid' => 'M10086',
        'key' => 'yf_key',
        'default_timeout' => '86400',
        'format' => 'form',
        'notify_url' => 'https://pb.test/notify/supplier/yf',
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
        $this->assertInstanceOf(YingfengDriver::class, make(SupplierDriverRegistry::class)->find('yingfeng'));
        $this->assertNull($this->driver()->balance(self::CONFIG), '上游没有余额接口');
    }

    public function testSignAndTimeout()
    {
        // 按文档：按名 ASCII 升序 k=v&...，末尾 &key=密钥，md5 小写；sign 不参与，空字符串也参与
        $this->assertSame(
            md5('money=100&notify=http://baidu.com&orderid=20221117233723&rand=166869&tel=1822233445&teltype=2&timeout=86400&key=secret'),
            YingfengDriver::sign(['tel' => '1822233445', 'teltype' => '2', 'orderid' => '20221117233723', 'money' => '100', 'timeout' => '86400', 'notify' => 'http://baidu.com', 'rand' => '166869', 'sign' => 'x'], 'secret'),
        );
        $this->assertSame(md5('a=&b=1&key=k'), YingfengDriver::sign(['b' => '1', 'a' => ''], 'k'));
        // 过期时间：商品编码是秒数用它，否则用默认值
        $this->assertSame(['1800', '86400', '86400', null], [YingfengDriver::timeout('1800', '86400'), YingfengDriver::timeout('SLOW', '86400'), YingfengDriver::timeout('', '86400'), YingfengDriver::timeout('x', '')]);
    }

    public function testRechargeSendsSignedFormAndMapsReplies()
    {
        $this->respond(['code' => '200', 'msg' => 'success', 'orderid' => 'A0001']);
        $result = $this->driver()->recharge($this->request('1800'));
        $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'http://yf.test/api/v2/order/audit/add'], [$sent['method'], $sent['url']]);
        $form = $sent['payload'];
        $this->assertSame(
            ['mchid' => 'M10086', 'tel' => '13800138000', 'teltype' => '2', 'orderid' => 'A0001', 'money' => '100', 'timeout' => '1800', 'notify' => self::CONFIG['notify_url']],
            array_diff_key($form, ['rand' => 1, 'sign' => 1]),
        );
        $this->assertMatchesRegularExpression('/^[1-9]\d{5}$/', $form['rand']);
        $this->assertSame(YingfengDriver::sign(array_diff_key($form, ['sign' => 1]), 'yf_key'), $form['sign']);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true));

        // 选了 JSON 提交
        $this->http->requests = [];
        $this->driver()->recharge(new RechargeRequest('A0001', '13800138000', 100, 'ctcc', '广东', 'SLOW', ['format' => 'json'] + self::CONFIG));
        $this->assertSame(['POST_JSON', '1', '86400'], [$this->http->requests[0]['method'], $this->http->requests[0]['payload']['teltype'], $this->http->requests[0]['payload']['timeout']], '电信、商品编码不是秒数用默认值');

        // 明确失败：判失败换下一家
        foreach (['40002' => '商户余额不足', '40005' => '签名验证失败', '400' => '参数缺失'] as $code => $msg) {
            $this->respond(['code' => (string) $code, 'msg' => $msg]);
            $result = $this->driver()->recharge($this->request('1800'));
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$msg}"], [$result->status, $result->message]);
        }
        // 500 / 520 等网络问题、其他 code、没拿到返回：转人工
        foreach ([[200, '{"code":"500","msg":"error"}'], [200, '{"code":"520"}'], [200, '{"code":"99999"}'], [502, '<html></html>'], [200, '{"msg":"x"}']] as [$status, $raw]) {
            $this->http->responses = [['status' => $status, 'body' => $raw]];
            $result = $this->driver()->recharge($this->request('1800'));
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->callFailed], $raw);
        }
        // 广电、没配过期时间：不发请求，判失败
        $this->http->requests = [];
        $this->assertSame(RechargeStatus::Failed, $this->driver()->recharge(new RechargeRequest('A0001', '19200000000', 100, 'cbn', '广东', '1800', self::CONFIG))->status);
        $this->assertSame(RechargeStatus::Failed, $this->driver()->recharge(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'X', ['default_timeout' => ''] + self::CONFIG))->status);
        $this->assertSame([], $this->http->requests);
        // 连不上
        $this->http->responses = [['exception' => 'cURL error 28: timed out']];
        try {
            $this->driver()->recharge($this->request('1800'));
            $this->fail('应该抛异常');
        } catch (UnclearResultException $e) {
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['orderid']);
        }
    }

    public function testQueryMapsStates()
    {
        $submittedAt = time() - 30;
        foreach (['1' => RechargeStatus::Success, '2' => RechargeStatus::Failed, '0' => RechargeStatus::Processing] as $state => $expected) {
            $result = $this->queryWith(['code' => '200', 'msg' => 'success', 'data' => $state], $submittedAt);
            $this->assertSame([$expected, false], [$result->status, $result->notFound], (string) $state);
        }
        $this->assertTrue($this->queryWith(['code' => '200', 'data' => '2'], $submittedAt)->abnormalIfSucceeded, '查单失败在已成功时转人工');
        $sent = $this->http->requests[0];
        $this->assertSame('http://yf.test/api/v2/order/audit/query', $sent['url']);
        $this->assertSame(['mchid' => 'M10086', 'orderid' => 'A0001', 'sign' => YingfengDriver::sign(['mchid' => 'M10086', 'orderid' => 'A0001'], 'yf_key')], $sent['payload']);

        // 订单不存在：不满 2 分钟只记录，满了判失败
        $this->assertSame([RechargeStatus::Processing, true], [($r = $this->queryWith(['code' => '200', 'data' => '3'], $submittedAt))->status, $r->notFound]);
        $this->assertSame([RechargeStatus::Failed, true], [($r = $this->queryWith(['code' => '200', 'data' => '3'], time() - 121))->status, $r->notFound]);
        // 报错、无法解析：处理中
        foreach ([['code' => '40005', 'msg' => '签名验证失败'], ['code' => '200', 'data' => '9']] as $body) {
            $result = $this->queryWith($body, $submittedAt);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound]);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => '200', 'msg' => 'success']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame('1800', $this->http->requests[0]['payload']['timeout'], '过期时间取供应商商品编码');

        // 签名不对、没签名、商户号不对：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, '1');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['mchid' => 'OTHER'] + $params)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 充值中（pay_orderid 为空，去掉空值签名也认）：照常应答，订单不变
        $processing = ['pay_orderid' => ''] + $this->callbackParams($attempt->attempt_no, '0');
        $processing['sign'] = YingfengDriver::sign(array_filter($processing, static fn ($v) => $v !== ''), 'yf_key');
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $processing));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功：订单成功，记下平台订单号和官方支付号
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($params)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $attempt = OrderAttempt::find($attempt->id);
        $this->assertSame('P20261201001', $attempt->supplier_order_no);
        $this->assertStringContainsString('4200001234', (string) $attempt->message);

        // 成功后又回调已退款：不退款，订单转异常人工处理
        $balance = (string) Merchant::find($merchant->id)->balance;
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, '2'))));
        $this->assertSame([Order::STATUS_ABNORMAL, true], [Order::find($order->id)->status, Order::find($order->id)->manual_only]);
        $this->assertSame($balance, (string) Merchant::find($merchant->id)->balance, '不退款');
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['code' => '200', 'msg' => 'success']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed(['pay_orderid' => ''] + $this->callbackParams($attempt->attempt_no, '3'))));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
    }

    public function testCancelByOrderId()
    {
        $this->respond(['code' => '200', 'msg' => 'success']);
        $this->assertSame(CancelStatus::Accepted, $this->driver()->cancel($this->request('1800'))->status);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'http://yf.test/api/v2/order/audit/cancel'], [$sent['method'], $sent['url']]);
        $this->assertSame(['mchid' => 'M10086', 'orderid' => 'A0001'], array_diff_key($sent['payload'], ['sign' => 1]));
        $this->assertSame(YingfengDriver::sign(['mchid' => 'M10086', 'orderid' => 'A0001'], 'yf_key'), $sent['payload']['sign']);

        $this->respond(['code' => '400', 'msg' => '参数缺失']);
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($this->request('1800'))->status);
        $this->respond(['code' => '520', 'msg' => 'error']);
        $this->assertSame(CancelStatus::Unclear, $this->driver()->cancel($this->request('1800'))->status);
    }

    /**
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function scenario(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'yingfeng', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $supplierProduct->update(['external_code' => '1800']);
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
     * 照文档「回调通知」的字段造一份回调（表单）。
     *
     * @return array<string, string>
     */
    private function callbackParams(string $attemptNo, string $status): array
    {
        return ['mchid' => 'M10086', 'orderid' => $attemptNo, 'pay_orderid' => '4200001234', 'platform_orderid' => 'P20261201001', 'tel' => '13800138000', 'money' => '100', 'status' => $status];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['sign' => YingfengDriver::sign($params, 'yf_key')];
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

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '1800', self::CONFIG, null, null, $submittedAt));
    }

    private function request(string $externalCode): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', $externalCode, self::CONFIG);
    }

    private function driver(): YingfengDriver
    {
        return ApplicationContext::getContainer()->get(YingfengDriver::class);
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
