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
use Hyperf\DbConnection\Db;

/*
 * 2026-11-28 接的「卡速售」驱动（编码 kasushou）对接的其实是「节点」的接口，改名为节点、编码改成 jiedian；
 * 真正的卡速售另接，编码 kasushou2。已经按旧编码建的供应商（含已删除的）跟着改过去，接口参数不变。
 */
return new class extends Migration {
    public function up(): void
    {
        Db::table('suppliers')->where('driver', 'kasushou')->update(['driver' => 'jiedian']);
    }

    public function down(): void
    {
        Db::table('suppliers')->where('driver', 'jiedian')->update(['driver' => 'kasushou']);
    }
};
