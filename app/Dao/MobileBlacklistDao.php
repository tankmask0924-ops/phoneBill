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

use App\Model\MobileBlacklist;
use Hyperf\Database\Model\Collection;

class MobileBlacklistDao extends AbstractDao
{
    protected string $model = MobileBlacklist::class;

    public function find(int $id): ?MobileBlacklist
    {
        return MobileBlacklist::find($id);
    }

    public function contains(string $mobile): bool
    {
        return $this->newQuery()->where('mobile', $mobile)->exists();
    }

    /**
     * 分批取出全部号码。
     *
     * @param callable(list<string>): void $callback
     */
    public function eachMobileChunk(int $size, callable $callback): void
    {
        $this->newQuery()->select(['id', 'mobile'])->chunkById($size, static function ($rows) use ($callback) {
            $callback($rows->pluck('mobile')->all());
        });
    }

    /**
     * 其中已经在黑名单里的号码。
     *
     * @param list<string> $mobiles
     * @return list<string>
     */
    public function existingMobiles(array $mobiles): array
    {
        return $mobiles === [] ? [] : $this->newQuery()->whereIn('mobile', $mobiles)->pluck('mobile')->map(static fn ($v) => (string) $v)->all();
    }

    /**
     * 黑名单列表一页，新加的在前。
     *
     * @param array<string, mixed> $filters mobile_prefix（号码开头）
     * @return array{0: Collection<int, MobileBlacklist>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        $builder = $this->newQuery();
        if (isset($filters['mobile_prefix'])) {
            $builder->where('mobile', 'like', $filters['mobile_prefix'] . '%');
        }

        return $this->paginateQuery($builder->orderByDesc('id'), $page, $perPage);
    }
}
