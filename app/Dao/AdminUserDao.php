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
use Hyperf\Database\Model\Collection;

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

    /**
     * 管理员姓名：id => 姓名。
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function realNames(array $ids): array
    {
        return $ids === [] ? [] : $this->newQuery()->whereIn('id', $ids)->pluck('real_name', 'id')->all();
    }

    /**
     * 每个角色下的管理员数：角色 id => 人数。
     *
     * @return array<int, int>
     */
    public function countsByRole(): array
    {
        return $this->newQuery()->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id')->map(static fn ($v) => (int) $v)->all();
    }

    public function existsForRole(int $roleId): bool
    {
        return $this->newQuery()->where('role_id', $roleId)->exists();
    }

    /**
     * 同一角色下除了他以外还启用着的管理员数，在事务里锁住这些行（防止同时停用最后两个超级管理员）。
     */
    public function lockActiveCountInRoleExcept(int $roleId, int $exceptId): int
    {
        return $this->newQuery()->where('role_id', $roleId)->where('status', 'active')->where('id', '!=', $exceptId)->lockForUpdate()->count();
    }

    /**
     * 后台账号列表一页，按 id 排。
     *
     * @param array<string, mixed> $filters keyword（账号或姓名，模糊）/ role_id / status
     * @return array{0: Collection<int, AdminUser>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        $builder = $this->whereEach($this->newQuery(), $filters, ['role_id', 'status']);
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $builder->where(static fn ($q) => $q->where('username', 'like', "%{$keyword}%")->orWhere('real_name', 'like', "%{$keyword}%"));
        }

        return $this->paginateQuery($builder->orderBy('id'), $page, $perPage);
    }
}
