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
use App\Model\AfterSaleMessage;
use App\Model\Merchant;
use App\Model\MerchantBalanceLog;
use App\Model\MerchantDailyStatement;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\ProvinceDailyStat;
use App\Model\ProvinceProductDailyStat;
use App\Service\AfterSale\AfterSaleStatsService;
use App\Service\Merchant\MerchantStatementService;
use App\Service\Order\OrderProcessService;
use App\Service\Order\OrderService;
use App\Service\Product\ProvinceStatsService;
use App\Supplier\RechargeResult;
use App\Supplier\RechargeStatus;
use HyperfTest\HttpTestCase;

use function Hyperf\Support\make;

/**
 * 售后退款：管理员手动退、部分退、不重复退；退过的订单冲正 / 手动回调只处理剩下的钱。
 *
 * @internal
 * @coversNothing
 */
class AfterSaleRefundTest extends HttpTestCase
{
    use AfterSaleScenarios;

    private const PASSWORD = 'correct-password';

    private Merchant $merchant;

    private Order $order;

    private string $admin;

    private int $id;

    public function testPartialRefunds()
    {
        $this->scenario();
        $present = make(OrderService::class)->present($this->order);

        $detail = $this->refund('30', '0.00');
        $this->assertSame(['success', '30.00', '69.50', '-28.50'], [$detail['order']['status'], $detail['order']['after_sale_refund'], $detail['order']['refundable_amount'], $detail['order']['profit']]);
        $last = end($detail['messages']);
        $this->assertSame(['refund', '30.00', '部分退款'], [$last['type'], $last['amount'], $last['content']]);
        $this->assertSame('pending', $detail['status'], '退款不改售后单状态');
        $this->refund('0.50', '30.00');
        $this->assertSame('130.50', $this->balance($this->merchant));
        $this->assertSame([['aftersale_refund', '30.00'], ['aftersale_refund', '0.50']], $this->logs($this->order));
        $log = MerchantBalanceLog::where('order_id', $this->order->id)->first();
        $this->assertSame("售后单 #{$this->id}：部分退款", $log->remark);
        $this->assertNotNull($log->admin_user_id);
        $this->assertSame($log->id, AfterSaleMessage::where('after_sale_id', $this->id)->where('type', 'refund')->value('balance_log_id'));

        // 已退金额对不上（连点、别人刚退过）、超额、金额和说明不对
        $this->refused(['amount' => '1', 'refunded' => '30.00'], '已退金额对不上');
        $this->refused(['amount' => '1', 'refunded' => null], '没带已退金额');
        $this->refused(['amount' => '69.01', 'refunded' => '30.50'], '超额');
        foreach (['0', '-1', '1.234', 'abc', null] as $amount) {
            $this->refused(['amount' => $amount, 'refunded' => '30.50'], '金额不对 ' . $amount);
        }
        $this->refused(['amount' => '1', 'refunded' => '30.50', 'remark' => ''], '没填说明');
        $this->assertSame('130.50', $this->balance($this->merchant));

        // 退满
        $detail = $this->refund('69', '30.50');
        $this->assertSame(['99.50', '0.00'], [$detail['order']['after_sale_refund'], $detail['order']['refundable_amount']]);
        $this->assertSame('199.50', $this->balance($this->merchant));
        $this->refused(['amount' => '0.01', 'refunded' => '99.50'], '已经退满');

        // 订单仍成功、不通知，开放接口返回不变；商户能看到退款和流水
        $order = Order::find($this->order->id);
        $this->assertSame([Order::STATUS_SUCCESS, 0, 'none', '-98.00'], [$order->status, $order->notify_round, $order->notify_status, $order->profit]);
        $this->assertSame([], $this->dispatcher->notifies);
        $this->assertSame($present, make(OrderService::class)->present($order));
        $token = $this->merchantToken($this->merchant);
        $this->assertSame('99.50', $this->ok('GET', "/merchant/orders/{$order->id}", $token)['after_sale_refund']);
        $this->assertSame(3, $this->ok('GET', '/merchant/balance-logs?type=aftersale_refund', $token)['total']);
        $this->assertSame(1, $this->ok('GET', '/merchant/after-sales/unread-count', $token)['count']);
        $this->assertSame(3, AdminOperationLog::where('action', 'refund_after_sale')->where('target_id', $this->id)->count());
        $viewer = $this->adminToken(['order.view', 'merchant.view']);
        $list = $this->ok('GET', "/admin/orders?keyword={$order->order_no}", $viewer);
        $summary = $this->ok('GET', "/admin/orders/summary?keyword={$order->order_no}", $viewer);
        $this->assertSame(['99.50', '-98.00', '99.50'], [$list['data'][0]['after_sale_refund'], $summary['profit'], $summary['after_sale_refund']]);
        $this->assertSame(3, $this->ok('GET', "/admin/balance-logs?type=aftersale_refund&order_id={$order->id}", $viewer)['total']);
    }

