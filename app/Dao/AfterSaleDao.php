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
use App\Model\AfterSale;

class AfterSaleDao extends AbstractDao
{
    use FiltersLists;

    protected string $model = AfterSale::class;

    public function find(int $id): ?AfterSale
    {
        return AfterSale::find($id);
    }

    public function findForMerchant(int $merchantId, int $id): ?AfterSale
    {
        /* @var null|AfterSale */
        return $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)->first();
    }

    public function lockForUpdate(int $id): ?AfterSale
    {
        /* @var null|AfterSale */
        return $this->newQuery()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * 这笔订单没关闭的售后单，最多一张。
     */
    public function findOpenForOrder(int $orderId): ?AfterSale
    {
        /* @var null|AfterSale */
        return $this->newQuery()->where('open_order_id', $orderId)->first();
    }

    /**
     * @param list<int> $orderIds
     * @return array<int, int> 订单 id => 没关闭的售后单 id
     */
    public function openIdsByOrder(array $orderIds): array
    {
        return $orderIds === [] ? [] : $this->newQuery()->whereIn('open_order_id', $orderIds)->pluck('id', 'open_order_id')->all();
    }

    /**
     * 售后单列表一页，以及同样筛选条件下（不含状态）每个状态的数量（列表顶部的状态按钮用）。
     * 待处理的按等待最久的在前，其余最新的在前（$pendingFirst 为 false 时都是最新的在前）。
     *
     * @param array<string, mixed> $filters merchant_id / category_id（int）、keyword（平台 / 商户订单号，纯数字的也当售后单号）、
     *                                      mobiles（见 FiltersLists::whereMobiles()）、merchant_unread（true 只看商户未读的）、created_from / created_to
     * @return array{0: list<AfterSale>, 1: array{all: int, pending: int, replied: int, closed: int}} 这一页、各状态数量
     */
    public function listFiltered(array $filters, ?string $status, int $page, int $perPage, bool $pendingFirst = true): array
    {
        $builder = $this->newQuery();
        foreach (['merchant_id', 'category_id'] as $field) {
            if (isset($filters[$field])) {
                $builder->where($field, $filters[$field]);
            }
        }
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $builder->where(static fn ($q) => $q->where('order_no', $keyword)->orWhere('merchant_order_no', $keyword)
                ->when(ctype_digit($keyword) && strlen($keyword) < 12, static fn ($q) => $q->orWhere('id', (int) $keyword)));
        }
        if (! empty($filters['merchant_unread'])) {
            $builder->where('merchant_unread', true);
        }
        $this->whereMobiles($builder, $filters['mobiles'] ?? null);
        $this->whereCreatedBetween($builder, $filters);

        $rows = (clone $builder)->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status')->all();
        $counts = ['all' => 0];
        foreach (AfterSale::STATUSES as $s) {
            $counts[$s] = (int) ($rows[$s] ?? 0);
            $counts['all'] += $counts[$s];
        }
        if ($status !== null) {
            $builder->where('status', $status);
        }
        if ($pendingFirst && $status === AfterSale::STATUS_PENDING) {
            $builder->orderBy('pending_since')->orderBy('id');
        } else {
            $builder->orderByDesc('id');
        }

        return [$builder->forPage($page, $perPage)->get()->all(), $counts];
    }

    public function pendingCount(): int
    {
        return $this->newQuery()->where('status', AfterSale::STATUS_PENDING)->count();
    }

    /**
     * 商户有未读回复的售后单数。
     */
    public function unreadCount(int $merchantId): int
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('merchant_unread', true)->count();
    }

    /**
     * 商户看过了：只有看到的还是最后一条消息才清未读，刚到的回复不会被一起清掉。
     */
    public function markRead(int $merchantId, int $id, int $lastMessageId): void
    {
        $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)
            ->where('last_message_id', '<=', $lastMessageId)
            ->update(['merchant_unread' => false]);
    }
}
