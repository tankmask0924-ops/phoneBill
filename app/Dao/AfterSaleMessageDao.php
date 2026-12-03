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

use App\Model\AfterSaleMessage;

class AfterSaleMessageDao extends AbstractDao
{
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

    public function countForAfterSale(int $afterSaleId): int
    {
        return $this->newQuery()->where('after_sale_id', $afterSaleId)->count();
    }
}
