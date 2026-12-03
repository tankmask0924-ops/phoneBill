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

use App\Model\AfterSale;
use Hyperf\Database\Model\Builder;

class AfterSaleDao extends AbstractDao
{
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
     * 筛选条件下（不含状态条件）每个状态的数量，列表顶部的状态按钮用。
     *
     * @return array{all: int, pending: int, replied: int, closed: int}
     */
    public function statusCounts(Builder $builder): array
    {
        $rows = (clone $builder)->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status')->all();
        $counts = ['all' => 0];
        foreach (AfterSale::STATUSES as $status) {
            $counts[$status] = (int) ($rows[$status] ?? 0);
            $counts['all'] += $counts[$status];
        }

        return $counts;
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
