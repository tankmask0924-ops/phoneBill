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
use App\Model\AfterSaleMessage;
use Hyperf\Database\Model\Builder;

class AfterSaleMessageDao extends AbstractDao
{
    use FiltersLists;

    protected string $model = AfterSaleMessage::class;

    /**
     * 一张售后单的消息，按先后。
     *
     * @return list<AfterSaleMessage>
     */
    public function forAfterSale(int $afterSaleId, bool $withNotes): array
    {
        return $this->newQuery()->where('after_sale_id', $afterSaleId)
            ->when(! $withNotes, static fn ($q) => $q->where('type', '!=', AfterSaleMessage::TYPE_NOTE))
            ->orderBy('id')->get()->all();
    }

    /**
     * 退款记录按订单汇总，最近退款的在前：次数、金额、最近退款时间、最近的售后单。
     *
     * @param array<string, mixed> $filters 见 refundsQuery()
     * @return list<array{order_id: int, after_sale_id: int, refund_count: int, refund_amount: string, last_refund_at: string}>
     */
    public function refundsByOrder(array $filters, int $page, int $perPage): array
    {
        return $this->refundsQuery($filters)->selectRaw('after_sales.order_id, max(after_sales.id) as after_sale_id, count(*) as refund_count,
                sum(after_sale_messages.amount) as refund_amount, max(after_sale_messages.created_at) as last_refund_at, max(after_sale_messages.id) as last_id')
            ->groupBy('after_sales.order_id')
            ->orderByDesc('last_id')
            ->forPage($page, $perPage)->toBase()->get()
            ->map(static fn ($r) => [
                'order_id' => (int) $r->order_id,
                'after_sale_id' => (int) $r->after_sale_id,
                'refund_count' => (int) $r->refund_count,
                'refund_amount' => bcadd((string) $r->refund_amount, '0', 2),
                'last_refund_at' => (string) $r->last_refund_at,
            ])->all();
    }

    /**
     * 筛选条件下退款的订单数、次数、金额合计。
     *
     * @param array<string, mixed> $filters 见 refundsQuery()
     * @return array{order_count: int, refund_count: int, refund_amount: string}
     */
    public function refundSummary(array $filters): array
    {
        $row = $this->refundsQuery($filters)->selectRaw('count(distinct after_sales.order_id) as order_count, count(*) as refund_count, coalesce(sum(after_sale_messages.amount), 0) as refund_amount')
            ->toBase()->first();

        return [
            'order_count' => (int) $row->order_count,
            'refund_count' => (int) $row->refund_count,
            'refund_amount' => bcadd((string) $row->refund_amount, '0', 2),
        ];
    }

    public function countForAfterSale(int $afterSaleId): int
    {
        return $this->newQuery()->where('after_sale_id', $afterSaleId)->count();
    }

    /**
     * 退款记录联查售后单（字段要带表名：两张表有同名字段），按筛选条件筛好。
     *
     * @param array<string, mixed> $filters keyword（平台 / 商户订单号，纯数字的也当售后单号）、mobiles、merchant_id / supplier_id（int）、
     *                                      created_from / created_to（按退款时间，Y-m-d H:i:s）
     */
    private function refundsQuery(array $filters): Builder
    {
        $builder = $this->newQuery()->join('after_sales', 'after_sales.id', '=', 'after_sale_messages.after_sale_id')
            ->where('after_sale_messages.type', AfterSaleMessage::TYPE_REFUND);
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $builder->where(static fn ($q) => $q->where('after_sales.order_no', $keyword)->orWhere('after_sales.merchant_order_no', $keyword)
                ->when(ctype_digit($keyword) && strlen($keyword) < 12, static fn ($q) => $q->orWhere('after_sales.id', (int) $keyword)));
        }
        $this->whereMobiles($builder, $filters['mobiles'] ?? null, 'after_sales.mobile');
        if (isset($filters['merchant_id'])) {
            $builder->where('after_sales.merchant_id', $filters['merchant_id']);
        }
        if (isset($filters['supplier_id'])) {
            $supplierId = $filters['supplier_id'];
            $builder->whereExists(static fn ($q) => $q->from('orders')->selectRaw('1')->whereColumn('orders.id', 'after_sales.order_id')->where('orders.supplier_id', $supplierId));
        }
        $this->whereCreatedBetween($builder, $filters, 'after_sale_messages.created_at');

        return $builder;
    }
}
