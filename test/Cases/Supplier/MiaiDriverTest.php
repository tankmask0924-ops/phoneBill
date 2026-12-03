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
use App\Service\Order\SupplierCallbackService;
use App\Supplier\Driver\MiaiDriver;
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
 * 米爱驱动：k1v1k2v2 + appkey 的小写 md5 签名、下单、查单、余额、不带签名的回调以查单为准（docs/米爱接口文档.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class MiaiDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://miai.test/',
        'app_id' => '100',
        'app_key' => 'miai_key',
        'notify_url' => 'https://pb.test/notify/supplier/miai',
    ];

    private FakeHttpClient $http;

    private FakeOrderDispatcher $dispatcher;

    protected function setUp(): void
    {
        ApplicationContext::setContainer(new Container((new DefinitionSourceFactory())()));
        ApplicationContext::getContainer()->get(ApplicationInterface::class);
        $this->http = new FakeHttpClient();
        $this->dispatcher = new FakeOrderDispatcher();
        ApplicationContext::getContainer()->set(OrderDispatcher::class, $this->dispatcher);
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
        $this->assertInstanceOf(MiaiDriver::class, make(SupplierDriverRegistry::class)->find('miai'));
    }

    public function testSign()
    {
        // 文档「签名算法」：去掉 sign，按名升序拼 k1v1k2v2...，末尾拼 appkey，md5 小写
        $this->assertSame(
            md5('app_id100buy_num1goods_id5mobile13800000000notifyurlhttps://xx.com/cborder_idABC20260810001sign_typeMD5timestamp1754770000appkey'),
            MiaiDriver::sign([
                'sign' => 'x', 'timestamp' => '1754770000', 'app_id' => '100', 'order_id' => 'ABC20260810001', 'sign_type' => 'MD5',
                'goods_id' => '5', 'mobile' => '13800000000', 'buy_num' => '1', 'notifyurl' => 'https://xx.com/cb',
            ], 'appkey'),
        );
    }

    public function testRechargeSendsSignedFormAndMapsReplies()
    {
        $this->respond(['code' => 1, 'msg' => '提交成功', 'data' => ['order_id' => 'API2608100000001']]);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, 'API2608100000001'], [$result->status, $result->callFailed, $result->supplierOrderNo], '下单返回的 order_id 是上游订单号');
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'https://miai.test/api/index/order'], [$sent['method'], $sent['url']]);
        $form = $sent['payload'];
        $this->assertSame(
            ['app_id' => '100', 'order_id' => 'A0001', 'sign_type' => 'MD5', 'goods_id' => '5', 'mobile' => '13800138000', 'buy_num' => '1', 'notifyurl' => self::CONFIG['notify_url']],
            array_diff_key($form, ['timestamp' => 1, 'sign' => 1]),
        );
        $this->assertMatchesRegularExpression('/^\d{10}$/', $form['timestamp']);
        $this->assertSame(MiaiDriver::sign($form, 'miai_key'), $form['sign']);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true), '原始报文不记签名');
        $this->assertStringNotContainsString('miai_key', (string) $result->request);

        // 没配回调域名：notifyurl 不发，也不参与签名
        $this->http->requests = [];
        $this->driver()->recharge($this->request(['notify_url' => ''] + self::CONFIG));
        $form = $this->http->requests[0]['payload'];
        $this->assertArrayNotHasKey('notifyurl', $form);
        $this->assertSame(MiaiDriver::sign($form, 'miai_key'), $form['sign']);

        // 重复提交：上游已有这笔单，按处理中，不判失败、不转人工
        $this->respond(['code' => 0, 'msg' => '该订单已有处理记录，请勿重复提交', 'data' => '']);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed]);
        // 其他 code=0：判失败换下一家
        foreach (['余额不足，请检查余额', '签名错误', '黑名单号码', '权限不足', '缺少参数'] as $message) {
            $this->respond(['code' => 0, 'msg' => $message, 'data' => '']);
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[0] {$message}"], [$result->status, $result->message]);
        }
        // HTTP 不是 200（哪怕带 code=0）、表外的 code、无法解析：不知道建没建单，转人工
        foreach ([[500, '{"code":0,"msg":"系统错误"}'], [502, '<html></html>'], [200, '{"code":500,"msg":"x"}'], [200, '{"msg":"x"}'], [200, '']] as [$status, $raw]) {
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
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['order_id']);
        }
    }

    public function testQueryMapsStatuses()
    {
        foreach ([1 => RechargeStatus::Success, -1 => RechargeStatus::Failed, 0 => RechargeStatus::Processing, 2 => RechargeStatus::Processing, 3 => RechargeStatus::Processing, 4 => RechargeStatus::Processing, 5 => RechargeStatus::Processing, 9 => RechargeStatus::Processing] as $status => $expected) {
            $result = $this->queryWith($this->orderReply('A0001', $status));
            $this->assertSame([$expected, 'API1'], [$result->status, $result->supplierOrderNo], "status={$status}，上游订单号保留下单时的");
        }
        $sent = $this->http->requests[0];
        $this->assertSame('https://miai.test/api/index/order_query', $sent['url']);
        $this->assertSame(['app_id' => '100', 'order_id' => 'A0001', 'sign' => md5('app_id100order_idA0001miai_key')], $sent['payload']);

        // 报错、订单号对不上、没有 status：只记录
        foreach ([['code' => 0, 'msg' => '订单不存在', 'data' => ''], $this->orderReply('OTHER', 1), ['code' => 1, 'data' => ['order_id' => 'A0001']], ['code' => 1, 'data' => '']] as $body) {
            $result = $this->queryWith($body);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound], (string) json_encode($body));
            $this->assertNotNull($result->message);
        }
    }

    public function testBalance()
    {
        // 文档的返回示例原文；这个接口只传 app_id，不签名
        $this->http->responses = [['status' => 200, 'body' => '{ "code": 1, "msg": "获取成功", "data": { "money": 80.00, "credit": 20.00 } }']];
        $this->assertSame('80.00', $this->driver()->balance(self::CONFIG));
        $this->assertSame(['https://miai.test/api/index/quey_balance', ['app_id' => '100']], [$this->http->requests[0]['url'], $this->http->requests[0]['payload']]);

        $this->respond(['code' => 0, 'msg' => '权限不足', 'data' => '']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('权限不足');
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsConfirmedByQuery()
    {
        [$order, $attempt, $supplier] = $this->submittedOrder();
        $this->assertSame([Order::STATUS_PROCESSING, 'API1'], [$order->status, $attempt->supplier_order_no]);

        // 没有订单号：拒绝，不查单
        $this->http->requests = [];
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['code' => 1, 'data' => ['status' => 1]]));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['code' => 1, 'data' => '']));
        $this->assertSame([], $this->http->requests);

        // 伪造的成功回调：查单没查到、对不上、出错都不采用
        $success = $this->notice($attempt->attempt_no, 1);
        foreach ([['code' => 0, 'msg' => '订单不存在', 'data' => ''], $this->orderReply('OTHER', 1)] as $body) {
            $this->respond($body);
            $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $success));
        }
        $this->http->responses = [['status' => 502, 'body' => '<html></html>']];
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $success));
        // 回调说成功、查单还没有终态：先不认，稍后重新确认
        $this->respond($this->orderReply($attempt->attempt_no, 4));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $success));
        $this->assertSame('回调后确认查单：收到回调，但查单还没有终态', OrderAttempt::find($attempt->id)->query_message);
        $this->assertSame([Order::STATUS_PROCESSING, OrderAttempt::STATUS_PROCESSING], [Order::find($order->id)->status, OrderAttempt::find($attempt->id)->status]);
        $this->assertCount(4, $this->dispatcher->callbackConfirms);

        // 查单成功：订单成功，上游订单号不被我们的提交单号盖掉
        $this->http->requests = [];
        $this->respond($this->orderReply($attempt->attempt_no, 1));
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $success));
        $this->assertSame('https://miai.test/api/index/order_query', $this->http->requests[0]['url']);
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame('API1', OrderAttempt::find($attempt->id)->supplier_order_no);
    }

    public function testManualOrderIsReleasedWhenCallbackIsConfirmedLater()
    {
        // 下单没拿到返回：转人工处理单
        [$order, $attempt, $supplier] = $this->submittedOrder(['exception' => 'cURL error 28: timed out']);
        $this->assertSame([Order::STATUS_ABNORMAL, true], [$order->status, $order->manual_only]);

        // 回调来了、查单还没有终态：记录，30 秒后重新确认
        $this->respond($this->orderReply($attempt->attempt_no, 2));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->notice($attempt->attempt_no, 1)));
        $confirm = $this->dispatcher->callbackConfirms[0];
        $this->assertSame([$supplier->code, 1, 30], [$confirm['supplier'], $confirm['retry'], $confirm['delay']]);
        $this->assertSame(Order::STATUS_ABNORMAL, Order::find($order->id)->status);

        // 重新确认查到成功：人工处理单交回正常流程，改成功
        $this->respond($this->orderReply($attempt->attempt_no, 1));
        make(SupplierCallbackService::class)->replay($confirm['supplier'], $confirm['body'], $confirm['content_type'], $confirm['query'], $confirm['retry']);
        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_SUCCESS, false], [$order->status, $order->manual_only]);
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$order, $attempt, $supplier] = $this->submittedOrder();

        $this->respond($this->orderReply($attempt->attempt_no, -1));
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->notice($attempt->attempt_no, -1)));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
        $this->assertSame('200.00', Merchant::find($order->merchant_id)->balance);
    }

    public function testForgedFailedCallbackFollowsQuery()
    {
        [$order, $attempt, $supplier] = $this->submittedOrder();

        $this->respond($this->orderReply($attempt->attempt_no, 1));
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->notice($attempt->attempt_no, -1)));
        $this->assertSame([Order::STATUS_SUCCESS, OrderAttempt::STATUS_SUCCESS], [Order::find($order->id)->status, OrderAttempt::find($attempt->id)->status], '回调说失败、查单是成功，以查单为准');
    }

    /**
     * 下一单并提交给米爱。
     *
     * @param null|array<string, mixed> $response 下单的返回，不传是受理
     * @return array{0: Order, 1: OrderAttempt, 2: Supplier}
     */
    private function submittedOrder(?array $response = null): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'miai', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $supplierProduct->update(['external_code' => '5']);
        $product = $this->createProduct([$supplierProduct->id => 1]);
        $merchant = $this->createMerchant('200.00');
        $this->openProduct($merchant, $product, ['cmcc' => '99.50']);
        $order = $this->placeOrder($merchant, $product, $this->createSegment('cmcc', '广东'));

        $this->http->responses = [$response ?? ['status' => 200, 'body' => '{"code":1,"msg":"ok","data":{"order_id":"API1"}}']];
        $this->process()->submit($order->id);

        return [Order::find($order->id), OrderAttempt::where('order_id', $order->id)->first(), $supplier];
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
     * 照文档「回调通知」的成功 / 失败报文造一份回调。
     *
     * @return array<string, mixed>
     */
    private function notice(string $attemptNo, int $status): array
    {
        return $status === 1
            ? ['code' => 1, 'msg' => '充值成功', 'data' => ['user_id' => 100, 'order_id' => $attemptNo, 'mobile' => '13800138000', 'deduct_money' => '98.80', 'status' => 1, 'finish_time' => '2026-12-03 13:00:00']]
            : ['code' => 0, 'msg' => '处理失败', 'data' => ['order_id' => $attemptNo, 'status' => $status, 'finish_time' => '2026-12-03 13:00:00']];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderReply(string $orderId, int $status): array
    {
        return ['code' => 1, 'msg' => '查询成功', 'data' => ['user_id' => 100, 'order_id' => $orderId, 'mobile' => '13800138000', 'deduct_money' => '98.80', 'status' => $status, 'createtime' => 1754770000, 'updatetime' => 1754770100]];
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
        $this->respond($body);

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '5', self::CONFIG, 'API1'));
    }

    /**
     * @param array<string, string> $config
     */
    private function request(array $config = self::CONFIG): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '5', $config);
    }

    private function driver(): MiaiDriver
    {
        return ApplicationContext::getContainer()->get(MiaiDriver::class);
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
