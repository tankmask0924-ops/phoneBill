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

use App\Model\ProvinceDailyStat;
use Hyperf\Database\Model\Collection;
use Hyperf\DbConnection\Db;

class ProvinceDailyStatDao extends AbstractDao
{
    protected string $model = ProvinceDailyStat::class;

    /**
     * 整天替换：重算时先删后插，避免留下已经不存在的组合。
     *
     * @param list<array<string, mixed>> $rows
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
     * 一段日期内，每天统计时还没出结果的订单数（只列大于 0 的日子）。
     *
     * @return array<string, int> 日期 => 未出结果数
     */
    public function unfinishedByDate(string $from, string $to): array
    {
        return $this->newQuery()
            ->whereBetween('stat_date', [$from, $to])
            ->selectRaw('stat_date, sum(unfinished_count) as unfinished_count')
            ->groupBy('stat_date')
            ->havingRaw('sum(unfinished_count) > 0')
            ->toBase()
            ->get()
            ->mapWithKeys(static fn ($row) => [(string) $row->stat_date => (int) $row->unfinished_count])
            ->all();
    }

    /**
     * 某一天的全部行，可按运营商筛。
     *
     * @return Collection<int, ProvinceDailyStat>
     */
    public function forDay(string $date, ?string $operator = null): Collection
    {
        return $this->newQuery()
            ->where('stat_date', $date)
            ->when($operator !== null, static fn ($q) => $q->where('operator', $operator))
            ->get();
    }

    /**
     * 一段日期内的合计，可按运营商筛；$groupBy 为 null 时只有一行总计，否则每组一行、带上 $groupBy 这一列。
     *
     * @return list<object{order_count: int|string, success_count: int|string, failed_count: int|string, unfinished_count: int|string, success_amount: string, profit: string, computed_at: null|string}>
     */
    public function totalsBetween(string $from, string $to, ?string $operator, ?string $groupBy = null): array
    {
        return $this->newQuery()
            ->whereBetween('stat_date', [$from, $to])
            ->when($operator !== null, static fn ($q) => $q->where('operator', $operator))
            ->when($groupBy !== null, static fn ($q) => $q->addSelect($groupBy)->groupBy($groupBy))
            ->selectRaw(
                'sum(order_count) as order_count, sum(success_count) as success_count, sum(failed_count) as failed_count,
                sum(unfinished_count) as unfinished_count, sum(success_amount) as success_amount, sum(profit) as profit, max(computed_at) as computed_at'
            )
            ->toBase()
            ->get()
            ->all();
    }

    /**
     * $date 之前（不含）所有日子的合计，首页累计用。
     *
     * @return array{order_count: int, success_amount: string, profit: string}
     */
    public function totalsBefore(string $date): array
    {
        $row = $this->newQuery()
            ->where('stat_date', '<', $date)
            ->selectRaw('coalesce(sum(order_count), 0) as order_count, coalesce(sum(success_amount), 0) as success_amount, coalesce(sum(profit), 0) as profit')
            ->toBase()
            ->first();

        return [
            'order_count' => (int) $row->order_count,
            'success_amount' => bcadd((string) $row->success_amount, '0', 2),
            'profit' => bcadd((string) $row->profit, '0', 2),
        ];
    }
}
