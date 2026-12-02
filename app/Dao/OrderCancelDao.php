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

use App\Model\OrderCancel;
use Hyperf\Database\Model\Collection;

class OrderCancelDao extends AbstractDao
{
    protected string $model = OrderCancel::class;

    /**
     * @return Collection<int, OrderCancel>
     */
    public function forOrder(int $orderId): Collection
    {
        return $this->newQuery()->where('order_id', $orderId)->orderBy('id')->get();
    }
}
