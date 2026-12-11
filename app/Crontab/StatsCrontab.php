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

use App\Service\Product\ProductStatsService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Logger\LoggerFactory;
use Throwable;

/**
 * 每天 3 点汇总前一天的商品统计。订单最长 2 小时转异常，到 3 点前一天的单基本都有结果了。
 *
 * 再晚出结果的（超时单后来查到结果、人工处理了异常单等），统计里会一直留着「未出结果」：每小时看一次最近 RECHECK_DAYS 天，
 * 统计里未出结果的数量和订单表对不上的日子重算（ProductStatsService::staleDates()）。
 */
#[Crontab(rule: '0 * * * *', name: 'ProductDailyStats', memo: '3 点汇总前一天的商品成功率和耗时，每小时重算后来才出结果的日子', singleton: true, onOneServer: true, mutexExpires: 3600)]
class StatsCrontab
{
    /** 往回核对多少天 */
    private const RECHECK_DAYS = 92;

    public function __invoke(): void
    {
        $container = ApplicationContext::getContainer();
        $logger = $container->get(LoggerFactory::class)->get('crontab');
        $service = $container->get(ProductStatsService::class);
        $dates = [];
        if ((int) date('G') === 3) {
            $dates[] = date('Y-m-d', strtotime('-1 day'));
        }
        try {
            $stale = $service->staleDates(date('Y-m-d', strtotime('-' . self::RECHECK_DAYS . ' days')), date('Y-m-d', strtotime('-1 day')));
            if ($stale !== []) {
                $logger->info('[ProductDailyStats] 后来才出结果，重算：' . implode('、', $stale));
            }
            $dates = array_values(array_unique([...$dates, ...$stale]));
        } catch (Throwable $e) {
            $logger->error('[ProductDailyStats] 核对之前的日子出错：' . $e->getMessage());
        }
        foreach ($dates as $date) {
            try {
                $rows = $service->compute($date);
                $logger->info("[ProductDailyStats] {$date}: {$rows} 行");
            } catch (Throwable $e) {
                $logger->error("[ProductDailyStats] {$date} 出错：" . $e->getMessage());
            }
        }
    }
}
