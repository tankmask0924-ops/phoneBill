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

namespace HyperfTest\Cases\Order;

use App\Model\Merchant;
use App\Model\MerchantUser;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\OrderCancel;
use App\Model\Product;
use App\Model\ProductCategory;
use App\Model\Supplier;
use App\Network\HttpClient;
use App\Security\Encrypter;
use App\Security\OpenApiSigner;
use App\Service\MerchantPortal\MerchantPortalService;
use App\Service\Order\OrderDispatcher;
use App\Service\Order\OrderProcessService;
use App\Service\Order\OrderService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ApplicationInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSourceFactory;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesAdmins;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\HttpTestCase;
use HyperfTest\Support\FakeHttpClient;
use HyperfTest\Support\FakeOrderDispatcher;

use function Hyperf\Support\make;

/**
 * 撤单（docs/project.md 2.5）：商品分类开关、开放接口 / 商户后台 / 管理后台撤单，撤单中上游失败直接退款、成功照常成功，
 * 上游拒绝 / 通道不支持撤单、没提交出去的本地撤单。
 *
 * @internal
 * @coversNothing
 */
class OrderCancelTest extends HttpTestCase
{
    use CreatesAdmins;
    use CreatesCatalog;

    private const PASSWORD = 'correct-password';

    private FakeOrderDispatcher $dispatcher;

    protected function setUp(): void
    {
        ApplicationContext::setContainer(new Container((new DefinitionSourceFactory())()));
        ApplicationContext::getContainer()->get(ApplicationInterface::class);
        $this->dispatcher = new FakeOrderDispatcher();
        ApplicationContext::getContainer()->set(OrderDispatcher::class, $this->dispatcher);
        ApplicationContext::getContainer()->set(HttpClient::class, new FakeHttpClient());
        $this->client = make(Client::class);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCatalog();
        $this->cleanUpAdmins();
        parent::tearDown();
    }

    public function testCancelledOrderFailsAndRefundsWithoutFailover()
    {
        [$merchant, $product, , $suppliers] = $this->scenario(['processing', 'success']);
        $order = $this->submittedOrder($merchant, $product);

        $result = $this->api($merchant, 'POST', '/open/v1/cancel', ['merchant_order_no' => $order->merchant_order_no]);
        $this->assertSame('OK', $result['code'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['order_no' => $order->order_no, 'merchant_order_no' => $order->merchant_order_no, 'cancel_status' => 'cancelling'], $result['data']);

        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_PROCESSING, Order::CANCEL_CANCELLING], [$order->status, $order->cancel_status], '订单状态不变，标为撤单中');
        $this->assertNotNull($order->cancel_requested_at);
        $cancel = OrderCancel::where('order_id', $order->id)->first();
        $this->assertSame([OrderCancel::SOURCE_API, OrderCancel::STATUS_ACCEPTED], [$cancel->source, $cancel->status]);
        $this->assertSame(OrderAttempt::where('order_id', $order->id)->value('id'), $cancel->attempt_id);

