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

use App\Model\OrderNotifyLog;
use Hyperf\Database\Model\Collection;

class OrderNotifyLogDao extends AbstractDao
{
    protected string $model = OrderNotifyLog::class;

    /**
     * 一笔订单的通知商户记录，按先后。
     *
     * @return Collection<int, OrderNotifyLog>
     */
    public function forOrder(int $orderId): Collection
    {
        return $this->newQuery()->where('order_id', $orderId)->orderBy('id')->get();
    }
}
