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

use App\Model\Product;
use App\Model\ProductCategory;

class ProductCategoryDao extends AbstractDao
{
    protected string $model = ProductCategory::class;

    public function find(int $id): ?ProductCategory
    {
        return ProductCategory::find($id);
    }

    /**
     * 这些分类的 id、名称，按排序值排（下拉框、tab 用）。
     *
     * @param list<int> $ids
     * @return list<array{id: int, name: string}>
     */
    public function optionsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->newQuery()->whereIn('id', $ids)->orderBy('sort')->orderBy('id')->get(['id', 'name'])
            ->map(static fn (ProductCategory $c) => ['id' => $c->id, 'name' => $c->name])->values()->all();
    }

    /**
     * @param list<int> $ids
     * @return array<int, null|string> id => 备注
     */
    public function remarksFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->newQuery()->whereIn('id', $ids)->pluck('remark', 'id')->all();
    }

    /**
     * 号码限制（商户后台「可下单商品」展示用）。
     *
     * @param list<int> $ids
     * @return array<int, array{days: int, orders: int, processing: int}> id =>
     */
    public function mobileLimitsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $result = [];
        foreach ($this->newQuery()->whereIn('id', $ids)->get(['id', 'mobile_limit_days', 'mobile_limit_orders', 'mobile_limit_processing']) as $c) {
            $result[$c->id] = ['days' => $c->mobile_limit_days, 'orders' => $c->mobile_limit_orders, 'processing' => $c->mobile_limit_processing];
        }

        return $result;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> id => 名称
     */
    public function namesFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->newQuery()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * 这个平台商品（含已删除的）所在的分类开没开压单。每次供应商明确失败时现查，改了开关立即生效。
     */
    public function holdsOrdersForProduct(int $productId): bool
    {
        $categoryId = Product::withTrashed()->where('id', $productId)->value('category_id');
        if ($categoryId === null) {
            return false;
        }

        return (bool) $this->newQuery()->where('id', (int) $categoryId)->value('hold_orders');
    }

    /**
     * 这个平台商品（含已删除的）所在的分类开没开撤单。每次撤单时现查，改了开关立即生效。
     */
    public function allowsCancelForProduct(int $productId): bool
    {
        $categoryId = Product::withTrashed()->where('id', $productId)->value('category_id');
        if ($categoryId === null) {
            return false;
        }

        return (bool) $this->newQuery()->where('id', (int) $categoryId)->value('allow_cancel');
    }

    /**
     * 全部分类，按排序、id。
     *
     * @return list<ProductCategory>
     */
    public function allSorted(): array
    {
        return $this->newQuery()->orderBy('sort')->orderBy('id')->get()->all();
    }

    /**
     * 有没有别的分类用了这个名称（$exceptId 是正在改的这个）。
     */
    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        return $this->newQuery()->where('name', $name)->when($exceptId !== null, static fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }
}
