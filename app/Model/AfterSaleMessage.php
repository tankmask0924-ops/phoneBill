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
 * 售后单里的一条消息，只写不改。
 *
 * @property int $id
 * @property int $after_sale_id
 * @property string $type
 * @property string $sender_type
 * @property int $sender_id 商户账号 id 或管理员 id
 * @property null|string $content
 * @property null|list<string> $images COS 对象 key
 * @property null|string $amount 退款金额，只有 refund 有
 * @property null|int $balance_log_id 退款的资金流水，只有 refund 有
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AfterSaleMessage extends Model
{
    public const TYPE_MERCHANT = 'merchant';

    public const TYPE_ADMIN = 'admin';

    /** 内部备注，商户看不到 */
    public const TYPE_NOTE = 'note';

    public const TYPE_REFUND = 'refund';

    public const TYPE_CLOSE = 'close';

    public const SENDER_MERCHANT = 'merchant';

    public const SENDER_ADMIN = 'admin';

    protected ?string $table = 'after_sale_messages';

    protected array $fillable = [
        'after_sale_id',
        'type',
        'sender_type',
        'sender_id',
        'content',
        'images',
        'amount',
        'balance_log_id',
    ];

    protected array $casts = [
        'images' => 'array',
    ];
}
