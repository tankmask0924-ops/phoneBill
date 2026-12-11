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

namespace App\Dao\Concerns;

use Hyperf\Database\Model\Builder;
use Hyperf\Database\Query\Builder as QueryBuilder;

/**
 * 列表筛选里几个 Dao 共用的条件。筛选值由 Service 从请求里解析好（见 App\Service\FiltersByDateRange、FiltersByMobiles）。
 */
trait FiltersLists
{
    /**
     * created_from / created_to（Y-m-d H:i:s）筛 $column。
     *
     * @param array{created_from?: string, created_to?: string} $filters
     */
    private function whereCreatedBetween(Builder|QueryBuilder $builder, array $filters, string $column = 'created_at'): void
    {
        if (isset($filters['created_from'])) {
            $builder->where($column, '>=', $filters['created_from']);
        }
        if (isset($filters['created_to'])) {
            $builder->where($column, '<=', $filters['created_to']);
        }
    }

    /**
     * 按手机号筛：null 不筛；空数组（填了但没有一个像手机号）查不到。
     *
     * @param null|list<string> $mobiles
     */
    private function whereMobiles(Builder|QueryBuilder $builder, ?array $mobiles, string $column = 'mobile'): void
    {
        if ($mobiles === null) {
            return;
        }
        match (count($mobiles)) {
            0 => $builder->whereRaw('1 = 0'),
            1 => $builder->where($column, $mobiles[0]),
            default => $builder->whereIn($column, $mobiles),
        };
    }
}
