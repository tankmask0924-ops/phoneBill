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

use Hyperf\DbConnection\Db;

/**
 * 按天存的统计 / 对账单（每天一份，有 stat_date 列）：省份、城市、省份商品、商品统计和商户对账单。
 */
abstract class AbstractDailyStatDao extends AbstractDao
{
    /** 一行里「未出结果」的订单数怎么算（SQL 表达式），没有 unfinished_count 列的表覆盖它 */
    protected string $unfinishedSql = 'unfinished_count';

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
     * 一段日期内，每天统计时还没出结果的订单数（只列大于 0 的日子），和订单表对比找出过期的日子（见 App\Support\StaleDates）。
     *
     * @return array<string, int> 日期 => 未出结果数
     */
    public function unfinishedByDate(string $from, string $to): array
    {
        return $this->newQuery()
            ->whereBetween('stat_date', [$from, $to])
            ->selectRaw("stat_date, sum({$this->unfinishedSql}) as unfinished_count")
            ->groupBy('stat_date')
            ->havingRaw("sum({$this->unfinishedSql}) > 0")
            ->toBase()
            ->get()
            ->mapWithKeys(static fn ($row) => [(string) $row->stat_date => (int) $row->unfinished_count])
            ->all();
    }
}