        // 开放接口查单仍是处理中，商户后台显示撤单中；再撤一次直接返回撤单中，不重复申请
        $this->assertSame('processing', $this->api($merchant, 'GET', '/open/v1/order', ['order_no' => $order->order_no])['data']['status']);
        $this->assertSame('cancelling', make(MerchantPortalService::class)->presentOrders([$order])[0]['status']);
        $again = $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no]);
        $this->assertSame(['OK', 'cancelling'], [$again['code'], $again['data']['cancel_status']]);
        $this->assertSame(1, OrderCancel::where('order_id', $order->id)->count());

        // 上游失败：不换第二家（第二家会成功），直接失败退款并通知商户
        $this->dispatcher->notifies = [];
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed', 'message' => '撤单退款']);
        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_FAILED, Order::CANCEL_CANCELLED], [$order->status, $order->cancel_status]);
        $this->assertStringStartsWith(Order::CANCEL_FAIL_PREFIX, $order->fail_reason);
        $this->assertSame(1, OrderAttempt::where('order_id', $order->id)->count(), '没有换下一家');
        $this->assertSame([], $this->dispatcher->submits);
        $this->assertSame('1000.00', Merchant::find($merchant->id)->balance, '已退款');
        $this->assertSame([$order->id], array_column($this->dispatcher->notifies, 'order_id'));
        $presented = make(OrderService::class)->present($order);
        $this->assertSame(['failed', '订单已撤单'], [$presented['status'], $presented['fail_reason']]);

        // 已出结果的不能再撤
        $this->assertSame('CANCEL_NOT_ALLOWED', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no])['code']);
    }

    public function testUpstreamSuccessAfterCancelStillSucceeds()
    {
        [$merchant, $product, , $suppliers] = $this->scenario(['processing']);
        $order = $this->submittedOrder($merchant, $product);
        $this->assertSame('OK', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no])['code']);

        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'success']);
        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_SUCCESS, Order::CANCEL_REJECTED], [$order->status, $order->cancel_status], '没撤住，照常成功，撤单失败');
        $this->assertSame('900.50', Merchant::find($merchant->id)->balance);
    }

    public function testCategorySwitchIsRequiredForMerchants()
    {
        [$merchant, $product, $category] = $this->scenario(['processing']);
        $category->update(['allow_cancel' => false]);
        $order = $this->submittedOrder($merchant, $product);

        $result = $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no]);
        $this->assertSame(['CANCEL_NOT_ALLOWED', '该商品不支持撤单'], [$result['code'], $result['message']]);
        $this->assertNull(Order::find($order->id)->cancel_status);
        $this->assertSame('INVALID_PARAMS', $this->api($merchant, 'POST', '/open/v1/cancel', [])['code']);
        $this->assertSame('ORDER_NOT_FOUND', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => 'NOPE'])['code']);

        // 别的商户的单查不到
        $other = $this->createMerchant('10.00');
        $this->assertSame('ORDER_NOT_FOUND', $this->api($other, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no])['code']);

        // 管理员不受开关限制
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view', 'order.manage']));
        $response = $this->jsonRequest('POST', "/admin/orders/{$order->id}/cancel", $token, ['remark' => '客户要求']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('cancelling', $this->body($response)['cancel_status']);
        $this->assertSame('cancelling', $this->body($response)['order']['cancel_status']);
        $cancel = OrderCancel::where('order_id', $order->id)->first();
        $this->assertSame([OrderCancel::SOURCE_ADMIN, '客户要求'], [$cancel->source, $cancel->reason]);
    }

    public function testRejectedCancelKeepsNormalFlow()
    {
        [$merchant, $product, , $suppliers] = $this->scenario(['processing', 'success']);
        $this->setCancelResult($suppliers[0], 'processing', 'rejected');
        $order = $this->submittedOrder($merchant, $product);

        $result = $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no]);
        $this->assertSame('CANCEL_REJECTED', $result['code']);
        $this->assertStringNotContainsString('模拟', $result['message'], '不把供应商的原话给商户');
        $this->assertSame(Order::CANCEL_REJECTED, Order::find($order->id)->cancel_status);
        $this->assertSame(OrderCancel::STATUS_REJECTED, OrderCancel::where('order_id', $order->id)->value('status'));

        // 撤单失败的单，上游失败照常换下一家
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $this->assertSame([$order->id], array_column($this->dispatcher->submits, 'order_id'), '推了换下一家的提交');

        // 管理员撤单被拒看得到上游原话
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view', 'order.manage']));
        $next = $this->submittedOrder($merchant, $product);
        $response = $this->jsonRequest('POST', "/admin/orders/{$next->id}/cancel", $token);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('模拟拒绝撤单', (string) $response->getBody());
    }

    public function testUnsupportedChannelIsRejectedByServer()
    {
        [$merchant, $product, , $suppliers] = $this->scenario(['processing']);
        $order = $this->submittedOrder($merchant, $product);
        // 中控没有撤单接口
        Supplier::where('id', $suppliers[0]->id)->update(['driver' => 'zhongkong']);

        $result = $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no]);
        $this->assertSame(['CANCEL_REJECTED', '当前充值通道不支持撤单'], [$result['code'], $result['message']]);
        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_PROCESSING, Order::CANCEL_REJECTED], [$order->status, $order->cancel_status]);
        $this->assertNotNull($order->cancel_requested_at, '撤单订单页能看到');
    }

    public function testUnclearReplyCountsAsCancelling()
    {
        [$merchant, $product, , $suppliers] = $this->scenario(['processing']);
        $this->setCancelResult($suppliers[0], 'processing', 'timeout');
        $order = $this->submittedOrder($merchant, $product);

        $result = $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no]);
        $this->assertSame(['OK', 'cancelling'], [$result['code'], $result['data']['cancel_status']]);
        $this->assertSame(OrderCancel::STATUS_UNCLEAR, OrderCancel::where('order_id', $order->id)->value('status'));
        $this->assertStringContainsString('模拟超时', OrderCancel::where('order_id', $order->id)->value('message'));
    }

    public function testOrdersWithoutInFlightSubmissionAreCancelledLocally()
    {
        [$merchant, $product, $category, $suppliers] = $this->scenario(['processing', 'success']);

        // 还没提交出去：直接失败退款，之后的提交任务不再提交
        $pending = $this->placeOrder($merchant, $product);
        $this->assertSame(Order::STATUS_PENDING, $pending->status);
        $result = $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $pending->order_no]);
        $this->assertSame(['OK', 'cancelled'], [$result['code'], $result['data']['cancel_status']]);
        $pending = Order::find($pending->id);
        $this->assertSame([Order::STATUS_FAILED, Order::CANCEL_CANCELLED], [$pending->status, $pending->cancel_status]);
        $this->assertSame(OrderCancel::STATUS_LOCAL, OrderCancel::where('order_id', $pending->id)->value('status'));
        $this->process()->submit($pending->id);
        $this->assertSame(0, OrderAttempt::where('order_id', $pending->id)->count());
        $this->assertSame('1000.00', Merchant::find($merchant->id)->balance);

        // 上一家刚失败、换下一家的提交还没执行：没有在途的提交，直接失败退款
        $order = $this->submittedOrder($merchant, $product);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);
        $this->assertSame('cancelled', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no])['data']['cancel_status']);
        $this->process()->submit($order->id);
        $this->assertSame(1, OrderAttempt::where('order_id', $order->id)->count(), '没有提交给第二家');
        $this->assertSame(Order::STATUS_FAILED, Order::find($order->id)->status);

        // 等待处理（压单）的单：直接失败退款
        $category->update(['hold_orders' => true]);
        $held = $this->submittedOrder($merchant, $product);
        $attempt = OrderAttempt::where('order_id', $held->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $this->assertSame(Order::STATUS_HELD, Order::find($held->id)->status);
        $this->assertSame('cancelled', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $held->order_no])['data']['cancel_status']);
        $this->assertSame(Order::STATUS_FAILED, Order::find($held->id)->status);
        $this->assertSame('1000.00', Merchant::find($merchant->id)->balance);

        // 异常订单（可能上游已经建单）不能撤
        $abnormal = $this->submittedOrder($merchant, $product);
        Order::where('id', $abnormal->id)->update(['status' => Order::STATUS_ABNORMAL]);
        $this->assertSame('CANCEL_NOT_ALLOWED', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $abnormal->order_no])['code']);
    }

    public function testCancellingOrderIsNotHeldAndTimeoutFailsDirectly()
    {
        [$merchant, $product, $category, $suppliers] = $this->scenario(['processing', 'success']);
        $category->update(['hold_orders' => true]);

        // 压单分类：撤单中的单上游失败直接退款，不压单
        $order = $this->submittedOrder($merchant, $product);
        $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $order->order_no]);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $this->assertSame([Order::STATUS_FAILED, Order::CANCEL_CANCELLED], [Order::find($order->id)->status, Order::find($order->id)->cancel_status]);

        // 超时的单也能撤，查单查到失败直接退款
        $timeout = $this->submittedOrder($merchant, $product);
        Order::where('id', $timeout->id)->update(['status' => Order::STATUS_TIMEOUT]);
        $this->assertSame('cancelling', $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $timeout->order_no])['data']['cancel_status']);
        $this->setCancelResult($suppliers[0], 'failed', 'accepted');
        $this->process()->queryAttempt(OrderAttempt::where('order_id', $timeout->id)->first());
        $timeout = Order::find($timeout->id);
        $this->assertSame([Order::STATUS_FAILED, Order::CANCEL_CANCELLED], [$timeout->status, $timeout->cancel_status]);
        $this->assertSame('1000.00', Merchant::find($merchant->id)->balance);
    }

    public function testMerchantPortalCancel()
    {
        [$merchant, $product] = $this->scenario(['processing']);
        $order = $this->submittedOrder($merchant, $product);
        $token = $this->merchantLogin($merchant);

        $response = $this->merchantRequest('POST', "/merchant/orders/{$order->id}/cancel", $token);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->body($response);
        $this->assertSame(['cancelling', 'cancelling'], [$body['cancel_status'], $body['order']['status']]);
        $this->assertSame(OrderCancel::SOURCE_MERCHANT, OrderCancel::where('order_id', $order->id)->value('source'));
        $this->assertSame('cancelling', $this->body($this->merchantRequest('GET', "/merchant/orders/{$order->id}", $token))['status']);

        // 已出结果的 422，别的商户的 404
        Order::where('id', $order->id)->update(['status' => Order::STATUS_SUCCESS]);
        $this->assertSame(422, $this->merchantRequest('POST', "/merchant/orders/{$order->id}/cancel", $token)->getStatusCode());
        $this->assertSame(404, $this->merchantRequest('POST', "/merchant/orders/{$order->id}/cancel", $this->merchantLogin($this->createMerchant('1.00')))->getStatusCode());
    }

    public function testAdminCancelListAndCategorySwitch()
    {
        [$merchant, $product] = $this->scenario(['processing']);
        $cancelled = $this->submittedOrder($merchant, $product);
        $plain = $this->submittedOrder($merchant, $product);
        $this->api($merchant, 'POST', '/open/v1/cancel', ['order_no' => $cancelled->order_no]);
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view', 'order.manage', 'product.view', 'product.manage']));

        $list = $this->body($this->jsonRequest('GET', "/admin/orders?cancel=1&merchant_id={$merchant->id}", $token));
        $this->assertSame([$cancelled->id], array_column($list['data'], 'id'));
        $this->assertSame('cancelling', $list['data'][0]['cancel_status']);
        $this->assertSame([], $this->body($this->jsonRequest('GET', "/admin/orders?cancel=1&cancel_status=cancelled&merchant_id={$merchant->id}", $token))['data']);
        $this->assertCount(2, $this->body($this->jsonRequest('GET', "/admin/orders?merchant_id={$merchant->id}", $token))['data']);

        $detail = $this->body($this->jsonRequest('GET', "/admin/orders/{$cancelled->id}", $token));
        $this->assertSame([[OrderCancel::SOURCE_API, OrderCancel::STATUS_ACCEPTED]], array_map(static fn ($c) => [$c['source'], $c['status']], $detail['cancels']));
        $this->assertNotEmpty(array_filter($detail['warnings'], static fn ($w) => str_starts_with($w, '撤单中')));
        $this->assertSame([], $this->body($this->jsonRequest('GET', "/admin/orders/{$plain->id}", $token))['cancels']);

        // 分类开关：默认关，可改，传错 422
        $created = $this->body($this->jsonRequest('POST', '/admin/product-categories', $token, ['name' => $this->uniq('分类')]));
        $this->categoryIds[] = $created['id'];
        $this->assertFalse($created['allow_cancel'], '默认关闭');
        $this->assertTrue($this->body($this->jsonRequest('PUT', "/admin/product-categories/{$created['id']}", $token, ['allow_cancel' => true]))['allow_cancel']);
        $this->assertTrue(ProductCategory::find($created['id'])->allow_cancel);
        $this->assertSame(422, $this->jsonRequest('PUT', "/admin/product-categories/{$created['id']}", $token, ['allow_cancel' => 'yes'])->getStatusCode());
    }

    /**
     * 一个开了撤单的分类下的商品，每个模拟结果一个供应商（按顺序优先级 1、2…），余额 1000 的商户（移动价 99.50）。
     *
     * @param list<string> $results 模拟供应商的返回：success / failed / processing / timeout
     * @return array{0: Merchant, 1: Product, 2: ProductCategory, 3: list<Supplier>}
     */
    private function scenario(array $results): array
    {
        $suppliers = $bindings = [];
        foreach ($results as $i => $result) {
            $supplier = $this->createSupplier(['*'], 'active', $result);
            $sp = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.00');
            $suppliers[] = $supplier;
            $bindings[$sp->id] = $i + 1;
        }
        $category = $this->createCategory();
        $category->update(['allow_cancel' => true]);
        $product = $this->createProduct($bindings);
        $product->update(['category_id' => $category->id]);
        $merchant = $this->createMerchant('1000.00');
        $this->openProduct($merchant, $product, ['cmcc' => '99.50']);

        return [$merchant, $product, $category, $suppliers];
    }

    private function setCancelResult(Supplier $supplier, string $result, string $cancelResult): void
    {
        $supplier->update(['config' => make(Encrypter::class)->encrypt(json_encode(['result' => $result, 'cancel_result' => $cancelResult]))]);
    }

    private function placeOrder(Merchant $merchant, Product $product): Order
    {
        $result = $this->api($merchant, 'POST', '/open/v1/recharge', [
            'product_code' => $product->code,
            'mobile' => $this->createSegment('cmcc', '广东'),
            'merchant_order_no' => $this->uniq('M'),
        ]);
        $this->assertSame('OK', $result['code'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->dispatcher->submits = [];

        return Order::where('order_no', $result['data']['order_no'])->first();
    }

    /**
     * 下单并提交给第一家（模拟处理中），返回处理中的订单。
     */
    private function submittedOrder(Merchant $merchant, Product $product): Order
    {
        $order = $this->placeOrder($merchant, $product);
        $this->process()->submit($order->id);
        $order = Order::find($order->id);
        $this->assertSame(Order::STATUS_PROCESSING, $order->status);

        return $order;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function api(Merchant $merchant, string $method, string $path, array $params): array
    {
        $params += ['app_key' => $merchant->app_key, 'timestamp' => (string) time(), 'nonce' => bin2hex(random_bytes(8))];
        $params['sign'] = make(OpenApiSigner::class)->sign($params, self::MERCHANT_SECRET);
        $options = $method === 'GET' ? ['query' => $params] : ['json' => $params, 'headers' => ['Content-Type' => 'application/json']];

        return $this->body($this->client->request($method, $path, $options));
    }

    private function supplierCallback(Supplier $supplier, array $body): void
    {
        $response = $this->client->request('POST', "/notify/supplier/{$supplier->code}", [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => $body,
        ]);
        $this->assertSame(200, $response->getStatusCode());
    }

    private function merchantLogin(Merchant $merchant): string
    {
        $user = MerchantUser::create([
            'merchant_id' => $merchant->id,
            'username' => $this->uniq('mu_'),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ]);
        $response = $this->client->request('POST', '/merchant/auth/login', [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => ['username' => $user->username, 'password' => self::PASSWORD],
        ]);

        return $this->body($response)['token'];
    }

    private function merchantRequest(string $method, string $path, string $token)
    {
        return $this->client->request($method, $path, ['headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token]]);
    }

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
