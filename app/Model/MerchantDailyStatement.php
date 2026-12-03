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

namespace App\Model;

/**
 * 商户每日对账单，由 MerchantStatementService 每天凌晨生成前一天的，只在重算时整天替换。
 *
 * @property int $id
 * @property int $merchant_id
 * @property string $stat_date
 * @property string $consumed_amount 消耗金额：成功订单扣款合计
 * @property int $order_count
 * @property int $success_count
 * @property int $failed_count
 * @property string $recharge_amount 加款金额：当日加款合计
 * @property int $recharge_count
 * @property string $refund_amount 售后退款金额：当日入账的售后退款合计
 * @property int $refund_count
 * @property list<array<string, mixed>> $product_details
 * @property string $generated_at
 */
class MerchantDailyStatement extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'merchant_daily_statements';

    protected array $fillable = [
        'merchant_id',
        'stat_date',
        'consumed_amount',
        'order_count',
        'success_count',
        'failed_count',
        'recharge_amount',
        'recharge_count',
        'refund_amount',
        'refund_count',
        'product_details',
        'generated_at',
    ];

    protected array $casts = [
        'merchant_id' => 'integer',
        'order_count' => 'integer',
        'success_count' => 'integer',
        'failed_count' => 'integer',
        'recharge_count' => 'integer',
        'refund_count' => 'integer',
        'product_details' => 'array',
    ];
}
