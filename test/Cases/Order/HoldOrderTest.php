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
use App\Model\MerchantBalanceLog;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\Product;
use App\Model\ProductCategory;
use App\Model\Supplier;
use App\Model\SupplierProduct;
use App\Network\HttpClient;
use App\Security\OpenApiSigner;
use App\Service\MerchantPortal\MerchantPortalService;
use App\Service\Order\OrderDispatcher;
use App\Service\Order\OrderProcessService;
use App\Service\Order\OrderService;
use App\Service\Product\ProductRouteService;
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
 * 压单（商品分类开关，docs/project.md 2.5）：供应商明确失败就转压单，不换下一家、不退款、不通知商户；
 * 人工重新提交（单笔 / 批量）、置失败退款；分类开关、待办数量。
 *
 * @internal
 * @coversNothing
 */
class HoldOrderTest extends HttpTestCase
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

    public function testFirstSupplierFailureHoldsOrderWithoutFailoverOrRefund()
    {
        [$merchant, $product, $category, $suppliers] = $this->scenario(['failed', 'success']);

        $order = $this->placeOrder($merchant, $product);
        $this->dispatcher->notifies = [];
        $this->process()->submit($order->id);

        $order = Order::find($order->id);
        $this->assertSame(Order::STATUS_HELD, $order->status, '第一家失败就压单');
        $this->assertSame([OrderAttempt::STATUS_FAILED], OrderAttempt::where('order_id', $order->id)->pluck('status')->all(), '没有换第二家');
        $this->assertSame('900.50', Merchant::find($merchant->id)->balance, '不退款');
        $this->assertSame(['order_pay'], MerchantBalanceLog::where('merchant_id', $merchant->id)->pluck('type')->all());
        $this->assertSame([], $this->dispatcher->notifies, '不通知商户');
        $this->assertNull($order->finished_at);

        // 开放接口查单、回调是充值中；商户后台显示等待处理
        $this->assertSame('processing', make(OrderService::class)->present($order)['status']);
        $this->assertSame('held', make(MerchantPortalService::class)->presentOrders([$order])[0]['status'], '商户后台显示等待处理');
        $this->assertSame('processing', $this->api($merchant, 'GET', '/open/v1/order', ['order_no' => $order->order_no])['data']['status']);

        // 押着的单再推提交任务也不会提交（不在待提交 / 处理中）
        $this->process()->submit($order->id);
        $this->assertSame(1, OrderAttempt::where('order_id', $order->id)->count());

        // 关掉开关：已经押着的不动，新失败的按正常规则换下一家
        $category->update(['hold_orders' => false]);
        $next = $this->placeOrder($merchant, $product);
        $this->process()->submit($next->id);
        $next = Order::find($next->id);
        $this->assertSame([Order::STATUS_SUCCESS, $suppliers[1]->id], [$next->status, $next->supplier_id]);
        $this->assertSame(Order::STATUS_HELD, Order::find($order->id)->status);
    }

    public function testNoAvailableChannelStillFailsAndRefunds()
    {
        [$merchant, $product, , , $supplierProducts] = $this->scenario(['failed']);
        $order = $this->placeOrder($merchant, $product);
        // 下单后通道没了：没有可用通道直接失败退款，不压单
        SupplierProduct::where('id', $supplierProducts[0]->id)->update(['status' => 'disabled']);
        make(ProductRouteService::class)->flushConfig();
        $this->process()->submit($order->id);

        $order = Order::find($order->id);
        $this->assertSame(Order::STATUS_FAILED, $order->status);
        $this->assertStringContainsString('没有可用的供应商通道', $order->fail_reason);
        $this->assertSame('1000.00', Merchant::find($merchant->id)->balance);
    }

    public function testFailureAfterTimeoutOrFromCallbackIsHeld()
    {
        [$merchant, $product, , $suppliers] = $this->scenario(['processing', 'success']);

        // 超时后上游失败：压单，不退款
        $order = $this->placeOrder($merchant, $product);
        $this->process()->submit($order->id);
        Order::where('id', $order->id)->update(['created_at' => date('Y-m-d H:i:s', time() - 3 * 3600)]);
        $this->process()->markTimeout();
        $this->assertSame(Order::STATUS_TIMEOUT, Order::find($order->id)->status);
        $attempt = OrderAttempt::where('order_id', $order->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $this->assertSame(Order::STATUS_HELD, Order::find($order->id)->status);
        $this->assertSame('900.50', Merchant::find($merchant->id)->balance);

        // 处理中的单回调失败：压单，不推换供应商的任务
        $second = $this->placeOrder($merchant, $product);
        $this->process()->submit($second->id);
        $this->dispatcher->submits = [];
        $attempt = OrderAttempt::where('order_id', $second->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $this->assertSame(Order::STATUS_HELD, Order::find($second->id)->status);
        $this->assertSame([], $this->dispatcher->submits);

        // 提交时接口异常（人工处理单）、之后上游回调失败：交回正常流程后压单，人工处理单标记取消
        $this->setMockResult($suppliers[0], 'timeout');
        $third = $this->placeOrder($merchant, $product);
        $this->process()->submit($third->id);
        $this->assertTrue(Order::find($third->id)->manual_only);
        $this->dispatcher->submits = [];
        $attempt = OrderAttempt::where('order_id', $third->id)->first();
        $this->supplierCallback($suppliers[0], ['attempt_no' => $attempt->attempt_no, 'status' => 'failed']);
        $third = Order::find($third->id);
        $this->assertSame([Order::STATUS_HELD, false], [$third->status, $third->manual_only]);
        $this->assertSame([], $this->dispatcher->submits);
    }

    public function testAdminResubmitsHeldOrderAndItHoldsAgainOnFailure()
    {
        [$merchant, $product, , $suppliers, $supplierProducts] = $this->scenario(['failed', 'success']);
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view', 'order.manage']));
        $order = $this->placeOrder($merchant, $product);
        $this->process()->submit($order->id);

        $detail = $this->body($this->jsonRequest('GET', "/admin/orders/{$order->id}", $token));
        $this->assertSame('held', $detail['status']);
        $this->assertNotEmpty(array_filter($detail['warnings'], static fn (string $w) => str_contains($w, '压单')));
        // 压单不能人工置成功
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/orders/{$order->id}/success", $token, ['remark' => 'x'])->getStatusCode());

        // 重新提交给试过的第一家：再失败继续压单，同一笔订单不重复扣款
        $this->dispatcher->submits = [];
        $resubmitted = $this->body($this->jsonRequest('POST', "/admin/orders/{$order->id}/resupply", $token, ['supplier_product_id' => $supplierProducts[0]->id, 'remark' => '上游补货了']));
        $this->assertSame('processing', $resubmitted['status']);
        $this->assertSame([['order_id' => $order->id, 'delay' => 0, 'preferred' => $supplierProducts[0]->id]], $this->dispatcher->submits);
        $this->process()->submit($order->id, $supplierProducts[0]->id);
        $this->assertSame(Order::STATUS_HELD, Order::find($order->id)->status);
        $this->assertSame([$supplierProducts[0]->id, $supplierProducts[0]->id], OrderAttempt::where('order_id', $order->id)->orderBy('id')->pluck('supplier_product_id')->all(), '只提交给选的那家，不轮换');

        // 重新提交给第二家，上游先返回处理中、之后回调成功：订单改成功并回调商户
        $this->setMockResult($suppliers[1], 'processing');
        $this->dispatcher->notifies = [];
        $this->jsonRequest('POST', "/admin/orders/{$order->id}/resupply", $token, ['supplier_product_id' => $supplierProducts[1]->id, 'remark' => '换一家']);
        $this->process()->submit($order->id, $supplierProducts[1]->id);
        $this->assertSame(Order::STATUS_PROCESSING, Order::find($order->id)->status);
        $attempt = OrderAttempt::where('order_id', $order->id)->orderByDesc('id')->first();
        $this->supplierCallback($suppliers[1], ['attempt_no' => $attempt->attempt_no, 'status' => 'success']);
        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_SUCCESS, $suppliers[1]->id], [$order->status, $order->supplier_id]);
        $this->assertSame([$order->id], array_column($this->dispatcher->notifies, 'order_id'), '回调商户');
        $this->assertSame('success', make(OrderService::class)->present($order)['status']);
        $this->assertSame('900.50', Merchant::find($merchant->id)->balance);

        // 下单很久之后才重新提交的单会马上被标超时，上游回调成功照样改成功并回调商户
        $old = $this->placeOrder($merchant, $product);
        $this->process()->submit($old->id);
        $this->jsonRequest('POST', "/admin/orders/{$old->id}/resupply", $token, ['supplier_product_id' => $supplierProducts[1]->id, 'remark' => '补货']);
        $this->process()->submit($old->id, $supplierProducts[1]->id);
        Order::where('id', $old->id)->update(['created_at' => date('Y-m-d H:i:s', time() - 3 * 3600)]);
        $this->process()->markTimeout();
        $this->assertSame(Order::STATUS_TIMEOUT, Order::find($old->id)->status);
        $this->dispatcher->notifies = [];
        $attempt = OrderAttempt::where('order_id', $old->id)->orderByDesc('id')->first();
        $this->supplierCallback($suppliers[1], ['attempt_no' => $attempt->attempt_no, 'status' => 'success']);
        $this->assertSame(Order::STATUS_SUCCESS, Order::find($old->id)->status);
        $this->assertSame([$old->id], array_column($this->dispatcher->notifies, 'order_id'));
    }

    public function testBatchResubmitAndConfirmFailed()
    {
        [$merchant, $product, , , $supplierProducts] = $this->scenario(['failed', 'success']);
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view', 'order.manage']));
        $held = [];
        foreach ([1, 2, 3] as $_) {
            $order = $this->placeOrder($merchant, $product);
            $this->process()->submit($order->id);
            $held[] = $order->id;
        }
        $this->assertSame([Order::STATUS_HELD], Order::whereIn('id', $held)->distinct()->pluck('status')->all());

        // 待办数量、压单筛选
        $todos = $this->body($this->jsonRequest('GET', '/admin/dashboard/order-todos', $token));
        $this->assertGreaterThanOrEqual(3, $todos['held_orders']);
        $list = $this->body($this->jsonRequest('GET', "/admin/orders?status=held&merchant_id={$merchant->id}", $token));
        $this->assertSame(3, $list['total']);
        $this->assertSame(3, $this->body($this->jsonRequest('GET', "/admin/orders/summary?status=held&merchant_id={$merchant->id}", $token))['held_count']);
        $empty = $this->jsonRequest('GET', "/admin/orders?status=held&merchant_id={$this->createMerchant()->id}", $token);
        $this->assertSame(200, $empty->getStatusCode());
        $this->assertSame([], $this->body($empty)['data']);

        // 批量重新提交：都提交给选的同一个供应商商品；不是等待处理的跳过
        $done = $this->placeOrder($merchant, $product);
        Order::where('id', $done->id)->update(['status' => Order::STATUS_SUCCESS]);
        $target = $supplierProducts[1]->id;
        $this->assertSame(422, $this->jsonRequest('POST', '/admin/orders/batch-resupply', $token, ['ids' => [$held[0]], 'supplier_product_id' => $target, 'remark' => str_repeat('长', 201)])->getStatusCode(), '备注选填，但最多 200 字');
        $this->assertSame(422, $this->jsonRequest('POST', '/admin/orders/batch-resupply', $token, ['ids' => [$held[0]], 'remark' => 'x'])->getStatusCode(), '必须选供应商商品');
        // 面值不同的不能一起批量
        Order::where('id', $done->id)->update(['face_value' => 50]);
        $mixed = $this->jsonRequest('POST', '/admin/orders/batch-resupply', $token, ['ids' => [$held[0], $done->id], 'supplier_product_id' => $target, 'remark' => 'x']);
        $this->assertSame(422, $mixed->getStatusCode());
        $this->assertStringContainsString('同一面值', (string) $mixed->getBody());
        Order::where('id', $done->id)->update(['face_value' => 100]);
        $this->assertSame(Order::STATUS_HELD, Order::find($held[0])->status, '整批被拒，一笔都没提交');

        $this->dispatcher->submits = [];
        // 备注选填
        $result = $this->body($this->jsonRequest('POST', '/admin/orders/batch-resupply', $token, ['ids' => [$held[0], $held[1], $done->id], 'supplier_product_id' => $target]));
        $this->assertSame([3, 2], [$result['total'], $result['succeeded']]);
        $this->assertSame([$done->id], array_column($result['failures'], 'id'));
        $this->assertSame([
            ['order_id' => $held[0], 'delay' => 0, 'preferred' => $target],
            ['order_id' => $held[1], 'delay' => 0, 'preferred' => $target],
        ], $this->dispatcher->submits);
        $this->assertSame([Order::STATUS_PROCESSING], Order::whereIn('id', [$held[0], $held[1]])->distinct()->pluck('status')->all());

        // 置失败：退款并通知商户
        $this->dispatcher->notifies = [];
        $failed = $this->body($this->jsonRequest('POST', "/admin/orders/{$held[2]}/fail", $token, ['remark' => '上游一直没货']));
        $this->assertSame('failed', $failed['status']);
        $this->assertSame([$held[2]], array_column($this->dispatcher->notifies, 'order_id'));
        $refunds = MerchantBalanceLog::where('merchant_id', $merchant->id)->where('type', MerchantBalanceLog::TYPE_ORDER_REFUND)->count();
        $this->assertSame(1, $refunds);
    }

    public function testResubmitToAnySupplierProduct()
    {
        [$merchant, $product, , , [$supplierProduct]] = $this->scenario(['failed']);
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view', 'order.manage']));
        $order = $this->placeOrder($merchant, $product);
        $this->process()->submit($order->id);

        // 没绑在这个平台商品上的供应商商品
        $other = $this->createSupplier(['*'], 'active', 'success');
        $unbound = $this->createSupplierProduct($other, ['cmcc', 'cucc'], 100, '99.80');
        $ctccOnly = $this->createSupplierProduct($other, ['ctcc'], 100, '97.00');
        $disabled = $this->createSupplierProduct($other, ['cmcc'], 100, '97.00', 'disabled');

        // 可选的：全部启用中的供应商商品，按供应商分组，带面值、成本、运营商
        $options = $this->body($this->jsonRequest('GET', '/admin/orders/resubmit-options', $token));
        $group = array_values(array_filter($options, static fn (array $s) => $s['supplier_id'] === $other->id))[0];
        $this->assertSame([$unbound->id, $ctccOnly->id], array_column($group['products'], 'supplier_product_id'), '停用的不列');
        $this->assertSame(['face_value' => 100, 'cost_price' => '99.80', 'operators' => ['cmcc', 'cucc']], array_intersect_key($group['products'][0], array_flip(['face_value', 'cost_price', 'operators'])));
        $this->assertSame(403, $this->jsonRequest('GET', '/admin/orders/resubmit-options', $this->loginAs($this->createAdminWithPermissions(['order.view'])))->getStatusCode());

        // 运营商不支持、停用的不能选
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/orders/{$order->id}/resupply", $token, ['supplier_product_id' => $ctccOnly->id, 'remark' => 'x'])->getStatusCode());
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/orders/{$order->id}/resupply", $token, ['supplier_product_id' => $disabled->id, 'remark' => 'x'])->getStatusCode());

        // 提交给没绑定的供应商商品（备注选填）：按它的成本记账
        $this->assertSame(200, $this->jsonRequest('POST', "/admin/orders/{$order->id}/resupply", $token, ['supplier_product_id' => $unbound->id])->getStatusCode());
        $this->process()->submit($order->id, $unbound->id);
        $order = Order::find($order->id);
        $this->assertSame([Order::STATUS_SUCCESS, $unbound->id, '99.80', '-0.30'], [$order->status, $order->supplier_product_id, $order->cost_price, $order->profit]);

        // 异常订单的手动补单仍只能选这笔订单能走的候选
        $abnormal = $this->placeOrder($merchant, $product);
        Order::where('id', $abnormal->id)->update(['status' => Order::STATUS_ABNORMAL]);
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/orders/{$abnormal->id}/resupply", $token, ['supplier_product_id' => $unbound->id, 'remark' => 'x'])->getStatusCode());
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/orders/{$abnormal->id}/resupply", $token, ['supplier_product_id' => $supplierProduct->id])->getStatusCode(), '异常订单补单仍要写备注');
    }

    public function testCategorySwitch()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['product.view', 'product.manage']));
        $created = $this->body($this->jsonRequest('POST', '/admin/product-categories', $token, ['name' => $this->uniq('分类'), 'hold_orders' => true]));
        $this->categoryIds[] = $created['id'];
        $this->assertTrue($created['hold_orders']);
        $this->assertTrue(ProductCategory::find($created['id'])->hold_orders);

        $this->assertSame(422, $this->jsonRequest('PUT', "/admin/product-categories/{$created['id']}", $token, ['hold_orders' => 'yes'])->getStatusCode());
        $this->assertTrue($this->body($this->jsonRequest('PUT', "/admin/product-categories/{$created['id']}", $token, ['sort' => 3]))['hold_orders'], '没传的不改');
        $this->assertFalse($this->body($this->jsonRequest('PUT', "/admin/product-categories/{$created['id']}", $token, ['hold_orders' => false]))['hold_orders']);

        $plain = $this->body($this->jsonRequest('POST', '/admin/product-categories', $token, ['name' => $this->uniq('分类')]));
        $this->categoryIds[] = $plain['id'];
        $this->assertFalse($plain['hold_orders'], '默认关闭');
    }

    /**
     * 一个开了压单的分类下的商品，每个模拟结果一个供应商（按顺序优先级 1、2…），余额 1000 的商户（移动价 99.50）。
     *
     * @param list<string> $results 模拟供应商的返回：success / failed / processing / timeout
     * @return array{0: Merchant, 1: Product, 2: ProductCategory, 3: list<Supplier>, 4: list<SupplierProduct>}
     */
    private function scenario(array $results): array
    {
        $suppliers = $supplierProducts = $bindings = [];
        foreach ($results as $i => $result) {
            $supplier = $this->createSupplier(['*'], 'active', $result);
            $sp = $this->createSupplierProduct($supplier, ['cmcc'], 100, '98.00');
            $suppliers[] = $supplier;
            $supplierProducts[] = $sp;
            $bindings[$sp->id] = $i + 1;
        }
        $category = $this->createCategory();
        $category->update(['hold_orders' => true]);
        $product = $this->createProduct($bindings);
        $product->update(['category_id' => $category->id]);
        $merchant = $this->createMerchant('1000.00');
        $this->openProduct($merchant, $product, ['cmcc' => '99.50']);

        return [$merchant, $product, $category, $suppliers, $supplierProducts];
    }

    private function placeOrder(Merchant $merchant, Product $product): Order
    {
        $result = $this->api($merchant, 'POST', '/open/v1/recharge', [
            'product_code' => $product->code,
            'mobile' => $this->createSegment('cmcc', '广东'),
            'merchant_order_no' => $this->uniq('M'),
        ]);
        $this->assertSame('OK', $result['code'], json_encode($result, JSON_UNESCAPED_UNICODE));

        return Order::where('order_no', $result['data']['order_no'])->first();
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

    private function process(): OrderProcessService
    {
        return ApplicationContext::getContainer()->get(OrderProcessService::class);
    }
}
