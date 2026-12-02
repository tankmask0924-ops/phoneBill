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
use App\Supplier\Driver\JiedianDriver;
use App\Supplier\Driver\KasushouDriver;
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
 * 卡速售 2.0 驱动：sha1(时间戳 + JSON + apikey) 签名、下单、查单、余额、商品列表、回调验签（docs/卡速售2.0API接口文档.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class KasushouDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'https://kss.test/',
        'user_id' => '10086',
        'api_key' => 'kss_apikey',
        'safe_price' => '0',
        'notify_url' => 'https://pb.test/notify/supplier/kss',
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
        $registry = make(SupplierDriverRegistry::class);
        $this->assertInstanceOf(KasushouDriver::class, $registry->find('kasushou2'));
        // 以前误叫卡速售的是节点，旧编码不再对应任何驱动
        $this->assertInstanceOf(JiedianDriver::class, $registry->find('jiedian'));
        $this->assertNull($registry->find('kasushou'));
    }

    public function testBodyAndSignFollowDocument()
    {
        // 文档「签名规范」示例：按名升序的 JSON，空串也参与
        $body = KasushouDriver::encodeBody(['ordersn' => 'D100759082558859640832', 'external_orderno' => '', 'day' => 10]);
        $this->assertSame('{"day":10,"external_orderno":"","ordersn":"D100759082558859640832"}', $body);
        $this->assertSame(sha1('1696645385740' . $body . 'secret'), KasushouDriver::sign('1696645385740', $body, 'secret'));
        // 空参数传 {}；斜杠和中文不转义；只排第一层
        $this->assertSame('{}', KasushouDriver::encodeBody([]));
        $this->assertSame(
            '{"attach":{"recharge_account":"111111","lblName1":"222222"},"external_orderno":"D1","id":1,"quantity":1,"url":"http://demo.kasushou.com/notify"}',
            KasushouDriver::encodeBody(['url' => 'http://demo.kasushou.com/notify', 'quantity' => 1, 'id' => 1, 'external_orderno' => 'D1', 'attach' => ['recharge_account' => '111111', 'lblName1' => '222222']]),
        );
        // 回调：去掉 sign / card_list / express_list，json_encode($post, 256)
        $params = ['time' => '1695072521534', 'status' => '3', 'recharge_hints' => '充值成功/到账', 'ordersn' => 'API1', 'sign' => 'x', 'card_list' => '[]'];
        $this->assertSame(
            sha1('1695072521534{"ordersn":"API1","recharge_hints":"充值成功\/到账","status":"3","time":"1695072521534"}secret'),
            KasushouDriver::callbackSign($params, 'secret'),
        );
    }

    public function testRechargeSendsSignedJsonAndMapsReplies()
    {
        $this->respond($this->reply(200, ['ordersn' => 'API0919', 'external_orderno' => 'A0001', 'total_price' => 98.5, 'status' => 1]));
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false, 'API0919'], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_RAW', 'https://kss.test/api/v1/order/buy'], [$sent['method'], $sent['url']]);
        $body = $sent['payload']['body'];
        $this->assertSame('{"attach":{"recharge_account":"13800138000"},"external_orderno":"A0001","id":2909,"quantity":1,"url":"https://pb.test/notify/supplier/kss"}', $body);
        $headers = $sent['payload']['headers'];
        $this->assertSame(['10086', 13], [$headers['UserId'], strlen($headers['Timestamp'])]);
        $this->assertSame(KasushouDriver::sign($headers['Timestamp'], $body, 'kss_apikey'), $headers['Sign'], '签的就是发出去的请求体');
        $this->assertSame($body, $result->request, '原始报文记请求体');

        // 选了校验进价：safe_price 传成本价
        $this->http->requests = [];
        $this->respond($this->reply(200, ['ordersn' => 'API0920', 'status' => 2]));
        $this->driver()->recharge($this->request(['safe_price' => '1'] + self::CONFIG));
        $this->assertSame('98.80', json_decode($this->http->requests[0]['payload']['body'], true)['safe_price']);

        // 下单就出了结果
        $this->respond($this->reply(200, ['ordersn' => 'API0921', 'status' => 3]));
        $this->assertSame(RechargeStatus::Success, $this->driver()->recharge($this->request())->status);
        $this->respond($this->reply(200, ['ordersn' => 'API0922', 'status' => 4, 'recharge_hints' => '库存不足']));
        $this->assertSame([RechargeStatus::Failed, '上游取消交易：库存不足'], [($r = $this->driver()->recharge($this->request()))->status, $r->message]);

        // 400：失败换下一家
        $this->respond($this->reply(400, null, '余额不足'));
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Failed, '上游拒单：[400] 余额不足'], [$result->status, $result->message]);
        // 500 未知错误、没拿到返回值：不知道建没建单，转人工
        foreach ([[200, (string) json_encode($this->reply(500, null, '未知错误'))], [502, '<html>Bad Gateway</html>'], [200, '{"msg":"x"}']] as [$status, $raw]) {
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
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['external_orderno']);
        }
    }

    public function testQueryMapsStatuses()
    {
        $cases = ['3' => RechargeStatus::Success, '4' => RechargeStatus::Failed, '5' => RechargeStatus::Failed, '1' => RechargeStatus::Processing, '2' => RechargeStatus::Processing, '-1' => RechargeStatus::Processing];
        foreach ($cases as $status => $expected) {
            $result = $this->queryWith($this->reply(200, [$this->order((int) $status, 'A0001')]));
            $this->assertSame([$expected, 'D1007', false], [$result->status, $result->supplierOrderNo, $result->notFound], (string) $status);
            $this->assertSame($expected === RechargeStatus::Failed, $result->abnormalIfSucceeded, '取消 / 退款在已成功时转人工');
        }
        $this->assertSame('上游已退款：订单已取消，资金已退回商城余额！', $this->queryWith($this->reply(200, [$this->order(5, 'A0001')]))->message);
        $this->assertSame('https://kss.test/api/v1/order/info', $this->http->requests[0]['url']);
        $this->assertSame('{"external_orderno":"A0001"}', $this->http->requests[0]['payload']['body']);

        // 列表里没有这笔：只记录，标记查无此单
        foreach ([$this->reply(200, []), $this->reply(200, [$this->order(3, 'OTHER')])] as $body) {
            $result = $this->queryWith($body);
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->notFound]);
        }
        // 报错、无法解析：处理中
        foreach ([$this->reply(400, null, '签名错误'), $this->reply(500, null, '未知错误')] as $body) {
            $result = $this->queryWith($body);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound]);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testBalanceAndProducts()
    {
        $this->respond($this->reply(200, ['balance' => '8888.88']));
        $this->assertSame('8888.88', $this->driver()->balance(self::CONFIG));
        $this->assertSame(['https://kss.test/api/v1/user/info', '{}'], [$this->http->requests[0]['url'], $this->http->requests[0]['payload']['body']]);

        $this->http->requests = [];
        $rows = array_map(fn (int $i) => $this->goods($i, "移动话费{$i}元"), range(1, 100));
        $this->http->responses = [
            ['status' => 200, 'body' => (string) json_encode($this->reply(200, ['list' => $rows, 'total' => 102]), JSON_UNESCAPED_UNICODE)],
            ['status' => 200, 'body' => (string) json_encode($this->reply(200, ['list' => [
                $this->goods(101, '联通话费100元', ['face_value' => '100.00', 'goods_price' => '96.50']),
                $this->goods(102, '电信话费50元', ['status' => 2]),
            ], 'total' => 102]), JSON_UNESCAPED_UNICODE)],
        ];
        $products = array_map(static fn ($p) => $p->toArray(), $this->driver()->upstreamProducts(self::CONFIG));
        $this->assertCount(102, $products);
        $this->assertSame(['code' => '1', 'name' => '移动话费1元', 'price' => '49.50', 'face_value' => 50, 'operators' => ['cmcc'], 'on_sale' => true, 'note' => '虚拟商品'], $products[0]);
        $this->assertSame(['code' => '101', 'name' => '联通话费100元', 'price' => '96.50', 'face_value' => 100, 'operators' => ['cucc'], 'on_sale' => true, 'note' => '虚拟商品'], $products[100]);
        $this->assertSame([['ctcc'], false], [$products[101]['operators'], $products[101]['on_sale']], '暂停销售');
        $this->assertSame(['{"limit":100,"page":1}', '{"limit":100,"page":2}'], array_map(static fn ($r) => $r['payload']['body'], $this->http->requests));

        $this->respond($this->reply(400, null, '签名错误'));
        $this->expectException(RuntimeException::class);
        $this->driver()->upstreamProducts(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond($this->reply(200, ['ordersn' => 'API0919', 'status' => 1]));
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame([Order::STATUS_PROCESSING, 'API0919'], [Order::find($order->id)->status, $attempt->supplier_order_no]);

        // 签名不对、没签名：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, '3');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 正在处理：照常应答，订单不变；不转义斜杠的签名也认
        $processing = $this->callbackParams($attempt->attempt_no, '2');
        $processing['sign'] = KasushouDriver::callbackSign($processing, 'kss_apikey', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $processing));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 已完成：订单成功，不用再查单
        $this->http->requests = [];
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($params)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame([], $this->http->requests);

        // 成功后又回调已退款：不退款，订单转异常人工处理
        $balance = (string) Merchant::find($merchant->id)->balance;
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, '5'))));
        $after = Order::find($order->id);
        $this->assertSame([Order::STATUS_ABNORMAL, true], [$after->status, $after->manual_only]);
        $this->assertSame($balance, (string) Merchant::find($merchant->id)->balance, '不退款');
    }

    public function testCancelledCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond($this->reply(200, ['ordersn' => 'API0919', 'status' => 1]));
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, '4'))));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
    }

    public function testCancelClosesByUpstreamOrderNo()
    {
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($this->request())->status, '没有上游订单号不能撤');
        $this->assertSame([], $this->http->requests);

        $request = new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '2909', self::CONFIG, 'D100759274105949519872');
        $this->respond(['code' => 200, 'msg' => '撤单成功']);
        $this->assertSame(CancelStatus::Accepted, $this->driver()->cancel($request)->status);
        $sent = $this->http->requests[0];
        $this->assertSame('https://kss.test/api/v1/order/close', $sent['url']);
        $this->assertSame(['ordersn' => 'D100759274105949519872'], json_decode($sent['payload']['body'], true));
        $this->assertSame(KasushouDriver::sign($sent['payload']['headers']['Timestamp'], $sent['payload']['body'], 'kss_apikey'), $sent['payload']['headers']['Sign']);

        $this->respond(['code' => 400, 'msg' => '订单不可撤']);
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($request)->status);
        $this->respond(['code' => 500, 'msg' => '未知']);
        $this->assertSame(CancelStatus::Unclear, $this->driver()->cancel($request)->status);
    }

    /**
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function scenario(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'kasushou2', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $supplierProduct->update(['external_code' => '2909']);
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
     * 照文档「订单异步回调」的字段造一份回调（表单，值都是字符串）。
     *
     * @return array<string, string>
     */
    private function callbackParams(string $attemptNo, string $status): array
    {
        return [
            'external_orderno' => $attemptNo,
            'ordersn' => 'API0919',
            'status' => $status,
            'has_back_money' => '0.00',
            'total_price' => '98.80',
            'recharge_hints' => '订单处理完成，期待您的下次光临 https://kasushou.com/',
            'time' => '1695072521534',
            'card_list' => '[]',
        ];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['sign' => KasushouDriver::callbackSign($params, 'kss_apikey')];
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
    private function order(int $status, string $externalOrderNo): array
    {
        return [
            'ordersn' => 'D1007', 'external_orderno' => $externalOrderNo, 'recharge_info' => [['n' => '充值账号', 'v' => '13800138000', 'k' => 'recharge_account']],
            'recharge_hints' => '订单已取消，资金已退回商城余额！', 'status' => $status, 'total_price' => 98.8, 'has_back_money' => 0, 'card_list' => [],
        ];
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function goods(int $id, string $name, array $override = []): array
    {
        return $override + [
            'id' => $id, 'goods_name' => $name, 'goods_img' => '', 'goods_type' => 2, 'face_value' => '50.00', 'goods_price' => '49.50',
            'status' => 1, 'stock_num' => 9999, 'can_buy' => '', 'can_no_buy' => '', 'can_price' => '0.00', 'need_balance' => '0',
        ];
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
    private function queryWith(array $body): RechargeResult
    {
        $this->http->requests = [];
        $this->respond($body);

        return $this->driver()->query($this->request());
    }

    /**
     * @param array<string, string> $config
     */
    private function request(array $config = self::CONFIG): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '2909', $config, null, '98.80');
    }

    private function driver(): KasushouDriver
    {
        return ApplicationContext::getContainer()->get(KasushouDriver::class);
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
