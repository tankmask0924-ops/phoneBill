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
 *
 * 再晚出结果的（超时单后来查到结果、人工处理了异常单等），对账单里会一直少算：每小时看一次最近 RECHECK_DAYS 天，
 * 对账单里未出结果的数量和订单表对不上的日子重新生成（MerchantStatementService::staleDates()）。
 */
#[Crontab(rule: '20 * * * *', name: 'MerchantStatement', memo: '3 点 20 分生成前一天的商户对账单，每小时重新生成后来才出结果的日子', singleton: true, onOneServer: true, mutexExpires: 3600)]
class MerchantStatementCrontab
{
    /** 往回核对多少天（商户后台对账单默认看最近 31 天） */
    private const RECHECK_DAYS = 31;

    public function __invoke(): void
    {
        $container = ApplicationContext::getContainer();
        $logger = $container->get(LoggerFactory::class)->get('crontab');
        $service = $container->get(MerchantStatementService::class);
        $dates = [];
        if ((int) date('G') === 3) {
            $dates[] = date('Y-m-d', strtotime('-1 day'));
        }
        try {
            $stale = $service->staleDates(date('Y-m-d', strtotime('-' . self::RECHECK_DAYS . ' days')), date('Y-m-d', strtotime('-1 day')));
            if ($stale !== []) {
                $logger->info('[MerchantStatement] 后来才出结果，重新生成：' . implode('、', $stale));
            }
            $dates = array_values(array_unique([...$dates, ...$stale]));
        } catch (Throwable $e) {
            $logger->error('[MerchantStatement] 核对之前的日子出错：' . $e->getMessage());
        }
        foreach ($dates as $date) {
            try {
                $count = $service->generate($date);
                $logger->info("[MerchantStatement] {$date}: {$count} 个商户");
            } catch (Throwable $e) {
                $logger->error("[MerchantStatement] {$date} 出错：" . $e->getMessage());
            }
        }
    }
}
