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
 * 商户调价记录，只写不改。商户后台的价格走势图从这里画。
 *
 * @property int $id
 * @property int $merchant_id
 * @property int $product_id
 * @property string $operator
 * @property null|string $old_price
 * @property null|string $new_price 价格被清掉时为空
 * @property string $source
 * @property null|int $plan_id
 * @property null|int $admin_user_id
 * @property Carbon $created_at
 */
class MerchantPriceLog extends Model
{
    public const SOURCE_INITIAL = 'initial';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_SCHEDULE = 'schedule';

    public bool $timestamps = false;

    protected ?string $table = 'merchant_price_logs';

    protected array $fillable = [
        'merchant_id',
        'product_id',
        'operator',
        'old_price',
        'new_price',
        'source',
        'plan_id',
        'admin_user_id',
        'created_at',
    ];

    protected array $casts = [
        'merchant_id' => 'integer',
        'product_id' => 'integer',
        'plan_id' => 'integer',
        'admin_user_id' => 'integer',
    ];

    protected array $dates = [
        'created_at',
    ];
}
