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
 * 商户调价记录和定时调价（docs/project.md 4.6「定时调价与调价记录」）。
 *
 * - merchant_price_logs：商户价格每变一次记一条（后台手动改价、定时调价），商户后台的价格走势图从这里画；
 *   上线时把每个商户当前的价格各记一条起点（source = initial），只在还没有起点记录时补，可以重跑；
 * - merchant_price_plans / merchant_price_plan_items：定时调价计划，到点由 MerchantPricePlanCrontab 执行。
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('merchant_price_logs')) {
            Schema::create('merchant_price_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('merchant_id');
                $table->unsignedBigInteger('product_id');
                $table->string('operator', 8);
                $table->decimal('old_price', 10, 2)->nullable()->comment('原价，之前没设价格时为空');
                $table->decimal('new_price', 10, 2)->nullable()->comment('新价，价格被清掉（不卖这个运营商）时为空');
                $table->string('source', 16)->comment('initial 上线时的起点 / manual 后台手动改价 / schedule 定时调价');
                $table->unsignedBigInteger('plan_id')->nullable()->comment('定时调价计划');
                $table->unsignedBigInteger('admin_user_id')->nullable()->comment('操作人，定时调价是建计划的人');
                $table->dateTime('created_at');

                $table->index(['merchant_id', 'product_id', 'operator', 'created_at'], 'merchant_price_logs_lookup_index');
            });
        }
        if (! Schema::hasTable('merchant_price_plans')) {
            Schema::create('merchant_price_plans', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('merchant_id');
                $table->dateTime('effective_at')->comment('生效时间，到点后一分钟内执行');
                $table->string('status', 16)->comment('pending 待生效 / applied 已生效 / cancelled 已取消');
                $table->string('remark', 255)->nullable()->comment('只给平台看');
                $table->unsignedBigInteger('admin_user_id')->comment('建计划的人');
                $table->dateTime('applied_at')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'effective_at']);
                $table->index(['merchant_id', 'status']);
            });
        }
        if (! Schema::hasTable('merchant_price_plan_items')) {
            Schema::create('merchant_price_plan_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('plan_id');
                $table->unsignedBigInteger('product_id');
                $table->string('operator', 8);
                $table->decimal('price', 10, 2)->comment('调整后的价格');
                $table->decimal('old_price', 10, 2)->nullable()->comment('执行时的原价');
                $table->string('result', 16)->nullable()->comment('执行结果：applied 已调 / skipped 跳过');
                $table->string('result_message', 255)->nullable()->comment('跳过的原因');

                $table->unique(['plan_id', 'product_id', 'operator']);
            });
        }

        $this->backfillInitialPrices();
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_price_plan_items');
        Schema::dropIfExists('merchant_price_plans');
        Schema::dropIfExists('merchant_price_logs');
    }

    /**
     * 当前的价格各记一条起点，已经补过就不再补。
     */
    private function backfillInitialPrices(): void
    {
        if (Db::table('merchant_price_logs')->where('source', 'initial')->exists()) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        Db::table('merchant_product_prices as p')
            ->join('merchant_products as mp', 'mp.id', '=', 'p.merchant_product_id')
            ->orderBy('p.id')
            ->select(['p.id', 'mp.merchant_id', 'mp.product_id', 'p.operator', 'p.price'])
            ->chunk(500, function ($rows) use ($now) {
                $insert = [];
                foreach ($rows as $row) {
                    $insert[] = [
                        'merchant_id' => $row->merchant_id,
                        'product_id' => $row->product_id,
                        'operator' => $row->operator,
                        'old_price' => null,
                        'new_price' => $row->price,
                        'source' => 'initial',
                        'created_at' => $now,
                    ];
                }
                if ($insert !== []) {
                    Db::table('merchant_price_logs')->insert($insert);
                }
            });
    }
};
