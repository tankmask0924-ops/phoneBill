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

use App\Service\Merchant\MerchantPricePlanService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Logger\LoggerFactory;
use Throwable;

/**
 * 每分钟执行到点的商户定时调价。
 */
#[Crontab(rule: '* * * * *', name: 'MerchantPricePlan', memo: '执行到点的商户定时调价', singleton: true, onOneServer: true, mutexExpires: 300)]
class MerchantPricePlanCrontab
{
    public function __invoke(): void
    {
        $container = ApplicationContext::getContainer();
        $logger = $container->get(LoggerFactory::class)->get('crontab');
        try {
            $count = $container->get(MerchantPricePlanService::class)->applyDue();
            if ($count > 0) {
                $logger->info("[MerchantPricePlan] 执行了 {$count} 个调价计划");
            }
        } catch (Throwable $e) {
            $logger->error('[MerchantPricePlan] 出错：' . $e->getMessage());
        }
    }
}
