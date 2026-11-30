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
        $result = [];
        $rows = $this->newQuery()
            ->where('type', MerchantBalanceLog::TYPE_RECHARGE)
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
     * 一个商户在 [$from, $to) 的加款流水，按时间先后。
     *
     * @return list<MerchantBalanceLog>
     */
    public function rechargesForMerchant(int $merchantId, string $from, string $to): array
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('type', MerchantBalanceLog::TYPE_RECHARGE)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->orderBy('id')
            ->get()->all();
    }
}
