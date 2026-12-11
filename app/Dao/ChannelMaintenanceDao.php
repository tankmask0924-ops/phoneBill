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

use App\Model\ChannelMaintenance;
use Hyperf\Database\Model\Collection;

class ChannelMaintenanceDao extends AbstractDao
{
    protected string $model = ChannelMaintenance::class;

    public function find(int $id): ?ChannelMaintenance
    {
        return ChannelMaintenance::find($id);
    }

    /**
     * 还没结束的维护（含还没开始的）。
     *
     * @return list<array{supplier_id: int, operator: null|string, province: null|string, start_at: string, end_at: string}>
     */
    public function notEndedAt(string $now): array
    {
        return $this->newQuery()->where('end_at', '>', $now)->get()
            ->map(static fn (ChannelMaintenance $m) => [
                'supplier_id' => $m->supplier_id,
                'operator' => $m->operator,
                'province' => $m->province,
                'start_at' => $m->start_at->toDateTimeString(),
                'end_at' => $m->end_at->toDateTimeString(),
            ])->values()->all();
    }

    /**
     * 通道维护列表一页，新的在前。
     *
     * @param array<string, mixed> $filters supplier_id、state（active 维护中 / upcoming 还没开始 / ended 已结束，按 $now 判断）
     * @return array{0: Collection<int, ChannelMaintenance>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, string $now, int $page, int $perPage): array
    {
        $builder = $this->whereEach($this->newQuery(), $filters, ['supplier_id']);
        match ($filters['state'] ?? null) {
            'active' => $builder->where('start_at', '<=', $now)->where('end_at', '>', $now),
            'upcoming' => $builder->where('start_at', '>', $now),
            'ended' => $builder->where('end_at', '<=', $now),
            default => null,
        };

        return $this->paginateQuery($builder->orderByDesc('id'), $page, $perPage);
    }
}