    public function testRefundNeedsOpenAfterSaleAndSuccessfulOrder()
    {
        $this->scenario();
        foreach ([Order::STATUS_ABNORMAL, Order::STATUS_FAILED] as $status) {
            Order::where('id', $this->order->id)->update(['status' => $status]);
            $this->refused(['amount' => '1', 'refunded' => '0.00'], $status);
        }
        Order::where('id', $this->order->id)->update(['status' => Order::STATUS_SUCCESS]);
        $last = $this->ok('GET', "/admin/after-sales/{$this->id}", $this->admin)['last_merchant_message_id'];
        $this->ok('POST', "/admin/after-sales/{$this->id}/close", $this->admin, ['conclusion' => '好了', 'last_merchant_message_id' => $last]);
        $this->refused(['amount' => '1', 'refunded' => '0.00'], '已关闭');
        $this->assertSame([], $this->logs($this->order));
        $this->rejected(404, 'POST', '/admin/after-sales/999999999/refund', $this->admin, ['amount' => '1', 'refunded' => '0.00', 'remark' => 'x']);
    }

    public function testRefundOrders()
    {
        $this->scenario();
        $list = fn (array $query, ?string $as = null) => $this->ok('GET', '/admin/after-sales/refund-orders?' . http_build_query($query), $as ?? $this->admin);
        $empty = $list(['merchant_id' => $this->merchant->id]);
        $this->assertSame([[], 0, ['order_count' => 0, 'refund_count' => 0, 'refund_amount' => '0.00']], [$empty['data'], $empty['total'], $empty['summary']], '有售后、没退款的不在里面');

        $sp = $this->createSupplierProduct($supplier = $this->createSupplier(), ['cmcc']);
        Order::where('id', $this->order->id)->update(['supplier_id' => $supplier->id, 'supplier_product_id' => $sp->id]);
        $this->refund('30', '0.00');
        // 完成后再发起一张，再退一次：还是一笔订单一行
        $last = $this->ok('GET', "/admin/after-sales/{$this->id}", $this->admin)['last_merchant_message_id'];
        $this->ok('POST', "/admin/after-sales/{$this->id}/close", $this->admin, ['conclusion' => '好了', 'last_merchant_message_id' => $last]);
        $first = $this->id;
        $this->id = $this->openAfterSale($this->merchantToken($this->merchant), $this->order)['id'];
        $this->refund('10.50', '30.00');
        AfterSaleMessage::where('after_sale_id', $first)->where('type', 'refund')->update(['created_at' => '2020-01-05 10:00:00']);

        $all = $list(['merchant_id' => $this->merchant->id]);
        $this->assertSame([1, ['order_count' => 1, 'refund_count' => 2, 'refund_amount' => '40.50']], [$all['total'], $all['summary']]);
        $row = $all['data'][0];
        $this->assertSame(
            [$this->order->order_no, $this->merchant->name, $this->id, 2, '40.50', '40.50', 'success', '99.50', $supplier->name, $sp->name, '-39.00'],
            [$row['order_no'], $row['merchant_name'], $row['after_sale_id'], $row['refund_count'], $row['refund_amount'], $row['after_sale_refund'], $row['order_status'], $row['sale_price'], $row['supplier_name'], $row['supplier_product_name'], $row['profit']]
        );
        // 按退款时间筛：次数、金额只算日期内的，累计已退不变
        $old = $list(['merchant_id' => $this->merchant->id, 'created_from' => '2020-01-05', 'created_to' => '2020-01-05'])['data'][0];
        $this->assertSame([1, '30.00', '40.50', $first, '2020-01-05 10:00:00'], [$old['refund_count'], $old['refund_amount'], $old['after_sale_refund'], $old['after_sale_id'], $old['last_refund_at']]);
        foreach ([['keyword' => $this->order->order_no], ['keyword' => (string) $first], ['mobile' => $this->order->mobile], ['merchant_id' => $this->merchant->id, 'supplier_id' => $supplier->id]] as $query) {
            $this->assertSame([$this->order->id], array_column($list($query)['data'], 'order_id'), json_encode($query));
        }
        $this->assertSame([], $list(['merchant_id' => $this->merchant->id, 'supplier_id' => 999999999])['data']);
        $this->assertSame([], $list(['keyword' => 'no_such'])['data']);

        // 成本、利润看权限；订单被冲正、归档后照样列出来
        $this->assertArrayNotHasKey('profit', $list(['merchant_id' => $this->merchant->id], $this->adminToken(['after_sale.view']))['data'][0]);
        Order::where('id', $this->order->id)->update(['status' => Order::STATUS_FAILED]);
        $this->assertSame('failed', $list(['merchant_id' => $this->merchant->id])['data'][0]['order_status']);
        $this->rejected(403, 'GET', '/admin/after-sales/refund-orders', $this->adminToken(['order.view']));
    }

