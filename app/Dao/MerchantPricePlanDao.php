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

use App\Model\MerchantPricePlan;

class MerchantPricePlanDao extends AbstractDao
{
    protected string $model = MerchantPricePlan::class;

    /**
     * 一个商户的调价计划：待生效的在前（按生效时间），其余按生效时间倒序。
     *
     * @return array{data: list<MerchantPricePlan>, total: int}
     */
    public function pageForMerchant(int $merchantId, ?string $status, int $page, int $perPage): array
    {
        $builder = $this->newQuery()->where('merchant_id', $merchantId)->when($status !== null, static fn ($q) => $q->where('status', $status));
        $total = (clone $builder)->count();
        $rows = $builder
            ->orderByRaw('status = ? desc', [MerchantPricePlan::STATUS_PENDING])
            ->orderByRaw('case when status = ? then effective_at end asc', [MerchantPricePlan::STATUS_PENDING])
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()->all();

        return ['data' => $rows, 'total' => $total];
    }

    public function findForMerchant(int $merchantId, int $id): ?MerchantPricePlan
    {
        /* @var null|MerchantPricePlan */
        return $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)->first();
    }

    /**
     * 到点了还没执行的计划，先到期的先执行。
     *
     * @return list<int>
     */
    public function dueIds(string $now, int $limit): array
    {
        return $this->newQuery()
            ->where('status', MerchantPricePlan::STATUS_PENDING)
            ->where('effective_at', '<=', $now)
            ->orderBy('effective_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')->map(static fn ($v) => (int) $v)->all();
    }

    public function lockForUpdate(int $id): ?MerchantPricePlan
    {
        /* @var null|MerchantPricePlan */
        return $this->newQuery()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * 带条件改状态：只有还是 $from 时才改，返回是否改到了。
     *
     * @param array<string, mixed> $attrs
     */
    public function transition(int $id, string $from, string $to, array $attrs = []): bool
    {
        return $this->newQuery()->where('id', $id)->where('status', $from)->update(['status' => $to] + $attrs) === 1;
    }

    /**
     * 这些商户待生效的计划 id（商户后台显示即将生效的价格用）。
     *
     * @return list<int>
     */
    public function pendingIdsForMerchant(int $merchantId, string $after): array
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('status', MerchantPricePlan::STATUS_PENDING)
            ->where('effective_at', '>', $after)
            ->pluck('id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * @param list<int> $ids
     * @return array<int, MerchantPricePlan> id =>
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->newQuery()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }
}
