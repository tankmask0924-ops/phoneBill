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
use App\Supplier\Driver\ZengzhiDriver;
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
 * 增值业务 V2.3 驱动：按固定顺序拼接的小写 md5 签名、表单下单 / 查单 / 余额、回调验签（docs/增值业务接入指引文档V2.3.md 最后一节）。
 *
 * @internal
 * @coversNothing
 */
class ZengzhiDriverTest extends HttpTestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'api_url' => 'http://zz.test:10186/',
        'agent_id' => '200000',
        'key' => 'zz_key',
        'notify_url' => 'https://pb.test/notify/supplier/zz',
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
        $this->assertInstanceOf(ZengzhiDriver::class, make(SupplierDriverRegistry::class)->find('zengzhi'));
    }

    public function testSignFollowsFixedOrder()
    {
        // 文档「加密参数（固定）」：按给定顺序，不是按名排序；末尾 &szKey=
        $this->assertSame(
            md5('szAgentId=200000&szOrderId=A0001&szPhoneNum=13800138000&nMoney=100&nSortType=1&nProductClass=1&nProductType=1&szTimeStamp=2020-01-01 07:00:00&szKey=k'),
            ZengzhiDriver::sign(['szTimeStamp' => '2020-01-01 07:00:00', 'nProductType' => '1', 'nProductClass' => '1', 'nSortType' => '1', 'nMoney' => '100', 'szPhoneNum' => '13800138000', 'szOrderId' => 'A0001', 'szAgentId' => '200000', 'szNotifyUrl' => 'x'], ['szAgentId', 'szOrderId', 'szPhoneNum', 'nMoney', 'nSortType', 'nProductClass', 'nProductType', 'szTimeStamp'], 'k'),
        );
        $this->assertSame(md5('szAgentId=200000&szKey=k'), ZengzhiDriver::sign(['szAgentId' => '200000'], ['szAgentId'], 'k'));
        $this->assertSame('1970-01-01 08:00:00', ZengzhiDriver::beijingTime(0), '北京时间');
    }

    public function testRechargeSendsSignedFormAndMapsReplies()
    {
        $this->respond(['nRtn' => 0, 'szOrderId' => 'A0001', 'fNBalance' => 10.88, 'fSalePrice' => 98.5, 'szRtnCode' => '下单成功']);
        $result = $this->driver()->recharge($this->request('0'));
        $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->callFailed]);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_FORM', 'http://zz.test:10186/plat/api/hf/submitorder'], [$sent['method'], $sent['url']]);
        $form = $sent['payload'];
        $this->assertSame(
            ['szAgentId' => '200000', 'szOrderId' => 'A0001', 'szPhoneNum' => '13800138000', 'nMoney' => '100', 'nSortType' => '1', 'nProductClass' => '1', 'nProductType' => '1', 'szNotifyUrl' => self::CONFIG['notify_url'], 'szFormat' => 'json'],
            array_diff_key($form, ['szTimeStamp' => 1, 'szVerifyString' => 1]),
            '常规话费（商品编码 0）不传 szProductId',
        );
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $form['szTimeStamp']);
        $this->assertSame(ZengzhiDriver::sign($form, ['szAgentId', 'szOrderId', 'szPhoneNum', 'nMoney', 'nSortType', 'nProductClass', 'nProductType', 'szTimeStamp'], 'zz_key'), $form['szVerifyString']);
        $this->assertArrayNotHasKey('szVerifyString', json_decode((string) $result->request, true));

        // 商品编码是产品编码：传 szProductId（不参与签名）；电信 nSortType=3
        $this->http->requests = [];
        $this->driver()->recharge(new RechargeRequest('A0001', '13300000000', 50, 'ctcc', '广东', 'HF50', self::CONFIG));
        $this->assertSame(['HF50', '3', '50'], [$this->http->requests[0]['payload']['szProductId'], $this->http->requests[0]['payload']['nSortType'], $this->http->requests[0]['payload']['nMoney']]);

        // 3003 订单号重复：处理中，不判失败、不转人工
        $this->respond(['nRtn' => 3003, 'szRtnCode' => '订单号重复']);
        $this->assertSame([RechargeStatus::Processing, false], [($r = $this->driver()->recharge($this->request('0')))->status, $r->callFailed]);
        // 明确失败：判失败换下一家
        foreach ([1006 => '余额不足', 2030 => '产品没有配置或关闭', 1003 => '时间戳过期', 1000 => '系统接口维护'] as $code => $msg) {
            $this->respond(['nRtn' => $code, 'szRtnCode' => $msg]);
            $result = $this->driver()->recharge($this->request('0'));
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$msg}"], [$result->status, $result->message]);
        }
        // 其他 nRtn、没拿到返回：未确认，转人工
        foreach ([[200, '{"nRtn":999,"szRtnCode":"系统异常"}'], [502, '<html></html>'], [200, '{"szRtnCode":"x"}']] as [$status, $raw]) {
            $this->http->responses = [['status' => $status, 'body' => $raw]];
            $result = $this->driver()->recharge($this->request('0'));
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->callFailed], $raw);
        }
        // 广电：不发请求，判失败
        $this->http->requests = [];
        $this->assertSame(RechargeStatus::Failed, $this->driver()->recharge(new RechargeRequest('A0001', '19200000000', 100, 'cbn', '广东', '0', self::CONFIG))->status);
        $this->assertSame([], $this->http->requests);
        // 连不上
        $this->http->responses = [['exception' => 'cURL error 28: timed out']];
        try {
            $this->driver()->recharge($this->request('0'));
            $this->fail('应该抛异常');
        } catch (UnclearResultException $e) {
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['szOrderId']);
        }
    }

    public function testQueryMapsStatuses()
    {
        $submittedAt = time() - 60;
        foreach ([5012 => RechargeStatus::Success, 5013 => RechargeStatus::Failed, 5011 => RechargeStatus::Processing] as $code => $expected) {
            $result = $this->queryWith(['nRtn' => $code, 'szOrderId' => 'A0001', 'fSalePrice' => 10, 'szRtnCode' => '查询成功', 'szRtnMsg' => $code === 5012 ? 'PZ123' : ''], $submittedAt);
            $this->assertSame([$expected, false], [$result->status, $result->notFound], (string) $code);
        }
        $this->assertSame('充值凭证：PZ123', $this->queryWith(['nRtn' => 5012, 'szOrderId' => 'a0001', 'szRtnMsg' => 'PZ123'], $submittedAt)->message, '订单号大小写不敏感');
        $sent = $this->http->requests[0];
        $this->assertSame('http://zz.test:10186/plat/api/queryorder', $sent['url']);
        $this->assertSame(['szAgentId' => '200000', 'szOrderId' => 'A0001', 'szVerifyString' => md5('szAgentId=200000&szOrderId=A0001&szKey=zz_key'), 'szFormat' => 'json'], $sent['payload']);

        // 订单不存在：不满 10 分钟只记录，满了判失败
        $this->assertSame([RechargeStatus::Processing, true], [($r = $this->queryWith(['nRtn' => 5005, 'szRtnCode' => '订单不存在'], time() - 300))->status, $r->notFound]);
        $this->assertSame([RechargeStatus::Failed, true], [($r = $this->queryWith(['nRtn' => 5005, 'szRtnCode' => '订单不存在'], time() - 601))->status, $r->notFound]);
        // 查询频繁、签名错误、订单号对不上、无法解析：只记录
        foreach ([['nRtn' => 5002, 'szRtnCode' => '查询频繁'], ['nRtn' => 5004, 'szRtnCode' => '签名错误'], ['nRtn' => 5012, 'szOrderId' => 'OTHER']] as $body) {
            $result = $this->queryWith($body, $submittedAt);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound], (string) json_encode($body));
            $this->assertStringStartsWith('查单未拿到明确结果', (string) $result->message);
        }
    }

    public function testBalance()
    {
        $this->http->responses = [['status' => 200, 'body' => '{"nRtn":0,"szAgentId":"200000","fBalance":1234.5,"fCredit":0.0,"szRtnCode":"查询成功"}']];
        $this->assertSame('1234.50', $this->driver()->balance(self::CONFIG));
        $this->assertSame(['szAgentId' => '200000', 'szVerifyString' => md5('szAgentId=200000&szKey=zz_key'), 'szFormat' => 'json'], $this->http->requests[0]['payload']);
        $this->assertSame('http://zz.test:10186/plat/api/querybalance', $this->http->requests[0]['url']);

        $this->respond(['nRtn' => 5002, 'szRtnCode' => '查询频繁']);
        $this->expectException(RuntimeException::class);
        $this->driver()->balance(self::CONFIG);
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['nRtn' => 0, 'szRtnCode' => '下单成功']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 签名不对、没签名、客户 ID 不对：拒绝，订单不变
        $params = $this->callbackParams($attempt->attempt_no, $mobile, '2');
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['szVerifyString' => 'bad'] + $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $params));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['szAgentId' => '999'] + $params)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 其他 nFlag：照常应答，订单不变
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, $mobile, '1'))));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功：订单成功，凭证记到提交上（szRtnMsg 不参与签名）
        $this->http->requests = [];
        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($params) + ['szRtnMsg' => 'PZ20261201']));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame([], $this->http->requests);
        $this->assertStringContainsString('PZ20261201', (string) OrderAttempt::find($attempt->id)->message);
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->scenario();
        $this->respond(['nRtn' => 0, 'szRtnCode' => '下单成功']);
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $this->assertSame([200, 'ok'], $this->supplierCallback($supplier, $this->signed($this->callbackParams($attempt->attempt_no, $mobile, '3'))));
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
        $supplier->update(['driver' => 'zengzhi', 'config' => make(Encrypter::class)->encrypt(json_encode(self::CONFIG))]);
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
     * 照文档「订单状态推送」的字段造一份回调（表单）。
     *
     * @return array<string, string>
     */
    private function callbackParams(string $attemptNo, string $mobile, string $flag): array
    {
        return ['szAgentId' => '200000', 'szOrderId' => $attemptNo, 'szPhoneNum' => $mobile, 'nDemo' => '100', 'fSalePrice' => '98.50', 'nFlag' => $flag];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function signed(array $params): array
    {
        return $params + ['szVerifyString' => ZengzhiDriver::sign($params, ['szAgentId', 'szOrderId', 'szPhoneNum', 'nDemo', 'fSalePrice', 'nFlag'], 'zz_key')];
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

        return $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', '0', self::CONFIG, null, null, $submittedAt));
    }

    private function request(string $externalCode): RechargeRequest
    {
        return new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', $externalCode, self::CONFIG);
    }

    private function driver(): ZengzhiDriver
    {
        return ApplicationContext::getContainer()->get(ZengzhiDriver::class);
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
