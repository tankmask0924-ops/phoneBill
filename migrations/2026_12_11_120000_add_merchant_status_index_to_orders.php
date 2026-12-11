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
use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;
use Hyperf\DbConnection\Db;

/*
 * 商户后台按状态筛订单（MerchantPortalService::whereMerchantStatus()）要走索引。
 *
 * 以前只有 (merchant_id, created_at)，筛「处理中」时要把这个商户时间范围内的订单逐行回表看状态，
 * 订单 100 万时一次 3 秒多。「处理中」= 未完成的状态，或者人工处理单还没手动回调的成功 / 失败：
 * manual_only 放在 created_at 前面，后半段才能按 (商户, 状态, 人工处理单, 时间) 精确取范围；
 * 带上 manual_notified_at，计数时整条条件在索引里就能判断，不用回表。
 *
 * 默认索引名超过 64 字符，手动起名。加之前先看在不在，可以重跑。
 */
return new class extends Migration {
    private const INDEX = 'orders_merchant_status_index';

    public function up(): void
    {
        if ($this->hasIndex()) {
            return;
        }
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['merchant_id', 'status', 'manual_only', 'created_at', 'manual_notified_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->hasIndex()) {
            return;
        }
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }

    private function hasIndex(): bool
    {
        return Db::select('SHOW INDEX FROM `orders` WHERE Key_name = ?', [self::INDEX]) !== [];
    }
};
