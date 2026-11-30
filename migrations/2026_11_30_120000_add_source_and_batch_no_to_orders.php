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
 *
 * 要兼容 MySQL 5.7（没有 REGEXP_LIKE）：格式在 PHP 里判断，按 id 分批更新。第一版在 5.7 上补数据时报错，
 * 但列和索引已经加上了（DDL 不回滚），所以加列、加索引前都先看在不在，可以重跑。
 */
return new class extends Migration {
    /** 批量下单页生成的商户订单号：批次号-三位序号 */
    private const BATCH_ORDER_NO = '/^(B\d{14}[0-9a-f]{8})-\d{3}$/';

    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'source')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('source', 16)->default('api')->after('merchant_order_no')->comment('下单来源：api 开放接口 / batch 商户后台批量下单');
            });
        }
        if (! Schema::hasColumn('orders', 'batch_no')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('batch_no', 40)->nullable()->after('source')->comment('批量下单的批次号，其他来源为空');
            });
        }
        if (! $this->hasIndex('orders', 'orders_batch_no_index')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->index('batch_no');
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['batch_no']);
            $table->dropColumn(['source', 'batch_no']);
        });
    }

    /**
     * 以前的批量订单补上来源和批次号。只看还没补过的（source = api、批次号为空），重跑不会重复改。
     */
    private function backfill(): void
    {
        Db::table('orders')
            ->select(['id', 'merchant_order_no'])
            ->where('merchant_order_no', 'like', 'B%-%')
            ->where('source', 'api')
            ->whereNull('batch_no')
            ->orderBy('id')
            ->chunkById(1000, function ($rows) {
                $byBatch = [];
                foreach ($rows as $row) {
                    if (preg_match(self::BATCH_ORDER_NO, (string) $row->merchant_order_no, $m) === 1) {
                        $byBatch[$m[1]][] = (int) $row->id;
                    }
                }
                foreach ($byBatch as $batchNo => $ids) {
                    Db::table('orders')->whereIn('id', $ids)->update(['source' => 'batch', 'batch_no' => $batchNo]);
                }
            });
    }

    private function hasIndex(string $table, string $index): bool
    {
        return Db::select('SHOW INDEX FROM `' . $table . '` WHERE Key_name = ?', [$index]) !== [];
    }
};
