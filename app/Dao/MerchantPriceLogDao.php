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

use App\Model\MerchantPriceLog;

class MerchantPriceLogDao extends AbstractDao
{
    protected string $model = MerchantPriceLog::class;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function insertMany(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->newQuery()->insert($chunk);
        }
    }

    /**
     * 后台「调价记录」：一个商户的调价记录，新的在前。
     *
     * @return array{data: list<MerchantPriceLog>, total: int}
     */
    public function pageForMerchant(int $merchantId, ?int $productId, ?string $operator, int $page, int $perPage): array
    {
        $builder = $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->when($productId !== null, static fn ($q) => $q->where('product_id', $productId))
            ->when($operator !== null, static fn ($q) => $q->where('operator', $operator));
        $total = (clone $builder)->count();

        return ['data' => $builder->orderByDesc('id')->forPage($page, $perPage)->get()->all(), 'total' => $total];
    }

    /**
     * 价格走势：$from 之前最后一条（起点价格）和 $from 之后的全部，按时间先后。
     *
     * @return list<MerchantPriceLog>
     */
    public function trend(int $merchantId, int $productId, string $operator, string $from): array
    {
        $base = fn () => $this->newQuery()->where('merchant_id', $merchantId)->where('product_id', $productId)->where('operator', $operator);
        $before = $base()->where('created_at', '<', $from)->orderByDesc('created_at')->orderByDesc('id')->first();
        $after = $base()->where('created_at', '>=', $from)->orderBy('created_at')->orderBy('id')->get()->all();

        return $before === null ? $after : [$before, ...$after];
    }
}
