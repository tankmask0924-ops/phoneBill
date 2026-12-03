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

namespace App\Service\AfterSale;

use App\Dao\AfterSaleDao;
use App\Dao\MerchantDao;
use App\Dao\OrderDao;
use App\Model\AdminUser;
use App\Model\AfterSale;
use App\Model\AfterSaleMessage;
use App\Model\MerchantBalanceLog;
use App\Model\Order;
use App\Service\AbstractService;
use App\Service\Merchant\MerchantBalanceService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 售后退款（docs/project.md 4.8）：只有管理员在售后单里手动退，没有任何自动退款。
 *
 * - 可以部分退、分几次退，累计不超过订单扣款；
 * - 订单仍是成功，不改状态、不通知商户，利润扣减退款额，资金流水记「售后退款」；
 * - 请求要带页面看到的已退金额，锁内比对不一致就拒绝：连点、两个人同时退只生效一次；
 * - 锁的顺序固定为 订单 → 售后单 → 商户；和订单改失败（OrderProcessService::fail() 等）靠订单行锁互斥，
 *   改失败时只退剩下的（Order::refundableAmount()），不会多退。
 */
class AfterSaleRefundService extends AbstractService
{
    #[Inject]
    protected AfterSaleDao $afterSaleDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected MerchantBalanceService $balanceService;

    #[Inject]
    protected AfterSaleService $afterSaleService;

    /**
     * @param string $amount 大于 0、两位小数
     * @param string $seenRefunded 页面看到的已退金额
     * @return array{before: array<string, mixed>, after: array<string, mixed>} 记操作日志用
     */
    public function refund(AfterSale $afterSale, AdminUser $operator, string $amount, string $seenRefunded, string $remark): array
    {
        if ($this->merchantDao->find($afterSale->merchant_id) === null) {
            throw new HttpException(422, '这笔订单的商户已删除，不能再操作');
        }

        return Db::transaction(function () use ($afterSale, $operator, $amount, $seenRefunded, $remark) {
            $order = $this->orderDao->lockForUpdate($afterSale->order_id);
            $s = $this->afterSaleDao->lockForUpdate($afterSale->id);
            if ($order === null || $s === null) {
                throw new HttpException(404, '订单或售后单不存在');
            }
            if ($s->isClosed()) {
                throw new HttpException(422, '售后单已完成，不能再退款');
            }
            if ($order->status !== Order::STATUS_SUCCESS) {
                throw new HttpException(422, '订单现在不是成功状态，不能售后退款');
            }
            $refunded = $order->after_sale_refund;
            if (bccomp($seenRefunded, $refunded, 2) !== 0) {
                throw new HttpException(422, '已有新的退款，请刷新后再操作');
            }
            $remaining = $order->refundableAmount();
            if (bccomp($amount, $remaining, 2) > 0) {
                throw new HttpException(422, "最多还能退 {$remaining} 元");
            }

            $total = bcadd($refunded, $amount, 2);
            $profit = $order->profit === null ? null : bcsub($order->profit, $amount, 2);
            $this->orderDao->addAfterSaleRefund($order->id, $total, $profit);
            $log = $this->balanceService->change($order->merchant_id, MerchantBalanceLog::TYPE_AFTER_SALE_REFUND, $amount, $order->id, "售后单 #{$s->id}：{$remark}", $operator->id);
            $message = $this->afterSaleService->write($s->id, AfterSaleMessage::TYPE_REFUND, AfterSaleMessage::SENDER_ADMIN, $operator->id, $remark, [], ['amount' => $amount, 'balance_log_id' => $log->id]);
            $this->afterSaleDao->update($s->id, ['last_message_id' => $message->id, 'last_message_at' => date('Y-m-d H:i:s'), 'merchant_unread' => true]);

            return [
                'before' => ['order_no' => $order->order_no, 'after_sale_refund' => $refunded, 'profit' => $order->profit],
                'after' => ['order_no' => $order->order_no, 'amount' => $amount, 'after_sale_refund' => $total, 'profit' => $profit, 'remark' => $remark, 'balance_log_id' => $log->id],
            ];
        });
    }
}
