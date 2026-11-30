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
 * 订单记下单来源和批次号：开放接口下的是 api；商户后台批量下单的是 batch，并记批次号，商户、平台都能按批次查订单。
 *
 * 以前的批量订单补上：批量下单的商户订单号由系统按「批次号-序号」生成，批次号是商户后台页面生成的
 * B + 14 位时间 + 8 位十六进制随机数，按这个格式（区分大小写）认出来，批次号取「-」前面的部分。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('source', 16)->default('api')->after('merchant_order_no')->comment('下单来源：api 开放接口 / batch 商户后台批量下单');
            $table->string('batch_no', 40)->nullable()->after('source')->comment('批量下单的批次号，其他来源为空');
            $table->index('batch_no');
        });

        Db::statement(
            "UPDATE orders SET source = 'batch', batch_no = SUBSTRING_INDEX(merchant_order_no, '-', 1)"
            . " WHERE REGEXP_LIKE(merchant_order_no, '^B[0-9]{14}[0-9a-f]{8}-[0-9]{3}$', 'c')"
        );
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['batch_no']);
            $table->dropColumn(['source', 'batch_no']);
        });
    }
};
