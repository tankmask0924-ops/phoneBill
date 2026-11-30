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
use App\Supplier\Driver\YixinyouDriver;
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
 * 易信友驱动：按字段顺序拼接的大写 MD5 签名、GET 下单 / 查单 / 余额、JSON 和竖线两种返回、GET 回调验签（docs/易信友.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class YixinyouDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'http://yxy.test/',
        'usr' => '001',
        'key' => 'yxy_key',
        'notify_url' => 'https://pb.test/notify/supplier/yxy',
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
        $this->assertInstanceOf(YixinyouDriver::class, make(SupplierDriverRegistry::class)->find('yixinyou'));
    }

    public function testSignMatchesDocument()
    {
        // 文档「提交充值号码充值」的示例
        $this->assertSame('1891957542D35801B20F490412B9D9AA', YixinyouDriver::sign(['001', 'ets123', '13288888888', '20', '20160706120000'], '1993754181DDA6E8A1878EF3AAA97BC6'));
        $this->assertSame(strtoupper(md5('001A0001k')), YixinyouDriver::sign(['001', 'A0001'], 'k'));
        $this->assertSame('19700101080000', YixinyouDriver::beijingTime(0), '北京时间');
    }

    public function testRechargeSendsSignedQueryAndMapsReplies()
    {
        $this->respondJson(['code' => 0, 'msg' => '提交成功', 'blance' => 70.00]);
        $result = $this->driver()->recharge($this->request());
        $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed]);
        $sent = $this->http->requests[0];
        $this->assertSame(['GET', 'http://yxy.test/webInface/PayPhone.ashx'], [$sent['method'], $sent['url']]);
        $query = $sent['payload'];
        $this->assertSame(['usr', 'ord', 'mob', 'amt', 'tim', 'yysid', 'sgn', 'hmlx', 'ref'], array_keys($query));
        $this->assertSame(['001', 'A0001', '13800138000', '100', '0', '0', '1'], [$query['usr'], $query['ord'], $query['mob'], $query['amt'], $query['yysid'], $query['hmlx'], $query['ref']]);
        $this->assertMatchesRegularExpression('/^\d{14}$/', $query['tim']);
        $this->assertSame(YixinyouDriver::sign(['001', 'A0001', '13800138000', '100', $query['tim']], 'yxy_key'), $query['sgn']);
        $this->assertArrayNotHasKey('sgn', json_decode((string) $result->request, true), '原始报文不记签名');

        // 供应商商品编码当运营商编号 yysid
        $this->http->requests = [];
        $this->driver()->recharge(new RechargeRequest('A0001', '13800138000', 50, 'cmcc', '广东', '3', self::CONFIG));
        $this->assertSame(['3', '50'], [$this->http->requests[0]['payload']['yysid'], $this->http->requests[0]['payload']['amt']]);

        // 竖线格式也认
        $this->respondText('0|提交成功|70.00');
        $this->assertSame([RechargeStatus::Processing, false], [($r = $this->driver()->recharge($this->request()))->status, $r->callFailed]);

        // -2 命令已发送、11 流水号重复：处理中等查单，不判失败、不转人工
        foreach ([-2 => '命令已发送', 11 => '流水号重复'] as $code => $message) {
            $this->respondJson(['code' => $code, 'msg' => $message]);
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed], (string) $code);
        }
        // 其他 code：判失败换下一家
        foreach ([4 => '账户余额不足', 8 => '在规定时间内不得重复提交同一号码', -4 => '签名错误', -12 => '绑定IP不符'] as $code => $message) {
            $this->respondJson(['code' => $code, 'msg' => $message]);
            $result = $this->driver()->recharge($this->request());
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$message}"], [$result->status, $result->message]);
        }
        $this->respondText('-6|提交失败|70.00');
        $this->assertSame(RechargeStatus::Failed, $this->driver()->recharge($this->request())->status);
        // 没拿到返回值：转人工
        foreach ([[502, '<html>Bad Gateway</html>'], [200, ''], [200, '{"msg":"x"}']] as [$status, $raw]) {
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
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['ord']);
        }
    }

    public function testQueryMapsStatuses()
    {
        foreach ([1 => RechargeStatus::Success, 2 => RechargeStatus::Failed, 0 => RechargeStatus::Processing] as $code => $expected) {
            $result = $this->queryWith((string) json_encode(['code' => $code, 'msg' => 'A0001-状态', 'yystrjn' => '流水号:1234567890'], JSON_UNESCAPED_UNICODE));
            $this->assertSame([$expected, false], [$result->status, $result->notFound], (string) $code);
        }
        $sent = $this->http->requests[0];
        $this->assertSame('http://yxy.test/webInface/GetOrderState.ashx', $sent['url']);
        $this->assertSame(['usr' => '001', 'ord' => 'A0001', 'sgn' => YixinyouDriver::sign(['001', 'A0001'], 'yxy_key'), 'ref' => '1'], $sent['payload']);
        $this->assertStringContainsString('流水号:1234567890', (string) $this->queryWith('{"code":2,"msg":"A0001-充值失败","yystrjn":"流水号:1234567890"}')->message);
        // 竖线格式（前面多一个 |）
        $this->assertSame(RechargeStatus::Success, $this->queryWith('|1|A0001-充值成功|流水号:1234567890')->status);

        // 3 无此订单：只记录，标记查无此单
        $result = $this->queryWith('{"code":3,"msg":"A0001-无此订单"}');
        $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->notFound]);

        // 其他 code、无法解析：处理中
        foreach (['{"code":-4,"msg":"签名错误"}', '<html>error</html>'] as $raw) {
            $result = $this->queryWith($raw);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound], $raw);
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testBalance()
    {
        // 文档的 JSON 返回示例原文（数字带两位小数）
        $this->respondText('{"code":0,"blance":70.00,"bonus":0.00}');
        $this->assertSame('70.00', $this->driver()->balance(self::CONFIG));
        $sent = $this->http->requests[0];
        $this->assertSame(['http://yxy.test/webInface/GetBalance.ashx', ['usr' => '001', 'sgn' => YixinyouDriver::sign(['001'], 'yxy_key'), 'ref' => '1']], [$sent['url'], $sent['payload']]);

        $this->respondText('0|123.45|0.00');
        $this->assertSame('123.45', $this->driver()->balance(self::CONFIG));

        $this->respondJson(['code' => -5, 'msg' => '没有此代理商']);
        $this->expectException(RuntimeException::class);
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respondJson(['code' => 0, 'msg' => '提交成功', 'blance' => 70.00]);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 签名不对、没签名、用户名不对：拒绝，订单不变
        $params = ['usr' => '001', 'ord' => $attempt->attempt_no, 'state' => '1', 'bz' => '运营商流水123'];
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sgn' => 'BAD'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['usr' => '002'] + $params)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 缴费成功：订单成功，不用再查单；签名小写也认
        $this->http->requests = [];
        $signed = $this->signed($params);
        $signed['sgn'] = strtolower($signed['sgn']);
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $signed));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame([], $this->http->requests);
        $this->assertStringContainsString('运营商流水123', (string) OrderAttempt::find($attempt->id)->message);
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respondJson(['code' => 0, 'msg' => '提交成功']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed(['usr' => '001', 'ord' => $attempt->attempt_no, 'state' => '2', 'bz' => ''])));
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
        $supplier->update(['driver' => 'yixinyou', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $supplierProduct->update(['external_code' => '0']);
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
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['sgn' => YixinyouDriver::sign([$params['ord'], $params['state']], 'yxy_key')];
    }

    /**
     * 回调是 GET，参数在查询字符串里。
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: string}
     */
    private function supplierCallback(Supplier $supplier, array $params): array
    {
        $response = $this->client->request('GET', "/notify/supplier/{$supplier->code}", ['query' => $params]);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    private function queryWith(string $raw): RechargeResult
    {
        $this->http->requests = [];
        $this->respondText($raw);

        return $this->driver()->query($this->request());
    }

    private function request(): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '0', self::CONFIG);
    }

    private function driver(): YixinyouDriver
    {
        return ApplicationContext::getContainer()->get(YixinyouDriver::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respondJson(array $body): void
    {
        $this->respondText((string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    private function respondText(string $raw): void
    {
        $this->http->responses = [['status' => 200, 'body' => $raw]];
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
