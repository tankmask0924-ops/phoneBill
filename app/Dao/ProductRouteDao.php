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

use App\Model\ProductRoute;
use Hyperf\Collection\Collection;
use Hyperf\Database\Query\Builder;
use Hyperf\DbConnection\Db;

class ProductRouteDao extends AbstractDao
{
    protected string $model = ProductRoute::class;

    /**
     * @param list<int> $productIds
     * @return array<int, list<ProductRoute>> product_id => 绑定（按优先级排好）
     */
    public function routesFor(array $productIds): array
    {
        $result = [];
        $rows = $this->newQuery()->whereIn('product_id', $productIds)->orderBy('priority')->orderBy('id')->get();
        foreach ($rows as $row) {
            $result[$row->product_id][] = $row;
        }

        return $result;
    }

    /**
     * @param list<array{supplier_product_id: int, priority: int}> $routes
     */
    public function replaceForProduct(int $productId, array $routes): void
    {
        $this->newQuery()->where('product_id', $productId)->delete();
        foreach ($routes as $route) {
            $this->create(['product_id' => $productId] + $route);
        }
    }

    /**
     * 绑定了这个供应商商品的平台商品 id。
     *
     * @return list<int>
     */
    public function productIdsForSupplierProduct(int $supplierProductId): array
    {
        return $this->newQuery()->where('supplier_product_id', $supplierProductId)->orderBy('product_id')->pluck('product_id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * 解除这个供应商商品的全部绑定，返回删了几条。
     */
    public function deleteForSupplierProduct(int $supplierProductId): int
    {
        return $this->newQuery()->where('supplier_product_id', $supplierProductId)->delete();
    }

    public function isSupplierProductBound(int $supplierProductId): bool
    {
        return $this->newQuery()->where('supplier_product_id', $supplierProductId)->exists();
    }

    /**
     * 某个号码（运营商 + 省份）在这个平台商品下能走的供应商商品（只看配置，不看通道维护），规则见 docs/project.md 2.1：
     * 支持该运营商、供应商覆盖该省份、供应商和供应商商品都启用。按优先级、成本、绑定先后排序。
     * 通道维护按时间生效，由 ProductRouteService 在内存里过滤。
     *
     * @return Collection<int, object> 每行：priority、supplier_product_id、supplier_product_name、
     *                                 external_code、cost_price、supplier_id、supplier_name、supplier_code、supplier_driver
     */
    public function candidates(int $productId, string $operator, string $province): Collection
    {
        return Db::table('product_routes as pr')
            ->join('supplier_products as sp', 'sp.id', '=', 'pr.supplier_product_id')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('pr.product_id', $productId)
            ->where('sp.status', 'active')
            ->where('s.status', 'active')
            ->whereExists(fn (Builder $q) => $q->select(Db::raw(1))
                ->from('supplier_product_operators as o')
                ->whereColumn('o.supplier_product_id', 'sp.id')
                ->where('o.operator', $operator))
            ->whereExists(fn (Builder $q) => $q->select(Db::raw(1))
                ->from('supplier_product_provinces as p')
                ->whereColumn('p.supplier_product_id', 'sp.id')
                ->whereIn('p.province', [$province, '*']))
            ->orderBy('pr.priority')
            ->orderBy('sp.cost_price')
            ->orderBy('pr.id')
            ->get([
                'pr.priority',
                'sp.id as supplier_product_id',
                'sp.name as supplier_product_name',
                'sp.external_code',
                'sp.cost_price',
                's.id as supplier_id',
                's.name as supplier_name',
                's.code as supplier_code',
                's.driver as supplier_driver',
            ]);
    }

    /**
     * 每个供应商商品绑定了几个平台商品：供应商商品 id => 数量。
     *
     * @param list<int> $supplierProductIds
     * @return array<int, int>
     */
    public function boundCounts(array $supplierProductIds): array
    {
        return $supplierProductIds === [] ? [] : $this->newQuery()->whereIn('supplier_product_id', $supplierProductIds)->selectRaw('supplier_product_id, count(*) as n')
            ->groupBy('supplier_product_id')->pluck('n', 'supplier_product_id')->map(static fn ($v) => (int) $v)->all();
    }
}
