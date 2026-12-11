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

use App\Support\DateParam;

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
     * 请求里的 created_from / created_to 转成 Dao 筛选用的时间（Y-m-d H:i:s），没有的不带。
     *
     * @param array<string, mixed> $query
     * @param bool $exactSearch 是否按单号、手机号等精确条件查找（这时不加默认范围）
     * @param null|int $defaultDays 默认查最近几天（含今天，1 = 当天），不传是 7 天
     * @return array{created_from?: string, created_to?: string}
     */
    private function dateRangeFilters(array $query, bool $exactSearch = false, ?int $defaultDays = null): array
    {
        $from = DateParam::parse($query['created_from'] ?? null);
        $to = DateParam::parse($query['created_to'] ?? null);
        if ($from === null && ! $exactSearch) {
            $from = date('Y-m-d', strtotime('-' . (($defaultDays ?? $this->defaultRecentDays) - 1) . ' days'));
        }
        $filters = [];
        if ($from !== null) {
            $filters['created_from'] = $from . ' 00:00:00';
        }
        if ($to !== null) {
            $filters['created_to'] = $to . ' 23:59:59';
        }

        return $filters;
    }
}
