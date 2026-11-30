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

use App\Dao\Concerns\CountsLoginFailures;
use App\Model\AdminUser;

class AdminUserDao extends AbstractDao
{
    use CountsLoginFailures;

    protected string $model = AdminUser::class;

    public function find(int $id): ?AdminUser
    {
        return AdminUser::find($id);
    }

    public function findByUsername(string $username): ?AdminUser
    {
        return $this->newQuery()->where('username', $username)->first();
    }

    /**
     * 显示操作人用：有姓名用姓名，没有用账号。
     *
     * @param list<int> $ids
     * @return array<int, string> id =>
     */
    public function namesFor(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $result = [];
        foreach ($this->newQuery()->whereIn('id', $ids)->get(['id', 'username', 'real_name']) as $admin) {
            $result[$admin->id] = $admin->real_name ?: $admin->username;
        }

        return $result;
    }
}
