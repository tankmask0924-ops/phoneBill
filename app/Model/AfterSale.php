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
 * 售后单，规则见 docs/project.md 4.8。订单、分类的字段是发起时的快照。
 *
 * @property int $id
 * @property int $merchant_id
 * @property int $merchant_user_id
 * @property int $order_id
 * @property null|int $open_order_id 没关闭时 = order_id，关闭后为空（唯一索引，一笔订单同时只能有一张没关闭的）
 * @property string $order_no
 * @property string $merchant_order_no
 * @property string $mobile
 * @property string $product_name
 * @property int $face_value
 * @property int $category_id
 * @property string $category_name
 * @property string $status
 * @property null|int $last_message_id 最后一条商户能看到的消息
 * @property null|int $last_merchant_message_id 商户发的最后一条消息
 * @property null|Carbon $last_message_at
 * @property null|Carbon $pending_since 从什么时候开始等平台处理
 * @property bool $merchant_unread
 * @property null|string $closed_by_type
 * @property null|int $closed_by
 * @property null|Carbon $closed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AfterSale extends Model
{
    /** 待处理：等平台回复 */
    public const STATUS_PENDING = 'pending';

    /** 已回复：等商户 */
    public const STATUS_REPLIED = 'replied';

    /** 已完成：双方不能再发消息，也不能再退款 */
    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_REPLIED, self::STATUS_CLOSED];

    protected ?string $table = 'after_sales';

    protected array $fillable = [
        'merchant_id',
        'merchant_user_id',
        'order_id',
        'open_order_id',
        'order_no',
        'merchant_order_no',
        'mobile',
        'product_name',
        'face_value',
        'category_id',
        'category_name',
        'status',
        'last_message_id',
        'last_merchant_message_id',
        'last_message_at',
        'pending_since',
        'merchant_unread',
        'closed_by_type',
        'closed_by',
        'closed_at',
    ];

    protected array $casts = [
        'face_value' => 'integer',
        'merchant_unread' => 'boolean',
        'last_message_at' => 'datetime',
        'pending_since' => 'datetime',
        'closed_at' => 'datetime',
    ];

    /**
     * 售后耗时（秒）：发起到完成；没完成的是到现在为止。
     */
    public function duration(): int
    {
        return $this->created_at === null ? 0 : max(0, ($this->closed_at ?? Carbon::now())->getTimestamp() - $this->created_at->getTimestamp());
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }
}
