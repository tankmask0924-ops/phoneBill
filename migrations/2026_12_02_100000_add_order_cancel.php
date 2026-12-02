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
 * 撤单（docs/project.md 2.5）：
 * - 商品分类加「撤单」开关，开了商户才能在开放接口 / 商户后台撤这个分类下的单；
 * - 订单加撤单状态（cancelling 撤单中 / cancelled 已撤单 / rejected 撤单失败）和申请时间，订单状态本身不变；
 * - 每次撤单请求（含上游的请求和返回）记一条 order_cancels。
 * 加列、建表前先看在不在，可以重跑。
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('product_categories', 'allow_cancel')) {
            Schema::table('product_categories', function (Blueprint $table) {
                $table->boolean('allow_cancel')->default(false)->after('hold_orders')->comment('撤单：开启后商户可以撤这个分类下充值中的订单');
            });
        }
        if (! Schema::hasColumn('orders', 'cancel_status')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('cancel_status', 16)->nullable()->after('fail_reason')->comment('撤单状态：cancelling 撤单中 / cancelled 已撤单 / rejected 撤单失败，没申请过为空');
                $table->timestamp('cancel_requested_at')->nullable()->after('cancel_status')->comment('最近一次申请撤单的时间');
                $table->index('cancel_requested_at');
            });
        }
        if (! Schema::hasTable('order_cancels')) {
            Schema::create('order_cancels', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('attempt_id')->nullable()->comment('撤的是哪次提交，没提交出去的单本地撤单时为空');
                $table->string('source', 16)->comment('谁撤的：api 开放接口 / merchant 商户后台 / admin 管理后台');
                $table->unsignedBigInteger('operator_id')->nullable()->comment('商户后台为商户账号 id，管理后台为管理员 id');
                $table->string('reason', 200)->nullable()->comment('撤单原因（管理员填的备注）');
                $table->string('status', 16)->comment('accepted 上游已受理 / rejected 被拒绝 / unclear 没拿到明确答复 / local 没提交出去，本地直接失败退款');
                $table->string('message', 255)->nullable();
                $table->text('request')->nullable();
                $table->text('response')->nullable();
                $table->timestamps();
                $table->index('order_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_cancels');
        if (Schema::hasColumn('orders', 'cancel_status')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex(['cancel_requested_at']);
                $table->dropColumn(['cancel_status', 'cancel_requested_at']);
            });
        }
        if (Schema::hasColumn('product_categories', 'allow_cancel')) {
            Schema::table('product_categories', function (Blueprint $table) {
                $table->dropColumn('allow_cancel');
            });
        }
    }
};
