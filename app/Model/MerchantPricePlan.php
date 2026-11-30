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

use Carbon\Carbon;

/**
 * 商户定时调价计划：到 effective_at 后由 MerchantPricePlanCrontab 执行，调价项在 merchant_price_plan_items。
 *
 * @property int $id
 * @property int $merchant_id
 * @property Carbon $effective_at
 * @property string $status
 * @property null|string $remark
 * @property int $admin_user_id
 * @property null|Carbon $applied_at
 * @property null|int $cancelled_by
 * @property null|Carbon $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MerchantPricePlan extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_CANCELLED = 'cancelled';

    protected ?string $table = 'merchant_price_plans';

    protected array $fillable = [
        'merchant_id',
        'effective_at',
        'status',
        'remark',
        'admin_user_id',
        'applied_at',
        'cancelled_by',
        'cancelled_at',
    ];

    protected array $casts = [
        'merchant_id' => 'integer',
        'admin_user_id' => 'integer',
        'cancelled_by' => 'integer',
        'effective_at' => 'datetime',
        'applied_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];
}
