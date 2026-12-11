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

use App\Dao\Concerns\FiltersLists;
use App\Model\MerchantBalanceLog;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;

class MerchantBalanceLogDao extends AbstractDao
{
    use FiltersLists;

    protected string $model = MerchantBalanceLog::class;

    /**
     * [$from, $to) 每个商户的加款合计和笔数（商户对账单用）。
     *
     * @return array<int, array{amount: string, count: int}> 商户 id =>
     */
    public function rechargeTotals(string $from, string $to): array
    {
        return $this->totalsOf(MerchantBalanceLog::TYPE_RECHARGE, $from, $to);
    }

    /**
     * [$from, $to) 每个商户的售后退款合计和笔数（商户对账单用）。
     *
     * @return array<int, array{amount: string, count: int}> 商户 id =>
     */
    public function afterSaleRefundTotals(string $from, string $to): array
    {
        return $this->totalsOf(MerchantBalanceLog::TYPE_AFTER_SALE_REFUND, $from, $to);
    }

    /**
     * [$from, $to) 有售后退款的订单 id（去重）。
     *
     * @return list<int>
     */
    public function afterSaleRefundOrderIds(string $from, string $to): array
    {
        return $this->newQuery()
            ->where('type', MerchantBalanceLog::TYPE_AFTER_SALE_REFUND)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->whereNotNull('order_id')
            ->distinct()->pluck('order_id')->all();
    }

    /**
     * 一个商户在 [$from, $to) 的加款流水，按时间先后。
     *
     * @return list<MerchantBalanceLog>
     */
    public function rechargesForMerchant(int $merchantId, string $from, string $to): array
    {
        return $this->logsOf(MerchantBalanceLog::TYPE_RECHARGE, $merchantId, $from, $to);
    }

    /**
     * 一个商户在 [$from, $to) 的售后退款流水，按时间先后。
     *
     * @return list<MerchantBalanceLog>
     */
    public function afterSaleRefundsForMerchant(int $merchantId, string $from, string $to): array
    {
        return $this->logsOf(MerchantBalanceLog::TYPE_AFTER_SALE_REFUND, $merchantId, $from, $to);
    }

    /**
     * 一笔订单的资金流水（扣款、退款等），按先后；传了商户 id 时只看这个商户的。
     *
     * @return Collection<int, MerchantBalanceLog>
     */
    public function forOrder(int $orderId, ?int $merchantId = null): Collection
    {
        return $this->newQuery()
            ->when($merchantId !== null, static fn ($q) => $q->where('merchant_id', $merchantId))
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->get();
    }

    /**
     * 资金流水列表（管理后台、商户后台）一页，新的在前。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @return array{0: Collection<int, MerchantBalanceLog>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        return $this->paginateQuery($this->filteredQuery($filters)->orderByDesc('id'), $page, $perPage);
    }

    /**
     * @param array<string, mixed> $filters 见 filteredQuery()
     */
    public function countFiltered(array $filters): int
    {
        return $this->filteredQuery($filters)->count();
    }

    /**
     * 筛选出的流水按 id 从大到小分批处理（导出）。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @param callable(Collection<int, MerchantBalanceLog>): mixed $callback
     */
    public function chunkFiltered(array $filters, int $size, callable $callback): void
    {
        $this->filteredQuery($filters)->chunkByIdDesc($size, $callback);
    }

    /**
     * @return array<int, array{amount: string, count: int}> 商户 id =>
     */
    private function totalsOf(string $type, string $from, string $to): array
    {
        $result = [];
        $rows = $this->newQuery()
            ->where('type', $type)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->groupBy('merchant_id')
            ->selectRaw('merchant_id, sum(amount) as amount, count(*) as cnt')
            ->toBase()->get();
        foreach ($rows as $row) {
            $result[(int) $row->merchant_id] = ['amount' => bcadd((string) $row->amount, '0', 2), 'count' => (int) $row->cnt];
        }

        return $result;
    }

    /**
     * @return list<MerchantBalanceLog>
     */
    private function logsOf(string $type, int $merchantId, string $from, string $to): array
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('type', $type)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->orderBy('id')
            ->get()->all();
    }

    /**
     * 资金流水列表的筛选，值由 Service 解析好：merchant_id / order_id（int）、order_ids（list<int>，按订单号查到的订单）、
     * type、created_from / created_to（Y-m-d H:i:s）。
     *
     * @param array<string, mixed> $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $builder = $this->newQuery();
        foreach (['merchant_id', 'order_id', 'type'] as $field) {
            if (isset($filters[$field])) {
                $builder->where($field, $filters[$field]);
            }
        }
        if (isset($filters['order_ids'])) {
            $builder->whereIn('order_id', $filters['order_ids']);
        }
        $this->whereCreatedBetween($builder, $filters);

        return $builder;
    }
}
