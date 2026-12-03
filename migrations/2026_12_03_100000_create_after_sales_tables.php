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
 * 售后（docs/project.md 4.8）：
 * - 售后分类（后台维护，软删除）、售后单（一笔订单同时只能有一张没关闭的，由 open_order_id 唯一索引保证）、售后单里的消息；
 * - 订单加累计售后退款金额：管理员在售后单里手动退，订单仍是成功，利润扣减退款额；
 * - 对账单加售后退款金额和笔数。
 * 加列、建表前先看在不在，可以重跑。
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('after_sale_categories')) {
            Schema::create('after_sale_categories', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 32);
                $table->string('tip', 255)->nullable()->comment('提示语，商户发起售后时显示');
                $table->unsignedInteger('sort')->default(0);
                $table->string('status', 16)->comment('active 启用 / disabled 停用');
                $table->timestamps();
                $table->softDeletes();
            });
        }
        if (! Schema::hasTable('after_sales')) {
            Schema::create('after_sales', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('merchant_id');
                $table->unsignedBigInteger('merchant_user_id')->comment('发起的商户账号');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('open_order_id')->nullable()->comment('没关闭时 = order_id，关闭后为空：一笔订单同时只能有一张没关闭的');
                $table->string('order_no', 32);
                $table->string('merchant_order_no', 64);
                $table->string('mobile', 11);
                $table->string('product_name', 64);
                $table->unsignedInteger('face_value');
                $table->unsignedBigInteger('category_id');
                $table->string('category_name', 32)->comment('分类名快照');
                $table->string('status', 16)->comment('pending 待处理（等平台）/ replied 已回复（等商户）/ closed 已关闭');
                $table->unsignedBigInteger('last_message_id')->nullable()->comment('最后一条商户能看到的消息（不含内部备注）');
                $table->unsignedBigInteger('last_merchant_message_id')->nullable()->comment('商户发的最后一条消息');
                $table->dateTime('last_message_at')->nullable();
                $table->dateTime('pending_since')->nullable()->comment('从什么时候开始等平台处理，待处理按它排');
                $table->boolean('merchant_unread')->default(false)->comment('商户有没看的平台回复');
                $table->string('closed_by_type', 16)->nullable()->comment('merchant 商户 / admin 平台');
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->timestamps();

                $table->unique('open_order_id');
                $table->index('order_id');
                $table->index(['merchant_id', 'created_at']);
                $table->index(['merchant_id', 'merchant_unread']);
                $table->index(['status', 'pending_since']);
                $table->index('order_no');
                $table->index('mobile');
                $table->index('created_at');
            });
        }
        if (! Schema::hasTable('after_sale_messages')) {
            Schema::create('after_sale_messages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('after_sale_id');
                $table->string('type', 16)->comment('merchant 商户 / admin 平台回复 / note 内部备注（商户看不到）/ refund 退款 / close 关闭');
                $table->string('sender_type', 16)->comment('merchant 商户账号 / admin 管理员');
                $table->unsignedBigInteger('sender_id');
                $table->text('content')->nullable();
                $table->json('images')->nullable()->comment('COS 对象 key 列表');
                $table->decimal('amount', 12, 2)->nullable()->comment('退款金额，只有 refund 有');
                $table->unsignedBigInteger('balance_log_id')->nullable()->comment('退款的资金流水，只有 refund 有');
                $table->timestamps();

                $table->index('after_sale_id');
            });
        }
        if (! Schema::hasColumn('orders', 'after_sale_refund')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('after_sale_refund', 12, 2)->default(0)->after('profit')->comment('累计售后退款金额，只增不减；订单仍是成功，利润已扣减');
            });
        }
        if (! Schema::hasColumn('merchant_daily_statements', 'refund_amount')) {
            Schema::table('merchant_daily_statements', function (Blueprint $table) {
                $table->decimal('refund_amount', 14, 2)->default(0)->after('recharge_count')->comment('售后退款金额：当日入账的售后退款合计');
                $table->unsignedInteger('refund_count')->default(0)->after('refund_amount')->comment('当日售后退款笔数');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('merchant_daily_statements', 'refund_amount')) {
            Schema::table('merchant_daily_statements', function (Blueprint $table) {
                $table->dropColumn(['refund_amount', 'refund_count']);
            });
        }
        if (Schema::hasColumn('orders', 'after_sale_refund')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('after_sale_refund');
            });
        }
        Schema::dropIfExists('after_sale_messages');
        Schema::dropIfExists('after_sales');
        Schema::dropIfExists('after_sale_categories');
    }
};
