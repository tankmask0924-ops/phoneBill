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

namespace App\Service;

use Hyperf\Database\Model\Builder;

/**
 * 订单、流水这类大表的列表按 created_at 筛日期范围（created_from / created_to，格式 Y-m-d）。
 *
 * 没传开始日期、又不是按单号 / 手机号精确查找时，默认只查最近 7 天（管理端订单列表默认只查当天）：
 * 表每天几十万行，不限时间的分页和计数会越来越慢。
 */
trait FiltersByDateRange
{
    private int $defaultRecentDays = 7;

    /**
     * @param array<string, mixed> $query
     * @param bool $exactSearch 是否按单号、手机号等精确条件查找（这时不加默认范围）
     * @param null|int $defaultDays 默认查最近几天（含今天，1 = 当天），不传是 7 天
     * @param string $column 按哪个时间字段筛
     */
    private function applyDateRange(Builder $builder, array $query, bool $exactSearch = false, ?int $defaultDays = null, string $column = 'created_at'): void
    {
        $from = $this->dateParam($query['created_from'] ?? null);
        $to = $this->dateParam($query['created_to'] ?? null);
        if ($from === null && ! $exactSearch) {
            $from = date('Y-m-d', strtotime('-' . (($defaultDays ?? $this->defaultRecentDays) - 1) . ' days'));
        }
        if ($from !== null) {
            $builder->where($column, '>=', $from . ' 00:00:00');
        }
        if ($to !== null) {
            $builder->where($column, '<=', $to . ' 23:59:59');
        }
    }

    private function dateParam(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
