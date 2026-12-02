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
use App\Supplier\Driver\ZhijieyiDriver;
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
 * 智界奕驱动：k=v&...&key= 的小写 md5 签名、下单、查单（查不到满 2 分钟判失败）、余额、回调验签（docs/智界奕.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class ZhijieyiDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://zjy.test/',
        'mch_id' => '15',
        'key' => 'zjy_key',
        'notify_url' => 'https://pb.test/notify/supplier/zjy',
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
        $this->assertInstanceOf(ZhijieyiDriver::class, make(SupplierDriverRegistry::class)->find('zhijieyi'));
    }

    public function testSignMatchesDocument()
    {
        // 文档「签名规范」截图里的示例
        $params = ['account' => '13436042714', 'mchId' => '1', 'mchOrderNo' => '20260421230703G7R6QF1', 'money' => '10', 'num' => '1', 'productId' => '763c3d67ad60'];
        $this->assertSame('23abd3c1f8415d9da4e433cc5526a0e6', ZhijieyiDriver::sign($params, 'd3f8363ced371b12d222db66e74a2d24'));
        // sign、notifyUrl、certificate 和空值不参与；数字 0 参与
        $this->assertSame(
            md5('a=0&b=x&key=k'),
            ZhijieyiDriver::sign(['b' => 'x', 'a' => 0, 'empty' => '', 'sign' => 's', 'notifyUrl' => 'http://n', 'certificate' => 'c'], 'k'),
        );
        $this->assertSame('1970-01-01 08:00:00', ZhijieyiDriver::beijingTime(0), '北京时间');
    }

    public function testRechargeSendsSignedFormAndMapsReplies()
    {
        $this->respond($this->reply(1, ['sysOrderNo' => 'S20211230225106GLxNRSINHV', 'mchOrderNo' => 'A0001', 'deductMoney' => 98.5], '创单成功'));
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, 'S20211230225106GLxNRSINHV'], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'https://zjy.test/create'], [$sent['method'], $sent['url']]);
        $form = $sent['payload'];
        $this->assertSame(['mchId' => '15', 'mchOrderNo' => 'A0001', 'money' => '100', 'productId' => '5ceffa0e5e7e', 'account' => '13800138000', 'notifyUrl' => self::CONFIG['notify_url']], array_diff_key($form, ['sign' => 1]));
        $this->assertSame(ZhijieyiDriver::sign($form, 'zjy_key'), $form['sign']);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true));

        // 99 订单已存在、9999 系统异常：按处理中等查单，不判失败、不转人工
        foreach ([99 => '订单已存在', 9999 => '系统异常'] as $code => $message) {
            $this->respond($this->reply($code, null, $message));
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed], (string) $code);
        }
        // 其他 code：判失败换下一家
        foreach ([1009 => '商户余额不足', 1010 => '异常错误，订单创建失败', 1011 => 'IP不在白名单'] as $code => $message) {
            $this->respond($this->reply($code, null, $message));
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$message}"], [$result->status, $result->message]);
        }
        // 没拿到返回值：转人工
        foreach ([[502, '<html>Bad Gateway</html>'], [200, '{"msg":"x"}']] as [$status, $raw]) {
            $this->http->responses = [['status' => $status, 'body' => $raw]];
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->callFailed], $raw);
        }
        // 连不上：带着请求报文报调用异常
        $this->http->responses = [['exception' => 'cURL error 28: timed out']];
        try {
            $this->driver()->recharge($this->request());
            $this->fail('应该抛异常');
        } catch (UnclearResultException $e) {
            $this->assertTrue($e->result->callFailed);
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['mchOrderNo']);
        }
    }

    public function testQueryMapsStatuses()
    {
        $submittedAt = time() - 30;
        foreach ([2 => RechargeStatus::Success, 3 => RechargeStatus::Failed, 1 => RechargeStatus::Processing, 0 => RechargeStatus::Processing] as $status => $expected) {
            $result = $this->queryWith($this->reply(1, $this->order($status, 'A0001'), '查询成功'), $submittedAt);
            $this->assertSame([$expected, 'S2021', false], [$result->status, $result->supplierOrderNo, $result->notFound], (string) $status);
        }
        $sent = $this->http->requests[0];
        $this->assertSame('https://zjy.test/queryOrder', $sent['url']);
        $this->assertSame(['mchId' => '15', 'mchOrderNo' => 'A0001', 'createTime' => ZhijieyiDriver::beijingTime($submittedAt)], array_diff_key($sent['payload'], ['sign' => 1]));

        // 订单不存在：提交不满 2 分钟只记录，满了判失败；都标记查无此单
        $result = $this->queryWith($this->reply(3, null, '订单不存在'), $submittedAt);
        $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->notFound]);
        $result = $this->queryWith($this->reply(3, null, '订单不存在'), time() - 121);
        $this->assertSame([RechargeStatus::Failed, true], [$result->status, $result->notFound]);
        $this->assertStringContainsString('满 2 分钟', (string) $result->message);

        // 单号对不上、其他 code、无法解析：处理中
        foreach ([$this->reply(1, $this->order(2, 'OTHER')), $this->reply(1012, null, '订单只可查询当前时间近4天的'), $this->reply(1011, null, 'IP不在白名单')] as $body) {
            $result = $this->queryWith($body, $submittedAt);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound]);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testBalance()
    {
        $this->respond($this->reply(1, ['balance' => '-86.80', 'credit' => '10.00'], '查询成功'));
        $this->assertSame('-86.80', $this->driver()->balance(self::CONFIG));
        $this->assertSame(['https://zjy.test/queryBalance', ['mchId' => '15']], [$this->http->requests[0]['url'], array_diff_key($this->http->requests[0]['payload'], ['sign' => 1])]);

        $this->respond($this->reply(1001, null, '商户信息不存在'));
        $this->expectException(RuntimeException::class);
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond($this->reply(1, ['sysOrderNo' => 'S2021', 'mchOrderNo' => 'x']));
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame([Order::STATUS_PROCESSING, 'S2021'], [Order::find($order->id)->status, $attempt->supplier_order_no]);

        // 签名不对、没签名：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, '2');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 其他状态：照常应答，订单不变（卡单）
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, '1'))));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 充值成功：订单成功；certificate 不参与签名
        $this->http->requests = [];
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($params) + ['certificate' => '121343926438723472376428']));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame([], $this->http->requests);
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond($this->reply(1, ['sysOrderNo' => 'S2021']));
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, '3'))));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
    }

    public function testCancelStopsOrder()
    {
        $request = new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '5ceffa0e5e7e', self::CONFIG, null, null, 1767225600);
        $this->respond(['code' => 1, 'msg' => '成功', 'data' => ['stop_status' => 1]]);
        $this->assertSame(CancelStatus::Accepted, $this->driver()->cancel($request)->status);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'https://zjy.test/stopOrder'], [$sent['method'], $sent['url']]);
        $this->assertSame(['A0001', ZhijieyiDriver::beijingTime(1767225600)], [$sent['payload']['mchOrderNo'], $sent['payload']['createTime']]);
        $this->assertSame(ZhijieyiDriver::sign(array_diff_key($sent['payload'], ['sign' => 1]), 'zjy_key'), $sent['payload']['sign']);

        $this->respond(['code' => 1, 'msg' => '成功', 'data' => ['stop_status' => 0]]);
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($request)->status);
        $this->respond(['code' => 3, 'msg' => '订单不存在']);
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($request)->status);
        $this->respond(['code' => 9999, 'msg' => '系统异常']);
        $this->assertSame(CancelStatus::Unclear, $this->driver()->cancel($request)->status);
    }

    /**
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function scenario(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'zhijieyi', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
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
     * 照文档「异步通知接口」的字段造一份回调（表单）。
     *
     * @return array<string, string>
     */
    private function callbackParams(string $attemptNo, string $status): array
    {
        return ['mchId' => '15', 'mchOrderNo' => $attemptNo, 'sysOrderNo' => 'S2021', 'account' => '13800138000', 'money' => '100.0000', 'num' => '1', 'status' => $status];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['sign' => ZhijieyiDriver::sign($params, 'zjy_key')];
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
     * @return array<string, mixed>
     */
    private function order(int $status, string $mchOrderNo): array
    {
        return ['mchId' => '15', 'sysOrderNo' => 'S2021', 'mchOrderNo' => $mchOrderNo, 'account' => '13800138000', 'money' => '100.0000', 'status' => $status, 'certificate' => ''];
    }

    /**
     * @return array<string, mixed>
     */
    private function reply(int $code, mixed $data, string $msg = '成功'): array
    {
        return ['code' => $code, 'msg' => $msg, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function queryWith(array $body, int $submittedAt): RechargeResult
    {
        $this->http->requests = [];
        $this->respond($body);

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '5ceffa0e5e7e', self::CONFIG, 'S2021', null, $submittedAt));
    }

    private function request(): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '5ceffa0e5e7e', self::CONFIG);
    }

    private function driver(): ZhijieyiDriver
    {
        return ApplicationContext::getContainer()->get(ZhijieyiDriver::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(array $body, int $status = 200): void
    {
        $this->http->responses = [['status' => $status, 'body' => (string) json_encode($body, JSON_UNESCAPED_UNICODE)]];
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
