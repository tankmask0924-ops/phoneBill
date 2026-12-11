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

use App\Model\SupplierProduct;
use Hyperf\Database\Model\Collection;
use Hyperf\DbConnection\Db;

class SupplierProductDao extends AbstractDao
{
    protected string $model = SupplierProduct::class;

    public function find(int $id): ?SupplierProduct
    {
        return SupplierProduct::find($id);
    }

    /**
     * 含已删除的，在途的提交和查单时用。
     */
    public function findWithTrashed(int $id): ?SupplierProduct
    {
        return SupplierProduct::withTrashed()->find($id);
    }

    /**
     * id => 名称，含已删除的（给历史数据显示名字）。
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function namesWithTrashed(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return SupplierProduct::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * 启用中的全部供应商商品（供应商也启用、都没删除），按供应商、面值、id 排。等待处理订单人工重新提交时选。
     *
     * @return list<object> 每行：supplier_product_id、supplier_product_name、face_value、cost_price、supplier_id、supplier_name
     */
    public function activeWithSupplier(): array
    {
        return Db::table('supplier_products as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.status', 'active')
            ->where('s.status', 'active')
            ->whereNull('sp.deleted_at')
            ->whereNull('s.deleted_at')
            ->orderBy('s.id')
            ->orderBy('sp.face_value')
            ->orderBy('sp.id')
            ->get(['sp.id as supplier_product_id', 'sp.name as supplier_product_name', 'sp.face_value', 'sp.cost_price', 's.id as supplier_id', 's.name as supplier_name'])
            ->all();
    }

    /**
     * 一个启用中的供应商商品（供应商也启用、都没删除），字段和 ProductRouteDao::candidates() 一样（priority 为 0）。
     * 人工指定了没绑在平台商品上的供应商商品重新提交时用。
     */
    public function activeCandidate(int $id): ?object
    {
        return Db::table('supplier_products as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.id', $id)
            ->where('sp.status', 'active')
            ->where('s.status', 'active')
            ->whereNull('sp.deleted_at')
            ->whereNull('s.deleted_at')
            ->first([
                Db::raw('0 as priority'),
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

    public function countForSupplier(int $supplierId): int
    {
        return $this->newQuery()->where('supplier_id', $supplierId)->count();
    }

    /**
     * 某个供应商名下的全部供应商商品（不含已删除），按面值、id 排。
     *
     * @return Collection<int, SupplierProduct>
     */
    public function forSupplier(int $supplierId): Collection
    {
        return SupplierProduct::query()->where('supplier_id', $supplierId)->orderBy('face_value')->orderBy('id')->get();
    }

    /**
     * 这些供应商商品编码里，该供应商已经建过的。
     *
     * @param list<string> $codes
     * @return list<string>
     */
    public function existingExternalCodes(int $supplierId, array $codes): array
    {
        $existing = [];
        foreach (array_chunk(array_values(array_unique($codes)), 500) as $chunk) {
            $found = SupplierProduct::query()->where('supplier_id', $supplierId)->whereIn('external_code', $chunk)->distinct()->pluck('external_code')->all();
            array_push($existing, ...$found);
        }

        return $existing;
    }

    /**
     * 每个供应商的商品数：供应商 id => 数量。
     *
     * @param list<int> $supplierIds
     * @return array<int, int>
     */
    public function countsBySupplier(array $supplierIds): array
    {
        return $supplierIds === [] ? [] : $this->newQuery()->whereIn('supplier_id', $supplierIds)->selectRaw('supplier_id, count(*) as n')->groupBy('supplier_id')
            ->pluck('n', 'supplier_id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * 这个面值的全部供应商商品，按供应商、id 排。
     *
     * @return Collection<int, SupplierProduct>
     */
    public function forFaceValue(int $faceValue): Collection
    {
        return $this->newQuery()->where('face_value', $faceValue)->orderBy('supplier_id')->orderBy('id')->get();
    }
}
