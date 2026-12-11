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
use Hyperf\Database\Model\Collection;

class ProductDao extends AbstractDao
{
    protected string $model = Product::class;

    public function find(int $id): ?Product
    {
        return Product::find($id);
    }

    /**
     * 不含已删除的，按 id 从小到大（批量上下架、删除用）。
     *
     * @param list<int> $ids
     * @return list<Product>
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Product::whereIn('id', $ids)->orderBy('id')->get()->all();
    }

    /**
     * 平台商品用到的面值，从小到大（订单面值筛选的下拉框）。
     *
     * @return list<int>
     */
    public function distinctFaceValues(): array
    {
        return $this->newQuery()->distinct()->orderBy('face_value')->pluck('face_value')->map(static fn ($v) => (int) $v)->values()->all();
    }

    /**
     * 这个分类下的平台商品 id，含已删除的（按分类查历史订单用）。
     *
     * @return list<int>
     */
    public function idsByCategory(int $categoryId): array
    {
        return Product::withTrashed()->where('category_id', $categoryId)->pluck('id')->map(static fn ($v) => (int) $v)->values()->all();
    }

    /**
     * 含已删除的，给历史统计显示名称、编码、面值。
     *
     * @param list<int> $ids
     * @return array<int, Product> id => 商品
     */
    public function findManyWithTrashed(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Product::withTrashed()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /**
     * 名称或编码包含关键字的商品 id，含已删除的（查历史统计用）。
     *
     * @return list<int>
     */
    public function idsMatchingWithTrashed(string $keyword): array
    {
        return Product::withTrashed()
            ->where(fn ($q) => $q->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"))
            ->pluck('id')->map(static fn ($v) => (int) $v)->values()->all();
    }

    /**
     * 这个前缀的商品编码，含已删除的（编码有唯一索引，删了也占着）。
     *
     * @return list<string>
     */
    public function codesWithPrefix(string $prefix): array
    {
        return Product::withTrashed()->where('code', 'like', $prefix . '%')->pluck('code')->all();
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, int> 分类 id => 平台商品数
     */
    public function countByCategory(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        return $this->newQuery()->whereIn('category_id', $categoryIds)->groupBy('category_id')
            ->selectRaw('category_id, count(*) as total')->pluck('total', 'category_id')
            ->map(static fn ($n) => (int) $n)->all();
    }

    public function findByCode(string $code): ?Product
    {
        return $this->newQuery()->where('code', $code)->first();
    }

    /**
     * 按商品编码查（只取需要的列），编码作键。
     *
     * @param list<string> $codes
     * @param list<string> $columns
     * @return Collection<string, Product>
     */
    public function keyedByCode(array $codes, array $columns = ['*']): Collection
    {
        return $this->newQuery()->whereIn('code', $codes)->get($columns)->keyBy('code');
    }

    /**
     * 其中上架的商品，按面值、id 排。
     *
     * @param list<int> $ids
     * @return Collection<int, Product>
     */
    public function activeByIds(array $ids): Collection
    {
        return $this->newQuery()->whereIn('id', $ids)->where('status', 'active')->orderBy('face_value')->orderBy('id')->get();
    }

    /**
     * 上架商品里不在 $exceptIds 里的 id，按面值、id 排。
     *
     * @param list<int> $exceptIds
     * @return list<int>
     */
    public function activeIdsExcept(array $exceptIds): array
    {
        return $this->newQuery()->where('status', 'active')->whereNotIn('id', $exceptIds)->orderBy('face_value')->orderBy('id')
            ->pluck('id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * 全部上架商品，按面值、id 排。
     *
     * @return Collection<int, Product>
     */
    public function allActive(): Collection
    {
        return $this->newQuery()->where('status', 'active')->orderBy('face_value')->orderBy('id')->get();
    }

    /**
     * 平台商品列表一页，按面值、id 排。
     *
     * @param array<string, mixed> $filters keyword（名称或编码，模糊）/ category_id / face_value / status
     * @return array{0: Collection<int, Product>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        $builder = $this->whereEach($this->newQuery(), $filters, ['category_id', 'face_value', 'status']);
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $builder->where(static fn ($q) => $q->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
        }

        return $this->paginateQuery($builder->orderBy('face_value')->orderBy('id'), $page, $perPage);
    }
}
