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
 * 商户公告：发给全部商户（含以后新建的）或指定商户（announcement_merchants），商户后台弹窗，已读记在 announcement_reads。
 *
 * @property int $id
 * @property string $title
 * @property string $content
 * @property string $audience
 * @property string $status
 * @property int $version 重新提醒时加 1
 * @property int $admin_user_id
 * @property null|Carbon $published_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property null|Carbon $deleted_at
 */
class Announcement extends Model
{
    use SoftDeletes;

    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_SELECTED = 'selected';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_OFFLINE = 'offline';

    protected ?string $table = 'announcements';

    protected array $fillable = [
        'title',
        'content',
        'audience',
        'status',
        'version',
        'admin_user_id',
        'published_at',
    ];

    protected array $casts = [
        'version' => 'integer',
        'admin_user_id' => 'integer',
        'published_at' => 'datetime',
    ];
}
