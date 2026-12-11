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

use App\Model\ProductDailyStat;
use Hyperf\Database\Model\Collection;

class ProductDailyStatDao extends AbstractDailyStatDao
{
    protected string $model = ProductDailyStat::class;

    /**
     * 一段日期内按「商品 + 运营商」汇总。
     *
     * @param list<int> $productIds
     * @return array<int, array<string, array{order_count: int, success_count: int, failed_count: int, total_duration: int}>> product_id => operator => 合计
     */
    public function rangeTotalsByOperator(array $productIds, string $from, string $to): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->newQuery()
            ->whereBetween('stat_date', [$from, $to])
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id', 'operator')
            ->selectRaw('product_id, operator, sum(order_count) as order_count, sum(success_count) as success_count, sum(failed_count) as failed_count, sum(total_duration) as total_duration')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->product_id][(string) $row->operator] = [
                'order_count' => (int) $row->order_count,
                'success_count' => (int) $row->success_count,
                'failed_count' => (int) $row->failed_count,
                'total_duration' => (int) $row->total_duration,
            ];
        }

        return $result;
    }

    /**
     * 每个商品某一天各运营商合起来的数字。
     *
     * @param list<int> $productIds
     * @return array<int, array{order_count: int, success_count: int, failed_count: int, total_duration: int}>
     */
    public function dayTotals(array $productIds, string $date): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->newQuery()
            ->where('stat_date', $date)
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->selectRaw('product_id, sum(order_count) as order_count, sum(success_count) as success_count, sum(failed_count) as failed_count, sum(total_duration) as total_duration')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->product_id] = [
                'order_count' => (int) $row->order_count,
                'success_count' => (int) $row->success_count,
                'failed_count' => (int) $row->failed_count,
                'total_duration' => (int) $row->total_duration,
            ];
        }

        return $result;
    }

    /**
     * 商品统计列表一页（新的日期在前），以及筛选条件下全部行的合计。
     *
     * @param array<string, mixed> $filters date_from（必填）/ date_to（Y-m-d）、product_id（int）、product_ids（list<int>，按关键字查到的商品）、operator
     * @return array{0: Collection<int, ProductDailyStat>, 1: int, 2: object{order_count: null|int|string, success_count: null|int|string, failed_count: null|int|string, unfinished_count: null|int|string, total_duration: null|int|string}} 这一页、总条数、合计
     */
    public function listFiltered(array $filters, int $page, int $perPage): array
    {
        $builder = $this->newQuery()->where('stat_date', '>=', $filters['date_from']);
        if (isset($filters['date_to'])) {
            $builder->where('stat_date', '<=', $filters['date_to']);
        }
        $this->whereEach($builder, $filters, ['product_id', 'operator']);
        if (isset($filters['product_ids'])) {
            $builder->whereIn('product_id', $filters['product_ids']);
        }
        $summary = (clone $builder)
            ->selectRaw('sum(order_count) as order_count, sum(success_count) as success_count, sum(failed_count) as failed_count, sum(unfinished_count) as unfinished_count, sum(total_duration) as total_duration')
            ->toBase()
            ->first();
        [$stats, $total] = $this->paginateQuery($builder->orderByDesc('stat_date')->orderBy('product_id')->orderBy('operator'), $page, $perPage);

        return [$stats, $total, $summary];
    }
}
