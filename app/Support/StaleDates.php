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

namespace App\Support;

/**
 * 按天存的统计 / 对账单是否过期：记下的未出结果数和订单表里现在的对不上，说明那天有订单后来才出结果，要重算。
 * 省份统计、商品统计、商户对账单共用。
 */
final class StaleDates
{
    /**
     * @param array<string, int> $recorded 日期 => 统计里记的未出结果数（只有大于 0 的日子）
     * @param array<string, int> $actual 日期 => 订单表里现在还没出结果的数
     * @return list<string> 对不上的日期，从早到晚
     */
    public static function find(array $recorded, array $actual): array
    {
        $dates = array_keys(array_filter($recorded, static fn (int $count, string $date) => ($actual[$date] ?? 0) !== $count, ARRAY_FILTER_USE_BOTH));
        sort($dates);

        return $dates;
    }
}
