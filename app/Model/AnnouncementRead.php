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
 * 商户后台账号读过公告的记录，version 比公告的小就算没读（重新提醒）。
 *
 * @property int $id
 * @property int $announcement_id
 * @property int $merchant_id
 * @property int $merchant_user_id
 * @property int $version
 * @property Carbon $read_at
 */
class AnnouncementRead extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'announcement_reads';

    protected array $fillable = [
        'announcement_id',
        'merchant_id',
        'merchant_user_id',
        'version',
        'read_at',
    ];

    protected array $casts = [
        'announcement_id' => 'integer',
        'merchant_id' => 'integer',
        'merchant_user_id' => 'integer',
        'version' => 'integer',
        'read_at' => 'datetime',
    ];
}
