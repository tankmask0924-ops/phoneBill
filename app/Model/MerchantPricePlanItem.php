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
 * 定时调价计划里的一项：某个商品、某个运营商调到多少。执行后记下原价和结果。
 *
 * @property int $id
 * @property int $plan_id
 * @property int $product_id
 * @property string $operator
 * @property string $price
 * @property null|string $old_price
 * @property null|string $result
 * @property null|string $result_message
 */
class MerchantPricePlanItem extends Model
{
    public const RESULT_APPLIED = 'applied';

    public const RESULT_SKIPPED = 'skipped';

    public bool $timestamps = false;

    protected ?string $table = 'merchant_price_plan_items';

    protected array $fillable = [
        'plan_id',
        'product_id',
        'operator',
        'price',
        'old_price',
        'result',
        'result_message',
    ];

    protected array $casts = [
        'plan_id' => 'integer',
        'product_id' => 'integer',
    ];
}
