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

use App\Model\AdminRole;
use Hyperf\Database\Model\Collection;

class AdminRoleDao extends AbstractDao
{
    protected string $model = AdminRole::class;

    public function find(int $id): ?AdminRole
    {
        return AdminRole::find($id);
    }

    /**
     * 全部角色，按 id 排。
     *
     * @return Collection<int, AdminRole>
     */
    public function allOrdered(): Collection
    {
        return $this->newQuery()->orderBy('id')->get();
    }

    public function findByName(string $name): ?AdminRole
    {
        return $this->newQuery()->where('name', $name)->first();
    }

    /**
     * 有没有别的角色用了这个名称（$exceptId 是正在改的这个）。
     */
    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        return $this->newQuery()->where('name', $name)->when($exceptId !== null, static fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }
}
