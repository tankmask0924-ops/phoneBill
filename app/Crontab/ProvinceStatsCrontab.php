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

namespace App\Crontab;

use App\Service\Product\ProvinceProductStatsService;
use App\Service\Product\ProvinceStatsService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * 每小时整点重算当天的省份统计和省份商品统计。0～3 点顺带重算前一天：订单最长 2 小时转异常，到 3 点前一天的单基本都有结果了。
 *
 * 再晚出结果的（超时单后来查到结果、人工处理了异常单等），统计里会一直留着「未出结果」：3 点那次再看最近 RECHECK_DAYS 天，
 * 统计里未出结果的数量和订单表对不上的日子一起重算（ProvinceStatsService::staleDates()）。
 */
#[Crontab(rule: '0 * * * *', name: 'ProvinceDailyStats', memo: '重算当天按省份、供应商 / 商品的订单统计', singleton: true, onOneServer: true, mutexExpires: 1800)]
class ProvinceStatsCrontab
{
    /** 往回核对多少天：再早的单后来才出结果的很少，要补用手动重算命令 */
    private const RECHECK_DAYS = 7;

    public function __invoke(): void
    {
        $container = ApplicationContext::getContainer();
        $logger = $container->get(LoggerFactory::class)->get('crontab');
        $dates = [date('Y-m-d')];
        if ((int) date('G') <= 3) {
            array_unshift($dates, date('Y-m-d', strtotime('-1 day')));
        }
        foreach ($dates as $date) {
            $this->compute($date, $logger);
        }
        if ((int) date('G') !== 3) {
            return;
        }

        try {
            $stale = $container->get(ProvinceStatsService::class)->staleDates(
                date('Y-m-d', strtotime('-' . self::RECHECK_DAYS . ' days')),
                date('Y-m-d', strtotime($dates[0] . ' -1 day')),
            );
        } catch (Throwable $e) {
            $logger->error('[ProvinceDailyStats] 核对之前的日子出错：' . $e->getMessage());

            return;
        }
        if ($stale !== []) {
            $logger->info('[ProvinceDailyStats] 后来才出结果，重算：' . implode('、', $stale));
        }
        foreach ($stale as $date) {
            $this->compute($date, $logger);
        }
    }

    private function compute(string $date, LoggerInterface $logger): void
    {
        $container = ApplicationContext::getContainer();
        try {
            $rows = $container->get(ProvinceStatsService::class)->compute($date);
            $logger->info("[ProvinceDailyStats] {$date}: {$rows} 行");
        } catch (Throwable $e) {
            $logger->error("[ProvinceDailyStats] {$date} 出错：" . $e->getMessage());
        }
        try {
            $rows = $container->get(ProvinceProductStatsService::class)->compute($date);
            $logger->info("[ProvinceProductDailyStats] {$date}: {$rows} 行");
        } catch (Throwable $e) {
            $logger->error("[ProvinceProductDailyStats] {$date} 出错：" . $e->getMessage());
        }
    }
}
