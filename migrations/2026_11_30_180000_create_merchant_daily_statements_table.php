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

/*
 * 商户每日对账单：每天凌晨生成前一天的（MerchantStatementCrontab），商户后台「对账单」查看。
 * 生成时的快照，之后订单状态被人工改了不跟着变，要重算用 stats:merchant-statement。
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('merchant_daily_statements')) {
            return;
        }
        Schema::create('merchant_daily_statements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('merchant_id');
            $table->date('stat_date')->comment('对账日期，订单按下单时间、加款按入账时间归属');
            $table->decimal('consumed_amount', 14, 2)->comment('消耗金额：成功订单扣款合计（失败的已退款、处理中的不算）');
            $table->unsignedInteger('order_count')->comment('下单数量');
            $table->unsignedInteger('success_count')->comment('成功数量');
            $table->unsignedInteger('failed_count');
            $table->decimal('recharge_amount', 14, 2)->comment('加款金额：当日加款合计');
            $table->unsignedInteger('recharge_count')->comment('当日加款笔数');
            $table->json('product_details')->comment('下单明细：按商品 + 运营商汇总的数量和金额');
            $table->dateTime('generated_at');

            $table->unique(['merchant_id', 'stat_date']);
            $table->index('stat_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_daily_statements');
    }
};