    public function testReverseOnlyRefundsTheRest()
    {
        $this->scenario();
        $this->refund('30', '0.00');
        $this->ok('POST', "/admin/orders/{$this->order->id}/reverse", $this->admin, ['remark' => '上游撤销']);
        $this->assertSame([['aftersale_refund', '30.00'], ['order_refund', '69.50']], $this->logs($this->order));
        $this->assertSame('199.50', $this->balance($this->merchant), '两次合计正好退一单的钱');
        $order = Order::find($this->order->id);
        $this->assertSame([Order::STATUS_FAILED, null, '30.00'], [$order->status, $order->profit, $order->after_sale_refund]);
        $after = AdminOperationLog::where('action', 'reverse_order')->where('target_id', $order->id)->first()->after_data;
        $this->assertSame('69.50', (is_array($after) ? $after : json_decode($after, true))['refund']);
        $this->refused(['amount' => '1', 'refunded' => '30.00'], '已失败不能再退');
    }

    public function testReverseAfterFullRefundWritesNoLog()
    {
        $this->scenario();
        $this->refund('99.50', '0.00');
        $this->ok('POST', "/admin/orders/{$this->order->id}/reverse", $this->admin, ['remark' => '上游撤销']);
        $this->assertSame([['aftersale_refund', '99.50']], $this->logs($this->order));
        $this->assertSame('199.50', $this->balance($this->merchant));

        // 再改回成功：没有可扣的
        $this->manualNotify('success');
        $this->assertSame([['aftersale_refund', '99.50']], $this->logs($this->order));
        $this->assertSame('199.50', $this->balance($this->merchant));
        $this->assertSame([Order::STATUS_SUCCESS, '-98.00'], [Order::find($this->order->id)->status, Order::find($this->order->id)->profit]);
    }

    public function testManualNotifyBackAndForth()
    {
        $this->scenario();
        $this->refund('30', '0.00');
        $this->manualNotify('failed');
        $this->assertSame('199.50', $this->balance($this->merchant));
        $this->manualNotify('success');
        $this->assertSame('130.00', $this->balance($this->merchant), '只重新扣剩下的');
        $this->assertSame('-28.50', Order::find($this->order->id)->profit, '99.50 - 30 - 98');
        $this->refund('10', '30.00');
        $this->manualNotify('failed');
        $this->assertSame('199.50', $this->balance($this->merchant));
        $this->assertSame([['aftersale_refund', '30.00'], ['order_refund', '69.50'], ['order_pay', '-69.50'], ['aftersale_refund', '10.00'], ['order_refund', '59.50']], $this->logs($this->order));
    }

