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

namespace App\Dao;

use App\Model\MerchantBalanceLog;
use Hyperf\Database\Model\Collection;

class MerchantBalanceLogDao extends AbstractDao
{
    protected string $model = MerchantBalanceLog::class;

    /**
     * [$from, $to) 每个商户的加款合计和笔数（商户对账单用）。
     *
     * @return array<int, array{amount: string, count: int}> 商户 id =>
     */
    public function rechargeTotals(string $from, string $to): array
    {
        return $this->totalsOf(MerchantBalanceLog::TYPE_RECHARGE, $from, $to);
    }

    /**
     * [$from, $to) 每个商户的售后退款合计和笔数（商户对账单用）。
     *
     * @return array<int, array{amount: string, count: int}> 商户 id =>
     */
    public function afterSaleRefundTotals(string $from, string $to): array
    {
        return $this->totalsOf(MerchantBalanceLog::TYPE_AFTER_SALE_REFUND, $from, $to);
    }

    /**
     * [$from, $to) 有售后退款的订单 id（去重）。
     *
     * @return list<int>
     */
    public function afterSaleRefundOrderIds(string $from, string $to): array
    {
        return $this->newQuery()
            ->where('type', MerchantBalanceLog::TYPE_AFTER_SALE_REFUND)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->whereNotNull('order_id')
            ->distinct()->pluck('order_id')->all();
    }

    /**
     * 一个商户在 [$from, $to) 的加款流水，按时间先后。
     *
     * @return list<MerchantBalanceLog>
     */
    public function rechargesForMerchant(int $merchantId, string $from, string $to): array
    {
        return $this->logsOf(MerchantBalanceLog::TYPE_RECHARGE, $merchantId, $from, $to);
    }

    /**
     * 一个商户在 [$from, $to) 的售后退款流水，按时间先后。
     *
     * @return list<MerchantBalanceLog>
     */
    public function afterSaleRefundsForMerchant(int $merchantId, string $from, string $to): array
    {
        return $this->logsOf(MerchantBalanceLog::TYPE_AFTER_SALE_REFUND, $merchantId, $from, $to);
    }

    /**
     * 一笔订单的资金流水（扣款、退款等），按先后；传了商户 id 时只看这个商户的。
     *
     * @return Collection<int, MerchantBalanceLog>
     */
    public function forOrder(int $orderId, ?int $merchantId = null): Collection
    {
        return $this->newQuery()
            ->when($merchantId !== null, static fn ($q) => $q->where('merchant_id', $merchantId))
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<int, array{amount: string, count: int}> 商户 id =>
     */
    private function totalsOf(string $type, string $from, string $to): array
    {
        $result = [];
        $rows = $this->newQuery()
            ->where('type', $type)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->groupBy('merchant_id')
            ->selectRaw('merchant_id, sum(amount) as amount, count(*) as cnt')
            ->toBase()->get();
        foreach ($rows as $row) {
            $result[(int) $row->merchant_id] = ['amount' => bcadd((string) $row->amount, '0', 2), 'count' => (int) $row->cnt];
        }

        return $result;
    }

    /**
     * @return list<MerchantBalanceLog>
     */
    private function logsOf(string $type, int $merchantId, string $from, string $to): array
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('type', $type)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->orderBy('id')
            ->get()->all();
    }
}
