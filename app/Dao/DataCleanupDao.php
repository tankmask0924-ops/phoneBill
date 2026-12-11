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

namespace App\Dao;

use Hyperf\DbConnection\Db;

/**
 * 清理测试数据（App\Service\Maintenance\DataCleanupService）按表整张删，不对应某个模型。
 */
class DataCleanupDao
{
    /**
     * @param list<string> $tables
     * @return array<string, int> 表名 => 行数
     */
    public function tableCounts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = Db::table($table)->count();
        }

        return $counts;
    }

    /**
     * 按顺序整张删，返回各表删掉的行数。
     *
     * @param list<string> $tables
     * @return array<string, int>
     */
    public function deleteAll(array $tables): array
    {
        $deleted = [];
        foreach ($tables as $table) {
            $deleted[$table] = Db::table($table)->delete();
        }

        return $deleted;
    }

    public function merchantsWithBalanceCount(): int
    {
        return Db::table('merchants')->where('balance', '<>', 0)->count();
    }

    /**
     * 资金流水删光后：已入账的加款申请去掉流水关联（申请本身保留），商户余额归零，累计消费从今天重新算。
     *
     * @return int 余额归零的商户数
     */
    public function resetMerchantFunds(): int
    {
        Db::table('merchant_funding_requests')->whereNotNull('balance_log_id')->update(['balance_log_id' => null]);
        $zeroed = Db::table('merchants')->where('balance', '<>', 0)->update(['balance' => 0]);
        Db::table('merchants')->update(['consumed_total' => 0, 'consumed_until' => date('Y-m-d')]);

        return $zeroed;
    }
}