    public function testUpstreamReversalThenManualResult()
    {
        foreach (['success', 'failed'] as $result) {
            $this->scenario();
            $this->refund('30', '0.00');
            $attempt = OrderAttempt::where('order_id', $this->order->id)->first();
            make(OrderProcessService::class)->applyResult($attempt->id, new RechargeResult(RechargeStatus::Failed, message: '已取消', abnormalIfSucceeded: true));
            $this->assertSame(Order::STATUS_ABNORMAL, Order::find($this->order->id)->status);
            $this->ok('POST', "/admin/orders/{$this->order->id}/" . ($result === 'success' ? 'success' : 'fail'), $this->admin, ['remark' => '核实']);
            $order = Order::find($this->order->id);
            $this->assertSame($result, $order->status);
            $this->assertSame($result === 'success' ? '-28.50' : null, $order->profit);
            $this->assertSame($result === 'success' ? '130.00' : '199.50', $this->balance($this->merchant));
        }
    }

    public function testUnrefundedOrderStillRefundsInFull()
    {
        $this->scenario();
        $this->ok('POST', "/admin/orders/{$this->order->id}/reverse", $this->admin, ['remark' => '上游撤销']);
        $this->assertSame([['order_refund', '99.50']], $this->logs($this->order));
        $this->assertSame('199.50', $this->balance($this->merchant));
    }

    public function testStatementAndStats()
    {
        $this->scenario();
        $day = '2020-02-03';
        $refundDay = '2020-02-10';
        Order::where('id', $this->order->id)->update(['created_at' => "{$day} 10:00:00"]);
        try {
            make(ProvinceStatsService::class)->compute($day);
            $this->assertSame('1.50', ProvinceDailyStat::where('stat_date', $day)->first()->profit);
            $this->refund('30', '0.00');
            MerchantBalanceLog::where('order_id', $this->order->id)->update(['created_at' => "{$refundDay} 12:00:00"]);

            $this->assertSame([$day], make(AfterSaleStatsService::class)->recompute($refundDay));
            $this->assertSame('-28.50', ProvinceDailyStat::where('stat_date', $day)->first()->profit, '下单那天的利润已扣减');
            $this->assertSame('-28.50', ProvinceProductDailyStat::where('stat_date', $day)->first()->profit);
            $this->assertSame([], make(AfterSaleStatsService::class)->recompute($day), '那天没有退款');

            // 退款那天没有下单也有对账单
            $this->assertSame(1, make(MerchantStatementService::class)->generate($refundDay));
            $statement = $this->ok('GET', "/merchant/statements/{$refundDay}", $this->merchantToken($this->merchant));
            $this->assertSame(['0.00', 0, '30.00', 1, '0.00'], [$statement['consumed_amount'], $statement['order_count'], $statement['refund_amount'], $statement['refund_count'], $statement['recharge_amount']]);
            $this->assertSame([['30.00', $this->order->order_no]], array_map(static fn ($r) => [$r['amount'], $r['order_no']], $statement['refunds']));
        } finally {
            ProvinceDailyStat::where('stat_date', $day)->delete();
            ProvinceProductDailyStat::where('stat_date', $day)->delete();
            MerchantDailyStatement::where('stat_date', $refundDay)->delete();
        }
    }

    /**
     * 余额 100 的商户，一笔扣款 99.50、成本 98 的成功订单，已发起售后。
     */
    private function scenario(): void
    {
        $this->merchant = $this->createMerchant('100.00');
        $this->order = $this->createOrder($this->merchant);
        OrderAttempt::create([
            'order_id' => $this->order->id, 'attempt_no' => $this->order->order_no . '01', 'supplier_id' => $this->createSupplier()->id, 'supplier_product_id' => 0,
            'cost_price' => '98.00', 'status' => OrderAttempt::STATUS_SUCCESS, 'submitted_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
        ]);
        $this->admin = $this->adminToken([...self::ALL, 'order.view', 'order.manage', 'order.reverse']);
        $this->id = $this->openAfterSale($this->merchantToken($this->merchant), $this->order)['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function refund(string $amount, string $refunded): array
    {
        return $this->ok('POST', "/admin/after-sales/{$this->id}/refund", $this->admin, ['amount' => $amount, 'refunded' => $refunded, 'remark' => '部分退款']);
    }

    private function refused(array $data, string $message): void
    {
        $this->rejected(422, 'POST', "/admin/after-sales/{$this->id}/refund", $this->admin, $data + ['remark' => 'x'], $message);
    }

    private function manualNotify(string $result): void
    {
        $this->ok('POST', "/admin/orders/{$this->order->id}/notify", $this->admin, ['result' => $result, 'remark' => '核对']);
    }
}
