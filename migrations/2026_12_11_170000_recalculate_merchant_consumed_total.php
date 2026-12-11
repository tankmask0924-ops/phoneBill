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
use Hyperf\Database\Migrations\Migration;
use Hyperf\DbConnection\Db;

/*
 * 重算商户累计消费（merchants.consumed_total）。
 *
 * 以前每天结转时，还没出结果的单直接跳过、结转日期照样往后推，这些单后来成功了也不会再算进去，累计消费偏少。
 * 现在结转会等没出结果的单（MerchantConsumptionService::settle()），这里把已经结转过的按订单表重算一遍：
 * 结转日期退回到最近 31 天里最早一笔还没出结果的单的下单日期（和 settle() 一样），之前的成功订单售价重新合计。
 * 结果只看订单表，可以重跑。
 */
return new class extends Migration {
    /** 和 MerchantConsumptionService::HOLD_DAYS 一致 */
    private const HOLD_DAYS = 31;

    private const UNFINISHED = ['pending', 'processing', 'abnormal', 'timeout', 'held'];

    public function up(): void
    {
        $holdFrom = date('Y-m-d', strtotime('-' . self::HOLD_DAYS . ' days'));
        foreach (Db::table('merchants')->whereNotNull('consumed_until')->orderBy('id')->get(['id', 'consumed_until']) as $merchant) {
            $until = substr((string) $merchant->consumed_until, 0, 10);
            $earliest = Db::table('orders')
                ->where('merchant_id', $merchant->id)
                ->whereIn('status', self::UNFINISHED)
                ->where('created_at', '>=', "{$holdFrom} 00:00:00")
                ->where('created_at', '<', "{$until} 00:00:00")
                ->min('created_at');
            if ($earliest !== null) {
                $until = substr((string) $earliest, 0, 10);
            }
            $total = Db::table('orders')
                ->where('merchant_id', $merchant->id)
                ->where('status', 'success')
                ->where('created_at', '<', "{$until} 00:00:00")
                ->sum('sale_price');
            Db::table('merchants')
                ->where('id', $merchant->id)
                ->where('consumed_until', $merchant->consumed_until)
                ->update(['consumed_total' => bcadd((string) ($total ?? '0'), '0', 2), 'consumed_until' => $until]);
        }
    }

    public function down(): void
    {
        // 只是按订单表重算，不用回滚
    }
};
