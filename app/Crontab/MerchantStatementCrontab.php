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

use App\Service\Merchant\MerchantStatementService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Logger\LoggerFactory;
use Throwable;

/**
 * 每天 3 点 20 分生成前一天的商户对账单。和商品统计一样等到 3 点后，前一天的单基本都有结果了。
 */
#[Crontab(rule: '20 3 * * *', name: 'MerchantStatement', memo: '生成前一天的商户对账单', singleton: true, onOneServer: true, mutexExpires: 3600)]
class MerchantStatementCrontab
{
    public function __invoke(): void
    {
        $container = ApplicationContext::getContainer();
        $logger = $container->get(LoggerFactory::class)->get('crontab');
        $date = date('Y-m-d', strtotime('-1 day'));
        try {
            $count = $container->get(MerchantStatementService::class)->generate($date);
            $logger->info("[MerchantStatement] {$date}: {$count} 个商户");
        } catch (Throwable $e) {
            $logger->error("[MerchantStatement] {$date} 出错：" . $e->getMessage());
        }
    }
}
