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

use App\Model\MerchantProduct;
use Hyperf\Database\Model\Collection;

class MerchantProductDao extends AbstractDao
{
    protected string $model = MerchantProduct::class;

    public function findFor(int $merchantId, int $productId): ?MerchantProduct
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('product_id', $productId)->first();
    }

    /**
     * 在事务里锁住开通记录，改价时用，手动改价和定时调价同时到达时排队。
     */
    public function lockFor(int $merchantId, int $productId): ?MerchantProduct
    {
        /* @var null|MerchantProduct */
        return $this->newQuery()->where('merchant_id', $merchantId)->where('product_id', $productId)->lockForUpdate()->first();
    }

    /**
     * 开通着这个平台商品的商户数（不含已关闭的）。
     */
    public function countActiveForProduct(int $productId): int
    {
        return $this->newQuery()->where('product_id', $productId)->where('status', 'active')->count();
    }

    /**
     * 这个平台商品的全部开通记录 id（含已关闭的）。
     *
     * @return list<int>
     */
    public function idsForProduct(int $productId): array
    {
        return $this->newQuery()->where('product_id', $productId)->pluck('id')->map(static fn ($v) => (int) $v)->values()->all();
    }

    public function deleteForProduct(int $productId): void
    {
        $this->newQuery()->where('product_id', $productId)->delete();
    }

    /**
     * 商户开通着（没关闭）的商品，按平台商品 id 作键。
     *
     * @return Collection<int, MerchantProduct>
     */
    public function activeForMerchant(int $merchantId): Collection
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('status', 'active')->get()->keyBy('product_id');
    }

    /**
     * 商户开通着（没关闭）的平台商品 id。
     *
     * @return list<int>
     */
    public function activeProductIds(int $merchantId): array
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('status', 'active')->pluck('product_id')->map(static fn ($v) => (int) $v)->values()->all();
    }

    /**
     * 商户开通过的平台商品 id（含已关闭的）。
     *
     * @return list<int>
     */
    public function productIdsForMerchant(int $merchantId): array
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->pluck('product_id')->map(static fn ($v) => (int) $v)->values()->all();
    }

    /**
     * 商户的全部开通记录（含已关闭的），按开通先后。
     *
     * @return list<MerchantProduct>
     */
    public function forMerchant(int $merchantId): array
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->orderBy('id')->get()->all();
    }

    /**
     * 商户开通了其中哪些平台商品：开通记录 id => 平台商品 id。
     *
     * @param list<int> $productIds
     * @return array<int, int>
     */
    public function idsForProducts(int $merchantId, array $productIds): array
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->whereIn('product_id', $productIds)->pluck('product_id', 'id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * 每个商户开通着（没关闭）的商品数：商户 id => 数量。
     *
     * @param list<int> $merchantIds
     * @return array<int, int>
     */
    public function activeCountsByMerchant(array $merchantIds): array
    {
        return $this->newQuery()
            ->whereIn('merchant_id', $merchantIds)
            ->where('status', 'active')
            ->selectRaw('merchant_id, count(*) as n')
            ->groupBy('merchant_id')
            ->pluck('n', 'merchant_id')
            ->map(static fn ($v) => (int) $v)
            ->all();
    }
}
