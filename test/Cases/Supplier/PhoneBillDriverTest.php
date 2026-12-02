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
use App\Service\Order\MerchantNotifyService;
use App\Service\Order\OrderDispatcher;
use App\Service\Order\OrderProcessService;
use App\Supplier\CancelStatus;
use App\Supplier\Driver\PhoneBillDriver;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeStatus;
use App\Supplier\SupplierDriverRegistry;
use App\Supplier\UnclearResultException;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ApplicationInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSourceFactory;
use Hyperf\HttpMessage\Server\Request;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\HttpTestCase;
use HyperfTest\Support\FakeHttpClient;
use HyperfTest\Support\FakeOrderDispatcher;
use RuntimeException;

use function Hyperf\Support\make;

/**
 * 本系统驱动：上游就是本系统的商户开放接口（docs/api.md）。驱动发出的请求直接交给本项目真实的 /open/v1 接口处理，
 * 再把真实的返回交回驱动；结果通知用真实的 MerchantNotifyService 生成，确认两边互相认得。
 *
 * @internal
 * @coversNothing
 */
class PhoneBillDriverTest extends HttpTestCase
{
    use CreatesCatalog;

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
        $this->assertInstanceOf(PhoneBillDriver::class, make(SupplierDriverRegistry::class)->find('phonebill'));
    }

    public function testRequestsAreAcceptedByTheRealOpenApi()
    {
        [$upstream, $product, $mobile] = $this->upstream('300.00');
        $config = $this->config($upstream);
        $request = new RechargeRequest('A' . bin2hex(random_bytes(8)), $mobile, 100, 'cmcc', '广东', $product->code, $config);

        // 下单：驱动发的请求交给真实的开放接口，真实的返回再交给驱动
        $this->stub('{}');
        $this->driver()->recharge($request);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_JSON', 'https://pb-up.test/open/v1/recharge'], [$sent['method'], $sent['url']]);
        $this->assertSame(['product_code' => $product->code, 'mobile' => $mobile, 'merchant_order_no' => $request->attemptNo, 'notify_url' => $config['notify_url']], array_intersect_key($sent['payload'], array_flip(['product_code', 'mobile', 'merchant_order_no', 'notify_url'])));
        $real = $this->forward($sent);
        $this->assertSame('OK', json_decode($real, true)['code'], $real);
        $upstreamOrder = Order::where('merchant_id', $upstream->id)->where('merchant_order_no', $request->attemptNo)->first();
        $this->assertSame([$mobile, $config['notify_url']], [$upstreamOrder->mobile, $upstreamOrder->notify_url], '上游建了单，通知地址是我们的回调地址');
        $this->stub($real);
        $result = $this->driver()->recharge($request);
        $this->assertSame([RechargeStatus::Processing, false, $upstreamOrder->order_no], [$result->status, $result->callFailed, $result->supplierOrderNo]);
        $this->assertArrayNotHasKey('sign', json_decode((string) $result->request, true), '原始报文不记签名');

        // 查单
        $this->assertSame(RechargeStatus::Processing, $this->roundTrip(fn () => $this->driver()->query($request))->status);
        Order::where('id', $upstreamOrder->id)->update(['status' => Order::STATUS_SUCCESS, 'finished_at' => date('Y-m-d H:i:s')]);
        $queried = $this->roundTrip(fn () => $this->driver()->query($request));
        $this->assertSame([RechargeStatus::Success, $upstreamOrder->order_no], [$queried->status, $queried->supplierOrderNo]);
        $this->assertSame('GET', $this->http->requests[0]['method']);

        // 余额、商品列表
        $this->assertSame((string) Merchant::find($upstream->id)->balance, $this->roundTrip(fn () => $this->driver()->balance($config)));
        $products = array_map(static fn ($p) => $p->toArray(), $this->roundTrip(fn () => $this->driver()->upstreamProducts($config)));
        $this->assertContains(['code' => $product->code, 'name' => $product->name, 'price' => '99.50', 'face_value' => 100, 'operators' => ['cmcc'], 'on_sale' => true, 'note' => null], $products);

        // 结果通知：真实的商户通知交给驱动验签
        $this->http->requests = [];
        $this->stub('success');
        make(MerchantNotifyService::class)->notify($upstreamOrder->id, 1, (int) Order::find($upstreamOrder->id)->notify_round);
        $notice = $this->http->requests[0];
        $this->assertSame($config['notify_url'], $notice['url']);
        $callback = $this->driver()->parseCallback($this->callbackRequest($notice['payload']), $config);
        $this->assertSame([true, 'success', $request->attemptNo, $upstreamOrder->order_no, RechargeStatus::Success], [$callback->verified, $callback->reply, $callback->attemptNo, $callback->supplierOrderNo, $callback->result?->status]);
    }

    public function testRechargeMapsReplies()
    {
        $request = new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF100', $this->staticConfig());
        foreach (['success' => RechargeStatus::Success, 'failed' => RechargeStatus::Failed, 'processing' => RechargeStatus::Processing] as $status => $expected) {
            $this->stub((string) json_encode(['code' => 'OK', 'message' => '成功', 'data' => $this->order($status, 'A0001')]));
            $this->assertSame($expected, $this->driver()->recharge($request)->status, $status);
        }
        // 其他 code：没建单、没扣款，判失败换下一家
        foreach (['INSUFFICIENT_BALANCE' => '余额不足', 'NO_CHANNEL' => '该号码所在地区暂时无法充值', 'INVALID_SIGN' => '签名错误', 'RATE_LIMITED' => '下单太频繁'] as $code => $message) {
            $this->stub((string) json_encode(['code' => $code, 'message' => $message, 'data' => null], JSON_UNESCAPED_UNICODE));
            $result = $this->driver()->recharge($request);
            $this->assertSame([RechargeStatus::Failed, "上游拒单：[{$code}] {$message}"], [$result->status, $result->message]);
        }
        // HTTP 不是 200、无法解析、没有 code：结果未知，转人工
        foreach ([[500, 'Internal Server Error.'], [502, '{"code":"OK"}'], [200, '<html></html>'], [200, '{"message":"x"}']] as [$status, $raw]) {
            $this->http->responses = [['status' => $status, 'body' => $raw]];
            $result = $this->driver()->recharge($request);
            $this->assertSame([RechargeStatus::Processing, true], [$result->status, $result->callFailed], $raw);
        }
        $this->http->responses = [['exception' => 'cURL error 28: timed out']];
        try {
            $this->driver()->recharge($request);
            $this->fail('应该抛异常');
        } catch (UnclearResultException $e) {
            $this->assertTrue($e->result->callFailed);
            $this->assertSame('A0001', json_decode((string) $e->result->request, true)['merchant_order_no']);
        }
    }

    public function testQueryNotFoundFailsOnlyAfterTwoMinutes()
    {
        $query = fn (?int $submittedAt) => $this->driver()->query(new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'HF100', $this->staticConfig(), 'U1', null, $submittedAt));
        $notFound = (string) json_encode(['code' => 'ORDER_NOT_FOUND', 'message' => '订单不存在', 'data' => null], JSON_UNESCAPED_UNICODE);

        $this->stub($notFound);
        $this->assertSame([RechargeStatus::Processing, true], [($r = $query(time() - 30))->status, $r->notFound]);
        $this->assertSame([RechargeStatus::Failed, true], [($r = $query(time() - 121))->status, $r->notFound]);
        $this->assertSame(RechargeStatus::Processing, $query(null)->status, '不知道提交时间：只记录');
        // 订单号对不上、其他报错：处理中
        foreach ([json_encode(['code' => 'OK', 'data' => $this->order('success', 'OTHER')]), json_encode(['code' => 'INVALID_SIGN', 'message' => 'x']), 'oops'] as $raw) {
            $this->stub((string) $raw);
            $result = $query(time() - 300);
            $this->assertSame([RechargeStatus::Processing, false], [$result->status, $result->notFound], (string) $raw);
        }
    }

    public function testBalanceAndProductErrors()
    {
        $this->stub((string) json_encode(['code' => 'INVALID_APP_KEY', 'message' => 'AppKey 不存在']));
        try {
            $this->driver()->balance($this->staticConfig());
            $this->fail('应该抛异常');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('INVALID_APP_KEY', $e->getMessage());
        }
        // 多个运营商价格：进价取最高的，各运营商价格写进说明
        $this->stub((string) json_encode(['code' => 'OK', 'data' => [['product_code' => 'HF100', 'name' => '话费100', 'face_value' => 100, 'prices' => ['cmcc' => '99.50', 'ctcc' => '99.80']]]]));
        $this->assertSame(
            [['code' => 'HF100', 'name' => '话费100', 'price' => '99.80', 'face_value' => 100, 'operators' => ['cmcc', 'ctcc'], 'on_sale' => true, 'note' => '移动 99.50 / 电信 99.80']],
            array_map(static fn ($p) => $p->toArray(), $this->driver()->upstreamProducts($this->staticConfig())),
        );
    }

    public function testCallbackIsVerifiedAndApplied()
    {
        [$merchant, $product, $mobile, $supplier] = $this->downstream();
        $this->stub((string) json_encode(['code' => 'OK', 'data' => $this->order('processing', 'x')]));
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->assertSame([Order::STATUS_PROCESSING, 'U1'], [Order::find($order->id)->status, $attempt->supplier_order_no]);

        $notice = $this->order('success', $attempt->attempt_no) + ['app_key' => 'up_app_key', 'timestamp' => time(), 'nonce' => bin2hex(random_bytes(8))];
        // 签名不对、AppKey 不对、时间戳过期：拒绝，订单不变
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, ['sign' => str_repeat('0', 64)] + $notice));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['app_key' => 'other'] + $notice)));
        $this->assertSame([400, 'fail'], $this->supplierCallback($supplier, $this->signed(['timestamp' => time() - 600] + $notice)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 人工补发的 processing：照常应答，订单不变
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed(['status' => 'processing', 'finished_at' => null] + $notice)));
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);

        // 成功：订单成功，不用再查单
        $this->http->requests = [];
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($notice)));
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($order->id)->status);
        $this->assertSame([], $this->http->requests);
    }

    public function testFailedCallbackMovesToNextSupplier()
    {
        [$merchant, $product, $mobile, $supplier] = $this->downstream();
        $this->stub((string) json_encode(['code' => 'OK', 'data' => $this->order('processing', 'x')]));
        $order = $this->placeOrder($merchant, $product, $mobile);
        $this->process()->submit($order->id);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();

        $notice = ['status' => 'failed', 'fail_reason' => '充值失败'] + $this->order('failed', $attempt->attempt_no) + ['app_key' => 'up_app_key', 'timestamp' => time(), 'nonce' => bin2hex(random_bytes(8))];
        $this->assertSame([200, 'success'], $this->supplierCallback($supplier, $this->signed($notice)));
        $this->assertSame(OrderAttempt::STATUS_FAILED, OrderAttempt::find($attempt->id)->status);
        $this->assertStringContainsString('充值失败', (string) OrderAttempt::find($attempt->id)->message);

        // 只有这一家：失败退款
        $this->process()->submit($order->id);
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);
    }

    public function testCancelCallsOpenApiCancel()
    {
        $config = ['api_url' => 'https://pb-up.test/', 'app_key' => 'ak', 'app_secret' => 'as'];
        $request = new RechargeRequest('A0001', '13800138000', 100, 'cmcc', '广东', 'P100', $config);
        $this->stub((string) json_encode(['code' => 'OK', 'message' => '已提交撤单，请等待结果', 'data' => ['cancel_status' => 'cancelling']]));
        $this->assertSame(CancelStatus::Accepted, $this->driver()->cancel($request)->status);
        $sent = $this->http->requests[0];
        $this->assertSame(['POST_JSON', 'https://pb-up.test/open/v1/cancel'], [$sent['method'], $sent['url']]);
        $this->assertSame(['A0001', 'ak'], [$sent['payload']['merchant_order_no'], $sent['payload']['app_key']]);
        $this->assertSame(make(OpenApiSigner::class)->sign(array_diff_key($sent['payload'], ['sign' => 1]), 'as'), $sent['payload']['sign']);

        $this->stub((string) json_encode(['code' => 'CANCEL_REJECTED', 'message' => '当前充值通道不支持撤单', 'data' => null]));
        $this->assertSame(CancelStatus::Rejected, $this->driver()->cancel($request)->status);
        $this->stub('error', 500);
        $this->assertSame(CancelStatus::Unclear, $this->driver()->cancel($request)->status);
    }

    /**
     * 上游那套系统里的商户和可下单商品（同一个测试库）。
     *
     * @return array{0: Merchant, 1: Product, 2: string}
     */
    private function upstream(string $balance): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $product = $this->createProduct([$supplierProduct->id => 1]);
        $merchant = $this->createMerchant($balance);
        $this->openProduct($merchant, $product, ['cmcc' => '99.50']);

        return [$merchant, $product, $this->createSegment('cmcc', '广东')];
    }

    /**
     * 我们这边：商户下单，走 phonebill 驱动的供应商。
     *
     * @return array{0: Merchant, 1: Product, 2: string, 3: Supplier}
     */
    private function downstream(): array
    {
        $supplier = $this->createSupplier(['广东']);
        $supplier->update(['driver' => 'phonebill', 'config' => make(Encrypter::class)->encrypt(json_encode($this->staticConfig()))]);
        $supplierProduct = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.80');
        $product = $this->createProduct([$supplierProduct->id => 1]);
        $merchant = $this->createMerchant('200.00');
        $this->openProduct($merchant, $product, ['cmcc' => '99.80']);

        return [$merchant, $product, $this->createSegment('cmcc', '广东'), $supplier];
    }

    /**
     * @return array<string, string>
     */
    private function config(Merchant $upstream): array
    {
        return ['api_url' => 'https://pb-up.test/', 'app_key' => $upstream->app_key, 'app_secret' => self::MERCHANT_SECRET, 'notify_url' => 'https://pb.test/notify/supplier/pb'];
    }

    /**
     * @return array<string, string>
     */
    private function staticConfig(): array
    {
        return ['api_url' => 'https://pb-up.test', 'app_key' => 'up_app_key', 'app_secret' => 'up_secret', 'notify_url' => 'https://pb.test/notify/supplier/pb'];
    }

    /**
     * 先让驱动发一次请求记下参数，交给真实的开放接口，再把真实返回交给驱动重跑一次。
     */
    private function roundTrip(callable $call): mixed
    {
        $this->http->requests = [];
        $this->stub('{}');
        try {
            $call();
        } catch (RuntimeException) {
            // 假返回解析不了，没关系，要的是发出的参数
        }
        $this->stub($this->forward($this->http->requests[0]));
        $this->http->requests = [];

        return $call();
    }

    /**
     * 把驱动发出的请求交给本项目真实的 /open/v1 接口，返回响应体。
     *
     * @param array{method: string, url: string, payload: array<string, mixed>} $sent
     */
    private function forward(array $sent): string
    {
        $path = (string) parse_url($sent['url'], PHP_URL_PATH);
        $response = $sent['method'] === 'POST_JSON'
            ? $this->client->request('POST', $path, ['json' => $sent['payload'], 'headers' => ['Content-Type' => 'application/json']])
            : $this->client->request('GET', $path, ['query' => $sent['payload']]);
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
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
    private function order(string $status, string $merchantOrderNo): array
    {
        return [
            'order_no' => 'U1', 'merchant_order_no' => $merchantOrderNo, 'product_code' => 'HF100', 'mobile' => '13800138000', 'operator' => 'cmcc',
            'face_value' => 100, 'amount' => '99.50', 'status' => $status, 'fail_reason' => null, 'created_at' => '2026-11-30 12:00:00',
            'finished_at' => $status === 'processing' ? null : '2026-11-30 12:01:30',
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function signed(array $params): array
    {
        return $params + ['sign' => make(OpenApiSigner::class)->sign($params, 'up_secret')];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function callbackRequest(array $payload): Request
    {
        return new Request('POST', '/notify/supplier/pb', ['Content-Type' => 'application/json'], new SwooleStream((string) json_encode($payload, JSON_UNESCAPED_UNICODE)));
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

    private function stub(string $body, int $status = 200): void
    {
        $this->http->responses = [['status' => $status, 'body' => $body]];
    }

    private function driver(): PhoneBillDriver
    {
        return ApplicationContext::getContainer()->get(PhoneBillDriver::class);
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
