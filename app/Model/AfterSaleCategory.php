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
use Hyperf\Database\Model\SoftDeletes;

/**
 * 售后分类，管理后台维护，商户发起售后时选。
 *
 * @property int $id
 * @property string $name
 * @property null|string $tip 提示语，商户发起售后时显示
 * @property int $sort
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property null|Carbon $deleted_at
 */
class AfterSaleCategory extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    protected ?string $table = 'after_sale_categories';

    protected array $fillable = [
        'name',
        'tip',
        'sort',
        'status',
    ];

    protected array $casts = [
        'sort' => 'integer',
    ];
}
