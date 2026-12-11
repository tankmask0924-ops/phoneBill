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

use App\Model\MerchantDailyStatement;

class MerchantDailyStatementDao extends AbstractDailyStatDao
{
    protected string $model = MerchantDailyStatement::class;

    /** 对账单没有 unfinished_count 列 */
    protected string $unfinishedSql = 'order_count - success_count - failed_count';

    /**
     * 一个商户在日期范围内的对账单，日期倒序。
     *
     * @return array{data: list<MerchantDailyStatement>, total: int}
     */
    public function pageForMerchant(int $merchantId, string $from, string $to, int $page, int $perPage): array
    {
        $builder = $this->newQuery()->where('merchant_id', $merchantId)->whereBetween('stat_date', [$from, $to]);
        $total = (clone $builder)->count();

        return [
            'data' => $builder->orderByDesc('stat_date')->forPage($page, $perPage)->get()->all(),
            'total' => $total,
        ];
    }

    public function findForMerchant(int $merchantId, string $date): ?MerchantDailyStatement
    {
        /* @var null|MerchantDailyStatement */
        return $this->newQuery()->where('merchant_id', $merchantId)->where('stat_date', $date)->first();
    }
}
