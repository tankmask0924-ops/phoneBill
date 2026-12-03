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

namespace App\Service\AfterSale;

use App\Dao\MerchantBalanceLogDao;
use App\Dao\OrderDao;
use App\Service\AbstractService;
use App\Service\Product\ProvinceProductStatsService;
use App\Service\Product\ProvinceStatsService;
use Hyperf\Di\Annotation\Inject;

/**
 * 售后退款扣减了订单利润，但省份统计、省份商品统计（首页累计、经营统计用的）按下单日期早就算好了：
 * 找出某天有售后退款的订单都是哪些天下的，把那些天的统计重算一遍。
 */
class AfterSaleStatsService extends AbstractService
{
    #[Inject]
    protected MerchantBalanceLogDao $balanceLogDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected ProvinceStatsService $provinceStatsService;

    #[Inject]
    protected ProvinceProductStatsService $provinceProductStatsService;

    /**
     * @param string $date 退款日期 Y-m-d
     * @return list<string> 重算了哪些下单日期
     */
    public function recompute(string $date): array
    {
        $ids = $this->balanceLogDao->afterSaleRefundOrderIds("{$date} 00:00:00", date('Y-m-d 00:00:00', strtotime("{$date} +1 day")));
        $days = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $days = array_merge($days, $this->orderDao->createdDates($chunk));
        }
        $days = array_values(array_unique($days));
        sort($days);
        foreach ($days as $day) {
            $this->provinceStatsService->compute($day);
            $this->provinceProductStatsService->compute($day);
        }

        return $days;
    }
}
