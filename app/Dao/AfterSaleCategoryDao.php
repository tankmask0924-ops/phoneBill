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

use App\Model\AfterSaleCategory;

class AfterSaleCategoryDao extends AbstractDao
{
    protected string $model = AfterSaleCategory::class;

    public function find(int $id): ?AfterSaleCategory
    {
        return AfterSaleCategory::find($id);
    }

    /**
     * 没删除的分类，按排序值、id 排。
     *
     * @return list<AfterSaleCategory>
     */
    public function ordered(bool $activeOnly = false): array
    {
        return $this->newQuery()
            ->when($activeOnly, static fn ($q) => $q->where('status', AfterSaleCategory::STATUS_ACTIVE))
            ->orderBy('sort')->orderBy('id')->get()->all();
    }

    /**
     * 没删除的分类里有没有同名的（已删除的名字可以再用）。
     */
    public function nameExists(string $name, ?int $exceptId): bool
    {
        return $this->newQuery()->where('name', $name)
            ->when($exceptId !== null, static fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }
}
