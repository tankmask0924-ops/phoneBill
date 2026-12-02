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
 * 每一次撤单请求的记录（含发给上游的请求和返回），只写不改。规则见 OrderCancelService。
 *
 * @property int $id
 * @property int $order_id
 * @property null|int $attempt_id 撤的是哪次提交；没提交出去的单本地撤单时为空
 * @property string $source api 开放接口 / merchant 商户后台 / admin 管理后台
 * @property null|int $operator_id 商户后台为商户账号 id，管理后台为管理员 id
 * @property null|string $reason
 * @property string $status accepted / rejected / unclear / local
 * @property null|string $message
 * @property null|string $request
 * @property null|string $response
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class OrderCancel extends Model
{
    public const SOURCE_API = 'api';

    public const SOURCE_MERCHANT = 'merchant';

    public const SOURCE_ADMIN = 'admin';

    /** 上游受理了撤单（不代表撤成功，结果以回调 / 查单为准） */
    public const STATUS_ACCEPTED = 'accepted';

    /** 被拒绝：上游明确不撤，或者通道不支持撤单 */
    public const STATUS_REJECTED = 'rejected';

    /** 调上游撤单没拿到明确答复（连不上、超时、返回看不懂），按已申请处理 */
    public const STATUS_UNCLEAR = 'unclear';

    /** 还没提交给供应商，本地直接失败退款 */
    public const STATUS_LOCAL = 'local';

    protected ?string $table = 'order_cancels';

    protected array $fillable = [
        'order_id',
        'attempt_id',
        'source',
        'operator_id',
        'reason',
        'status',
        'message',
        'request',
        'response',
    ];
}
