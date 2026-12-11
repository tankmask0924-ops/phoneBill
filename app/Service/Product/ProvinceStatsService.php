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

namespace App\Service\Product;

use App\Dao\CityDailyStatDao;
use App\Dao\OrderDao;
use App\Dao\ProvinceDailyStatDao;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;

/**
 * 省份统计：按「省份 + 运营商 + 最终供应商」汇总某天下单的订单，存进 province_daily_stats，每天一份。
 *
 * - 订单按下单时间归到当天，口径和 ProductStatsService 一样：成功率 = 成功 / (成功 + 失败)，没出结果的单单独计数；
 * - 换过供应商的订单只算在最终供应商上：成功的算成交的那家，失败、没出结果的算最后一次提交的那家；
 * - 成功金额是成功订单的售价（扣商户的钱）合计，利润 = 售价 - 成本；
 * - 同时按「省份 + 市 + 运营商」汇总一份存进 city_daily_stats（订单上的市，见 App\Enum\City），省份统计里展开看各市。
 *
 * 每小时由 ProvinceStatsCrontab 重算当天；凌晨几点再补算前一天，把晚上下的单的结果算进去；之前的日子后来才出结果的，
 * 由 staleDates() 找出来一起重算。也可以用 stats:province-daily 重算。
 */
class ProvinceStatsService extends AbstractService
{
    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected ProvinceDailyStatDao $statDao;

    #[Inject]
    protected CityDailyStatDao $cityStatDao;

    /**
     * 重算某一天，覆盖之前的结果。
     *
     * @return int 写了多少行（省份 × 运营商 × 供应商）
     */
    public function compute(string $date): int
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($this->orderDao->provinceSupplierTotals("{$date} 00:00:00", "{$date} 23:59:59") as $group) {
            $rows[] = $group + [
                'stat_date' => $date,
                'unfinished_count' => $group['order_count'] - $group['success_count'] - $group['failed_count'],
                'computed_at' => $now,
            ];
        }
        $this->statDao->replaceDay($date, $rows);

        $cityRows = [];
        foreach ($this->orderDao->provinceCityTotals("{$date} 00:00:00", "{$date} 23:59:59") as $group) {
            $cityRows[] = $group + [
                'stat_date' => $date,
                'unfinished_count' => $group['order_count'] - $group['success_count'] - $group['failed_count'],
                'computed_at' => $now,
            ];
        }
        $this->cityStatDao->replaceDay($date, $cityRows);

        return count($rows);
    }

    /**
     * 统计过期的日子：统计时有没出结果的订单，现在订单表里没出结果的数量对不上（后来查单出了结果、人工处理了异常单等）。
     *
     * @return list<string> 要重算的日期，从早到晚
     */
    public function staleDates(string $from, string $to): array
    {
        $actual = $this->orderDao->unfinishedCountByDate("{$from} 00:00:00", "{$to} 23:59:59");
        $stale = [];
        foreach ($this->statDao->unfinishedByDate($from, $to) as $date => $unfinished) {
            if (($actual[$date] ?? 0) !== $unfinished) {
                $stale[] = $date;
            }
        }
        sort($stale);

        return $stale;
    }
}
