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
 * 指定商户的公告发给了哪些商户。
 *
 * @property int $id
 * @property int $announcement_id
 * @property int $merchant_id
 */
class AnnouncementMerchant extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'announcement_merchants';

    protected array $fillable = [
        'announcement_id',
        'merchant_id',
    ];

    protected array $casts = [
        'announcement_id' => 'integer',
        'merchant_id' => 'integer',
    ];
}
