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
 * 商品分类加「押单」开关：开启后这个分类下的订单，供应商明确失败就转押单（orders.status = held），
 * 不换下一家、不退款，由人工重新提交或置失败。加列前先看在不在，可以重跑。
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('product_categories', 'hold_orders')) {
            Schema::table('product_categories', function (Blueprint $table) {
                $table->boolean('hold_orders')->default(false)->after('mobile_limit_processing')->comment('押单：供应商明确失败时订单转押单，不换下一家、不退款，人工处理');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_categories', 'hold_orders')) {
            Schema::table('product_categories', function (Blueprint $table) {
                $table->dropColumn('hold_orders');
            });
        }
    }
};
