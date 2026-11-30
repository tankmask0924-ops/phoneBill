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

use App\Model\MerchantPricePlanItem;

class MerchantPricePlanItemDao extends AbstractDao
{
    protected string $model = MerchantPricePlanItem::class;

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
     * @param list<int> $planIds
     * @return array<int, list<MerchantPricePlanItem>> plan_id => 调价项
     */
    public function forPlans(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }
        $result = [];
        foreach ($this->newQuery()->whereIn('plan_id', $planIds)->orderBy('id')->get() as $item) {
            $result[$item->plan_id][] = $item;
        }

        return $result;
    }
}
