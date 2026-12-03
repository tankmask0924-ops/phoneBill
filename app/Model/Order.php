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
 * 充值订单，状态流转见 docs/project.md 3.3。状态变更一律带条件更新（见 OrderDao::transition()）。
 *
 * @property int $id
 * @property string $order_no
 * @property int $merchant_id
 * @property string $merchant_order_no
 * @property string $source 下单来源：api 开放接口 / batch 商户后台批量下单
 * @property null|string $batch_no 批量下单的批次号，其他来源为空
 * @property int $product_id
 * @property string $product_code
 * @property string $product_name
 * @property string $mobile
 * @property string $operator
 * @property string $province
 * @property null|string $city 号码归属的市（统一写法，见 App\Enum\City）
 * @property int $face_value
 * @property string $sale_price
 * @property null|string $cost_price
 * @property null|string $profit 利润 = 扣款 - 成本 - 售后退款，成功时写入，失败（含冲正）为空
 * @property string $after_sale_refund 累计售后退款金额，只增不减（管理员在售后单里退，订单仍是成功）
 * @property null|int $supplier_id
 * @property null|int $supplier_product_id
 * @property string $status
 * @property null|string $fail_reason
 * @property null|string $cancel_status 撤单状态（见 CANCEL_*），没申请过撤单为空；订单状态本身不因撤单改变
 * @property null|Carbon $cancel_requested_at 最近一次申请撤单的时间
 * @property null|string $notify_url
 * @property string $notify_status
 * @property null|Carbon $notified_at
 * @property bool $manual_only 人工处理单：提交时接口异常，查单结果只记录，上游回调明确成功 / 失败时交回正常流程
 * @property null|Carbon $manual_notified_at 最近一次手动回调时间
 * @property int $notify_round 通知轮次，每次手动回调加 1
 * @property null|Carbon $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Order extends Model
{
    /** 已扣款，还没提交给供应商 */
    public const STATUS_PENDING = 'pending';

    /** 已提交，等结果 */
    public const STATUS_PROCESSING = 'processing';

    /** 等人工处理：提交时接口异常（人工处理单），或者一直没提交出去的单超时了 */
    public const STATUS_ABNORMAL = 'abnormal';

    /** 提交后超时没结果：照常查单、收回调，上游成功就改成功，失败就直接退款（不再换供应商） */
    public const STATUS_TIMEOUT = 'timeout';

    /**
     * 压单：分类开了压单（ProductCategory::$hold_orders），供应商明确失败后不换下一家、不退款，押着等人工重新提交或置失败。
     * 压单时没有处理中的提交；商户看到的是充值中，不通知商户。
     */
    public const STATUS_HELD = 'held';

    public const STATUS_SUCCESS = 'success';

    /** 失败，余额已退回 */
    public const STATUS_FAILED = 'failed';

    /** 还没出结果的状态（重复充值拦截、号码限制、删除商户 / 商品前的检查都按这个算） */
    public const UNFINISHED = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_ABNORMAL, self::STATUS_TIMEOUT, self::STATUS_HELD];

    /** 下单来源：开放接口 */
    public const SOURCE_API = 'api';

    /** 下单来源：商户后台批量下单（带批次号） */
    public const SOURCE_BATCH = 'batch';

    public const SOURCES = [self::SOURCE_API, self::SOURCE_BATCH];

    /** 撤单中：已向上游申请撤单，等上游结果；上游失败就直接失败退款（不换下一家、不压单），成功就照常成功 */
    public const CANCEL_CANCELLING = 'cancelling';

    /** 已撤单：撤单后订单失败退款 */
    public const CANCEL_CANCELLED = 'cancelled';

    /** 撤单失败：上游拒绝撤单，或者撤单期间上游充值成功了 */
    public const CANCEL_REJECTED = 'rejected';

    /** 失败原因的前缀：撤单后失败的订单（商户看到「订单已撤单」，见 merchantFailReason()） */
    public const CANCEL_FAIL_PREFIX = '撤单：';

    public const NOTIFY_NONE = 'none';

    public const NOTIFY_PENDING = 'pending';

    public const NOTIFY_RETRYING = 'retrying';

    public const NOTIFY_SUCCESS = 'success';

    public const NOTIFY_FAILED = 'failed';

    protected ?string $table = 'orders';

    protected array $fillable = [
        'order_no',
        'merchant_id',
        'merchant_order_no',
        'source',
        'batch_no',
        'product_id',
        'product_code',
        'product_name',
        'mobile',
        'operator',
        'province',
        'city',
        'face_value',
        'sale_price',
        'cost_price',
        'profit',
        'after_sale_refund',
        'supplier_id',
        'supplier_product_id',
        'status',
        'fail_reason',
        'cancel_status',
        'cancel_requested_at',
        'notify_url',
        'notify_status',
        'notified_at',
        'finished_at',
        'manual_only',
        'manual_notified_at',
        'notify_round',
    ];

    protected array $casts = [
        'face_value' => 'integer',
        'manual_only' => 'boolean',
        'notify_round' => 'integer',
    ];

    protected array $dates = [
        'notified_at',
        'finished_at',
        'manual_notified_at',
        'cancel_requested_at',
    ];

    /**
     * 下单来源的中文名（导出用）。
     */
    public static function sourceLabel(?string $source): string
    {
        return match ($source) {
            self::SOURCE_API => '接口',
            self::SOURCE_BATCH => '批量下单',
            default => (string) $source,
        };
    }

    /**
     * 还没退给商户的扣款：扣款 - 售后退款。订单改失败（含冲正）只退这么多，失败改回成功也只重新扣这么多。
     */
    public function refundableAmount(): string
    {
        return bcsub($this->sale_price, (string) ($this->after_sale_refund ?? '0'), 2);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, [self::STATUS_SUCCESS, self::STATUS_FAILED], true);
    }

    /**
     * 商户能不能看到最终结果：人工处理单要手动回调之后才给商户看，之前查单一律是处理中。
     */
    public function resultVisibleToMerchant(): bool
    {
        return $this->isFinal() && (! $this->manual_only || $this->manual_notified_at !== null);
    }

    /**
     * 列表上标「异常」：已经转异常的；或者还在充值中、但上游返回不明确的（见 OrderAttemptDao::unclearProcessing()）。
     */
    public function flaggedAbnormal(bool $unclearReply): bool
    {
        return $this->status === self::STATUS_ABNORMAL
            || ($unclearReply && in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_TIMEOUT], true));
    }

    /**
     * 商户看到的是「充值中」、但平台这边是异常的：比 flaggedAbnormal() 多了人工处理单置了结果、还没手动回调的。
     */
    public function abnormalForMerchant(bool $unclearReply): bool
    {
        return ! $this->resultVisibleToMerchant() && ($this->manual_only || $this->flaggedAbnormal($unclearReply));
    }

    /**
     * 给商户看的失败原因：fail_reason 里带着供应商返回的内容和后台备注，不能给下游，只给平台自己的说法。
     */
    public function merchantFailReason(): string
    {
        $reason = (string) $this->fail_reason;

        return match (true) {
            str_starts_with($reason, '没有可用的供应商通道') => '暂无可用充值通道',
            str_starts_with($reason, '冲正：') => '订单已冲正',
            str_starts_with($reason, self::CANCEL_FAIL_PREFIX) => '订单已撤单',
            default => '充值失败',
        };
    }

    /**
     * 撤单中：已申请撤单、还没出结果。这时上游明确失败就直接失败退款，不换下一家、不压单。
     */
    public function isCancelling(): bool
    {
        return $this->cancel_status === self::CANCEL_CANCELLING && ! $this->isFinal();
    }

    /**
     * 上游的结果只记录、不改订单、不推给商户：人工处理单，或者已经手动回调过的订单。
     */
    public function holdsUpstreamResults(): bool
    {
        return $this->manual_only || $this->manual_notified_at !== null;
    }
}
