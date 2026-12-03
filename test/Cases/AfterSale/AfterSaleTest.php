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

namespace HyperfTest\Cases\AfterSale;

use App\Model\AdminOperationLog;
use App\Model\AfterSale;
use App\Model\AfterSaleMessage;
use App\Model\Order;
use App\Service\Order\OrderService;
use HyperfTest\HttpTestCase;

use function Hyperf\Support\make;

/**
 * 售后单：谁能发起、双方沟通、状态流转、未读、内部备注不外露、权限。
 *
 * @internal
 * @coversNothing
 */
class AfterSaleTest extends HttpTestCase
{
    use AfterSaleScenarios;

    private const PASSWORD = 'correct-password';

    public function testOnlyVisibleSuccessfulOrdersInTimeCanOpen()
    {
        $merchant = $this->createMerchant('10.00');
        $token = $this->merchantToken($merchant);
        $category = $this->createAfterSaleCategory();
        $data = fn (Order $o, array $override = []) => $override + ['order_id' => $o->id, 'category_id' => $category->id, 'content' => '没有到账'];

        foreach ([Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT, Order::STATUS_HELD, Order::STATUS_FAILED] as $status) {
            $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($this->createOrder($merchant, $status)), $status);
        }
        $hidden = $this->createOrder($merchant, Order::STATUS_SUCCESS, ['manual_only' => true]);
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($hidden), '人工处理单没手动回调');
        $hidden->update(['manual_notified_at' => date('Y-m-d H:i:s')]);
        $this->assertTrue($this->ok('POST', '/merchant/after-sales', $token, $data($hidden))['created']);

        // 期限按完成时间算；0 不限
        $old = $this->createOrder($merchant, Order::STATUS_SUCCESS, ['finished_at' => date('Y-m-d H:i:s', time() - 31 * 86400)]);
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($old), '超期');
        $this->settings->days = 0;
        $this->assertTrue($this->ok('POST', '/merchant/after-sales', $token, $data($old))['created']);
        $this->settings->days = 30;

        // 别人的订单、分类停用 / 不存在、没填描述、描述太长、图片不是自己的
        $order = $this->createOrder($merchant);
        $theirs = $this->createMerchant();
        $theirToken = $this->merchantToken($theirs);
        $this->rejected(404, 'POST', '/merchant/after-sales', $theirToken, $data($order), '别人的订单');
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($order, ['category_id' => $this->createAfterSaleCategory('disabled')->id]), '停用的分类');
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($order, ['category_id' => 0]), '没选分类');
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($order, ['content' => '  ']), '没填描述');
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($order, ['content' => str_repeat('长', 1001)]), '描述太长');
        $theirImage = $this->upload('/merchant/after-sale-images', $theirToken);
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($order, ['images' => [$theirImage]]), '别人的图片');
        $image = $this->upload('/merchant/after-sale-images', $token);
        $this->rejected(422, 'POST', '/merchant/after-sales', $token, $data($order, ['images' => array_fill(0, 6, $image)]), '图片太多');
        $this->assertSame(0, AfterSale::where('order_id', $order->id)->count());

        $created = $this->ok('POST', '/merchant/after-sales', $token, $data($order, ['images' => [$image]]));
        $this->assertSame([AfterSale::STATUS_PENDING, $category->name, $order->order_no, false], [$created['status'], $created['category_name'], $created['order_no'], $created['unread']]);
        $this->assertSame(['merchant', '没有到账', 1], [$created['messages'][0]['type'], $created['messages'][0]['content'], count($created['messages'][0]['image_urls'])]);
    }

    public function testOneOpenAfterSalePerOrderAndReopenAfterClose()
    {
        $merchant = $this->createMerchant();
        $token = $this->merchantToken($merchant);
        $order = $this->createOrder($merchant);
        $first = $this->openAfterSale($token, $order);
        $again = $this->openAfterSale($token, $order);
        $this->assertSame([true, false, $first['id']], [$first['created'], $again['created'], $again['id']], '没关闭的只能有一张');
        $this->assertSame($first['id'], $this->ok('GET', "/merchant/orders/{$order->id}", $token)['after_sale_id']);

        $closed = $this->ok('POST', "/merchant/after-sales/{$first['id']}/close", $token);
        $this->assertSame(['closed', 'merchant'], [$closed['status'], $closed['closed_by_type']]);
        $this->assertNull($this->ok('GET', "/merchant/orders/{$order->id}", $token)['after_sale_id']);
        $this->rejected(422, 'POST', "/merchant/after-sales/{$first['id']}/messages", $token, ['content' => 'x'], '关闭后不能再发');
        $this->rejected(422, 'POST', "/merchant/after-sales/{$first['id']}/close", $token, [], '不能重复关闭');

        $second = $this->openAfterSale($token, $order);
        $this->assertTrue($second['created']);
        $this->assertNotSame($first['id'], $second['id']);
    }

    public function testConversationStatusUnreadAndNotes()
    {
        $merchant = $this->createMerchant('10.00');
        $token = $this->merchantToken($merchant);
        $admin = $this->adminToken();
        $order = $this->createOrder($merchant);
        $s = $this->openAfterSale($token, $order);
        $path = "/admin/after-sales/{$s['id']}";
        $lastMine = $this->ok('GET', $path, $admin)['last_merchant_message_id'];

        // 内部备注：不改状态，商户看不到，也不算未读
        $note = $this->ok('POST', "{$path}/note", $admin, ['content' => '供应商说已到账', 'images' => [$this->upload('/admin/after-sales/images', $admin)]]);
        $this->assertSame('pending', $note['status']);
        $mine = $this->ok('GET', "/merchant/after-sales/{$s['id']}", $token);
        $this->assertSame(['merchant'], array_column($mine['messages'], 'type'));
        $this->assertSame(0, $this->ok('GET', '/merchant/after-sales/unread-count', $token)['count']);

        // 回复前商户又补充了：拒绝，刷新后才能回
        $this->ok('POST', "/merchant/after-sales/{$s['id']}/messages", $token, ['content' => '补充一下']);
        $this->rejected(422, 'POST', "{$path}/reply", $admin, ['content' => '查一下', 'last_merchant_message_id' => $lastMine], '没看到最新的');
        $this->rejected(422, 'POST', "{$path}/close", $admin, ['conclusion' => '好了', 'last_merchant_message_id' => $lastMine], '没看到最新的');
        $this->rejected(422, 'POST', "{$path}/reply", $admin, ['content' => ''], '空回复');
        $lastMine = $this->ok('GET', $path, $admin)['last_merchant_message_id'];
        $replied = $this->ok('POST', "{$path}/reply", $admin, ['content' => '正在核实', 'last_merchant_message_id' => $lastMine]);
        $this->assertSame('replied', $replied['status']);
        $this->assertSame('Test Admin', end($replied['messages'])['sender_name']);

        // 商户未读；看的不是最后一条就不清
        $mine = $this->ok('GET', "/merchant/after-sales/{$s['id']}", $token);
        $this->assertTrue($mine['unread']);
        $this->assertStringNotContainsString('Test Admin', json_encode($mine, JSON_UNESCAPED_UNICODE), '不露管理员是谁');
        foreach (['cost_price', 'profit', 'supplier_id', 'supplier_name'] as $internal) {
            $this->assertArrayNotHasKey($internal, $mine['order']);
        }
        $this->assertSame(1, $this->ok('POST', "/merchant/after-sales/{$s['id']}/read", $token, ['last_message_id' => $lastMine])['count']);
        $this->assertSame(0, $this->ok('POST', "/merchant/after-sales/{$s['id']}/read", $token, ['last_message_id' => $mine['last_message_id']])['count']);

        // 商户再回复又变待处理；平台关闭要写结论
        $this->assertSame('pending', $this->ok('POST', "/merchant/after-sales/{$s['id']}/messages", $token, ['images' => [$this->upload('/merchant/after-sale-images', $token)]])['status']);
        $lastMine = $this->ok('GET', $path, $admin)['last_merchant_message_id'];
        $this->rejected(422, 'POST', "{$path}/close", $admin, ['conclusion' => '', 'last_merchant_message_id' => $lastMine], '结论必填');
        $closed = $this->ok('POST', "{$path}/close", $admin, ['conclusion' => '已到账', 'last_merchant_message_id' => $lastMine]);
        $this->assertSame(['closed', 'admin'], [$closed['status'], $closed['closed_by_type']]);
        $this->rejected(422, 'POST', "{$path}/reply", $admin, ['content' => 'x', 'last_merchant_message_id' => $lastMine], '关闭后不能再回');
        $this->ok('POST', "{$path}/note", $admin, ['content' => '关闭后还能记备注']);
        $this->assertSame(1, $this->ok('GET', '/merchant/after-sales?unread=1', $token)['total']);
        $this->assertSame(1, AdminOperationLog::where('action', 'close_after_sale')->where('target_id', $s['id'])->count());

        // 全程不动订单和钱
        $this->assertSame([], $this->logs($order));
        $this->assertSame('10.00', $this->balance($merchant));
        $this->assertSame($order->toArray(), Order::find($order->id)->toArray());
        $this->assertSame([], $this->dispatcher->notifies);
        $this->assertArrayNotHasKey('after_sale_id', make(OrderService::class)->present($order), '开放接口的返回不变');
        $this->assertArrayNotHasKey('after_sale_refund', make(OrderService::class)->present($order));
    }

    public function testOtherMerchantsSeeNothing()
    {
        $token = $this->merchantToken($mine = $this->createMerchant());
        $theirToken = $this->merchantToken($this->createMerchant());
        $s = $this->openAfterSale($token, $this->createOrder($mine));
        foreach ([['GET', ''], ['POST', '/messages'], ['POST', '/close'], ['POST', '/read']] as [$method, $suffix]) {
            $this->rejected(404, $method, "/merchant/after-sales/{$s['id']}{$suffix}", $theirToken, ['content' => 'x', 'last_message_id' => 1]);
        }
        $list = $this->ok('GET', '/merchant/after-sales', $theirToken);
        $this->assertSame([[], 0], [$list['data'], $list['total']]);
    }

    public function testListFilters()
    {
        $merchant = $this->createMerchant();
        $token = $this->merchantToken($merchant);
        $admin = $this->adminToken(['after_sale.view']);
        $category = $this->createAfterSaleCategory();
        $first = $this->openAfterSale($token, $o1 = $this->createOrder($merchant), $category);
        $second = $this->openAfterSale($token, $o2 = $this->createOrder($merchant));
        AfterSale::where('id', $first['id'])->update(['created_at' => '2020-01-01 00:00:00']);
        AfterSale::where('id', $second['id'])->update(['pending_since' => '2020-01-02 00:00:00']);

        $ids = fn (string $query, string $as, string $prefix) => array_column($this->ok('GET', "/{$prefix}/after-sales?{$query}", $as)['data'], 'id');
        $this->assertSame([$second['id'], $first['id']], $ids("merchant_id={$merchant->id}", $admin, 'admin'), '默认全部状态、不限日期，最新的在前');
        AfterSale::where('id', $first['id'])->update(['pending_since' => '2020-01-01 00:00:00']);
        $this->assertSame([$first['id'], $second['id']], $ids("merchant_id={$merchant->id}&status=pending", $admin, 'admin'), '待处理的等最久的在前');
        $this->assertSame([$second['id']], $ids("merchant_id={$merchant->id}&created_from=" . date('Y-m-d'), $admin, 'admin'), '选了日期就按日期');

        // 状态数量：跟着筛选条件走、不受选的状态影响；耗时：完成的是发起到完成，没完成的到现在
        AfterSale::where('id', $first['id'])->update(['status' => AfterSale::STATUS_CLOSED, 'created_at' => '2020-01-01 00:00:00', 'closed_at' => '2020-01-01 01:00:05', 'pending_since' => null]);
        foreach (["/admin/after-sales?merchant_id={$merchant->id}" => $admin, '/merchant/after-sales?x=1' => $token] as $path => $as) {
            $all = $this->ok('GET', $path, $as);
            $this->assertSame(['all' => 2, 'pending' => 1, 'replied' => 0, 'closed' => 1], $all['status_counts']);
            $closed = $this->ok('GET', "{$path}&status=closed", $as);
            $this->assertSame([1, $all['status_counts'], 3605], [$closed['total'], $closed['status_counts'], $closed['data'][0]['duration']]);
            $this->assertLessThan(60, $this->ok('GET', "{$path}&status=pending", $as)['data'][0]['duration']);
            $none = $this->ok('GET', "{$path}&keyword=no_such", $as);
            $this->assertSame([0, 0, 0, 0], array_values($none['status_counts']));
        }
        AfterSale::where('id', $first['id'])->update(['status' => AfterSale::STATUS_PENDING]);

        foreach ([['admin', $admin], ['merchant', $token]] as [$prefix, $as]) {
            $this->assertSame([$first['id']], $ids("keyword={$o1->order_no}", $as, $prefix));
            $this->assertSame([$second['id']], $ids("keyword={$o2->merchant_order_no}", $as, $prefix));
            $this->assertSame([$first['id']], $ids("mobile={$o1->mobile}", $as, $prefix));
            $this->assertSame([$first['id']], $ids("category_id={$category->id}&status=pending", $as, $prefix));
            $this->assertSame([], $ids('keyword=no_such', $as, $prefix), '筛不出数据');
        }
        $row = $this->ok('GET', "/admin/after-sales?keyword={$o1->order_no}", $admin)['data'][0];
        $this->assertSame([$merchant->name, 'success', '99.50', '0.00', null], [$row['merchant_name'], $row['order_status'], $row['sale_price'], $row['after_sale_refund'], $row['supplier_name']]);
        $sp = $this->createSupplierProduct($supplier = $this->createSupplier(), ['cmcc']);
        Order::where('id', $o1->id)->update(['supplier_id' => $supplier->id, 'supplier_product_id' => $sp->id]);
        $row = $this->ok('GET', "/admin/after-sales?keyword={$o1->order_no}", $admin)['data'][0];
        $this->assertSame([$supplier->name, $sp->name], [$row['supplier_name'], $row['supplier_product_name']]);
        foreach (['supplier_name', 'supplier_product_name', 'order_status'] as $internal) {
            $this->assertArrayNotHasKey($internal, $this->ok('GET', "/merchant/after-sales?keyword={$o1->order_no}", $token)['data'][0], '商户看不到供应商');
        }
        $this->assertContains($merchant->id, array_column($this->ok('GET', '/admin/after-sales/filter-options', $admin)['merchants'], 'id'));
        $this->assertGreaterThanOrEqual(2, $this->ok('GET', '/admin/dashboard/after-sale-todos', $admin)['pending_after_sales']);
    }

    public function testPermissions()
    {
        $merchant = $this->createMerchant('0.00');
        $s = $this->openAfterSale($this->merchantToken($merchant), $this->createOrder($merchant));
        $none = $this->adminToken(['order.view']);
        $view = $this->adminToken(['after_sale.view']);
        $manage = $this->adminToken(['after_sale.view', 'after_sale.manage']);
        $path = "/admin/after-sales/{$s['id']}";

        foreach (['/admin/after-sales', $path, '/admin/after-sale-categories', '/admin/dashboard/after-sale-todos', '/admin/after-sales/filter-options', '/admin/after-sales/refund-orders'] as $get) {
            $this->rejected(403, 'GET', $get, $none);
        }
        foreach (['reply', 'note', 'close'] as $action) {
            $this->rejected(403, 'POST', "{$path}/{$action}", $view);
        }
        $this->rejected(403, 'POST', "{$path}/refund", $manage, ['amount' => '1', 'remark' => 'x', 'refunded' => '0.00']);
        $this->rejected(403, 'POST', '/admin/after-sale-categories', $manage, ['name' => 'x']);

        // 成本和利润只给有退款权限或订单查看权限的
        $this->assertArrayNotHasKey('profit', $this->ok('GET', $path, $view)['order']);
        $this->assertSame('1.50', $this->ok('GET', $path, $this->adminToken(['after_sale.view', 'order.view']))['order']['profit']);
        $this->assertSame('1.50', $this->ok('GET', $path, $this->adminToken(['after_sale.view', 'after_sale.refund']))['order']['profit']);
        $this->assertSame(1, AfterSaleMessage::where('after_sale_id', $s['id'])->count(), '被拒的都没写进去');
    }
}
