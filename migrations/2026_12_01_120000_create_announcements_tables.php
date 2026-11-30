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
 * 商户公告（docs/project.md 4.6「公告」）：平台发给全部或指定商户，商户后台登录后弹窗，每个账号读过就不再弹。
 * 编辑时勾「重新提醒」把 version 加 1，已读记录里的 version 比它小就算没读。
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('title', 100);
                $table->text('content')->comment('纯文本，保留换行');
                $table->string('audience', 16)->comment('all 全部商户（含以后新建的）/ selected 指定商户');
                $table->string('status', 16)->comment('published 已发布 / offline 已下线');
                $table->unsignedInteger('version')->default(1)->comment('重新提醒时加 1');
                $table->unsignedBigInteger('admin_user_id');
                $table->dateTime('published_at')->nullable()->comment('发布时间，重新提醒时更新');
                $table->timestamps();
                $table->softDeletes();

                $table->index(['status', 'published_at']);
            });
        }
        if (! Schema::hasTable('announcement_merchants')) {
            Schema::create('announcement_merchants', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('announcement_id');
                $table->unsignedBigInteger('merchant_id');

                $table->unique(['announcement_id', 'merchant_id']);
                $table->index('merchant_id');
            });
        }
        if (! Schema::hasTable('announcement_reads')) {
            Schema::create('announcement_reads', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('announcement_id');
                $table->unsignedBigInteger('merchant_id');
                $table->unsignedBigInteger('merchant_user_id');
                $table->unsignedInteger('version')->comment('读的是第几版');
                $table->dateTime('read_at');

                $table->unique(['announcement_id', 'merchant_user_id']);
                $table->index('merchant_user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_reads');
        Schema::dropIfExists('announcement_merchants');
        Schema::dropIfExists('announcements');
    }
};
