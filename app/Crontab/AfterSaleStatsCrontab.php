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

use App\Service\AfterSale\AfterSaleStatsService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Logger\LoggerFactory;
use Throwable;

/**
 * 每天 3 点 40 分：昨天有售后退款的订单，重算它们下单那天的省份统计、省份商品统计（利润扣减了退款）。
 */
#[Crontab(rule: '40 3 * * *', name: 'AfterSaleStats', memo: '重算有售后退款的订单下单日期的统计', singleton: true, onOneServer: true, mutexExpires: 7200)]
class AfterSaleStatsCrontab
{
    public function __invoke(): void
    {
        $container = ApplicationContext::getContainer();
        $logger = $container->get(LoggerFactory::class)->get('crontab');
        $date = date('Y-m-d', strtotime('-1 day'));
        try {
            $days = $container->get(AfterSaleStatsService::class)->recompute($date);
            $logger->info("[AfterSaleStats] {$date} 的售后退款，重算：" . ($days === [] ? '无' : implode('、', $days)));
        } catch (Throwable $e) {
            $logger->error("[AfterSaleStats] {$date} 出错：" . $e->getMessage());
        }
    }
}
