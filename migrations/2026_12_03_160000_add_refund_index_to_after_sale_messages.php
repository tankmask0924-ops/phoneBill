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
 * 退款订单一览按「退款消息 + 时间」查。加之前先看在不在，可以重跑。
 */
return new class extends Migration {
    private const INDEX = 'after_sale_messages_type_created_at_index';

    public function up(): void
    {
        if (! $this->hasIndex()) {
            Schema::table('after_sale_messages', function (Blueprint $table) {
                $table->index(['type', 'created_at'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex()) {
            Schema::table('after_sale_messages', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }
    }

    private function hasIndex(): bool
    {
        return Db::select('SHOW INDEX FROM `after_sale_messages` WHERE Key_name = ?', [self::INDEX]) !== [];
    }
};
