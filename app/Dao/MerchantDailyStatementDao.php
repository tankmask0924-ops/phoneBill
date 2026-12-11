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
use Hyperf\DbConnection\Db;

class MerchantDailyStatementDao extends AbstractDao
{
    protected string $model = MerchantDailyStatement::class;

    /**
     * 一段日期内，每天生成对账单时还没出结果的订单数（只列大于 0 的日子），和订单表对比找出过期的日子。
     *
     * @return array<string, int> 日期 => 未出结果数
     */
    public function unfinishedByDate(string $from, string $to): array
    {
        return $this->newQuery()
            ->whereBetween('stat_date', [$from, $to])
            ->selectRaw('stat_date, sum(order_count - success_count - failed_count) as unfinished_count')
            ->groupBy('stat_date')
            ->havingRaw('sum(order_count - success_count - failed_count) > 0')
            ->toBase()
            ->get()
            ->mapWithKeys(static fn ($row) => [(string) $row->stat_date => (int) $row->unfinished_count])
            ->all();
    }

    /**
     * 整天替换：重算时先删后插，那天已经没有数据的商户不留旧对账单。
     *
     * @param list<array<string, mixed>> $rows product_details 已经是 JSON 字符串
     */
    public function replaceDay(string $date, array $rows): void
    {
        Db::transaction(function () use ($date, $rows) {
            $this->newQuery()->where('stat_date', $date)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->newQuery()->insert($chunk);
            }
        });
    }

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
