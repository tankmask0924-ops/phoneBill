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

use App\Model\Announcement;
use App\Model\AnnouncementMerchant;
use App\Model\AnnouncementRead;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Query\Builder as QueryBuilder;

/**
 * 公告和它的发布范围（announcement_merchants）、已读记录（announcement_reads）。
 */
class AnnouncementDao extends AbstractDao
{
    protected string $model = Announcement::class;

    public function find(int $id): ?Announcement
    {
        return Announcement::find($id);
    }

    /**
     * 后台列表，新的在前。
     *
     * @return array{data: list<Announcement>, total: int}
     */
    public function adminPage(?string $keyword, ?string $status, int $page, int $perPage): array
    {
        $builder = $this->newQuery()
            ->when($keyword !== null, static fn ($q) => $q->where('title', 'like', "%{$keyword}%"))
            ->when($status !== null, static fn ($q) => $q->where('status', $status));
        $total = (clone $builder)->count();

        return ['data' => $builder->orderByDesc('id')->forPage($page, $perPage)->get()->all(), 'total' => $total];
    }

    /**
     * @param list<int> $announcementIds
     * @return array<int, list<int>> 公告 id => 指定的商户 id
     */
    public function merchantIdsFor(array $announcementIds): array
    {
        if ($announcementIds === []) {
            return [];
        }
        $result = [];
        foreach (AnnouncementMerchant::whereIn('announcement_id', $announcementIds)->orderBy('id')->get() as $row) {
            $result[$row->announcement_id][] = $row->merchant_id;
        }

        return $result;
    }

    /**
     * @param list<int> $merchantIds
     */
    public function replaceMerchants(int $announcementId, array $merchantIds): void
    {
        AnnouncementMerchant::where('announcement_id', $announcementId)->delete();
        $rows = array_map(static fn (int $id) => ['announcement_id' => $announcementId, 'merchant_id' => $id], $merchantIds);
        foreach (array_chunk($rows, 500) as $chunk) {
            AnnouncementMerchant::insert($chunk);
        }
    }

    /**
     * 每条公告读过当前版本的账号数。
     *
     * @param array<int, int> $versions 公告 id => 当前版本
     * @return array<int, int> 公告 id => 已读账号数
     */
    public function readCounts(array $versions): array
    {
        if ($versions === []) {
            return [];
        }
        $result = [];
        $rows = AnnouncementRead::whereIn('announcement_id', array_keys($versions))
            ->selectRaw('announcement_id, version, count(*) as cnt')
            ->groupBy('announcement_id', 'version')
            ->toBase()->get();
        foreach ($rows as $row) {
            if ((int) $row->version >= ($versions[(int) $row->announcement_id] ?? PHP_INT_MAX)) {
                $result[(int) $row->announcement_id] = ($result[(int) $row->announcement_id] ?? 0) + (int) $row->cnt;
            }
        }

        return $result;
    }

    /**
     * 读过这条公告当前版本的记录。
     *
     * @return list<AnnouncementRead>
     */
    public function readsFor(int $announcementId, int $version): array
    {
        return AnnouncementRead::where('announcement_id', $announcementId)->where('version', '>=', $version)->orderBy('read_at')->get()->all();
    }

    /**
     * 这个商户能看到的公告：已发布、没删，发给全部商户或指定了这个商户。
     */
    public function visibleTo(int $merchantId): Builder
    {
        return $this->newQuery()
            ->where('status', Announcement::STATUS_PUBLISHED)
            ->where(static fn ($q) => $q->where('audience', Announcement::AUDIENCE_ALL)->orWhereExists(
                static fn (QueryBuilder $sub) => $sub->from('announcement_merchants')
                    ->whereColumn('announcement_merchants.announcement_id', 'announcements.id')
                    ->where('announcement_merchants.merchant_id', $merchantId)
            ));
    }

    /**
     * @return array{data: list<Announcement>, total: int}
     */
    public function pageVisibleTo(int $merchantId, int $page, int $perPage): array
    {
        $builder = $this->visibleTo($merchantId);
        $total = (clone $builder)->count();

        return ['data' => $builder->orderByDesc('published_at')->orderByDesc('id')->forPage($page, $perPage)->get()->all(), 'total' => $total];
    }

    /**
     * 这个账号还没读过当前版本的公告，新的在前。
     *
     * @return list<Announcement>
     */
    public function unreadFor(int $merchantId, int $merchantUserId, int $limit): array
    {
        return $this->visibleTo($merchantId)
            ->whereNotExists(static fn (QueryBuilder $sub) => $sub->from('announcement_reads')
                ->whereColumn('announcement_reads.announcement_id', 'announcements.id')
                ->where('announcement_reads.merchant_user_id', $merchantUserId)
                ->whereColumn('announcement_reads.version', '>=', 'announcements.version'))
            ->orderByDesc('published_at')->orderByDesc('id')
            ->limit($limit)
            ->get()->all();
    }

    /**
     * @param list<int> $announcementIds
     * @return array<int, int> 公告 id => 这个账号读过的版本
     */
    public function readVersions(int $merchantUserId, array $announcementIds): array
    {
        if ($announcementIds === []) {
            return [];
        }

        return AnnouncementRead::where('merchant_user_id', $merchantUserId)->whereIn('announcement_id', $announcementIds)
            ->pluck('version', 'announcement_id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * 记已读（读的是当前版本），重复读只更新版本和时间。
     */
    public function markRead(int $announcementId, int $merchantId, int $merchantUserId, int $version): void
    {
        $now = date('Y-m-d H:i:s');
        $updated = AnnouncementRead::where('announcement_id', $announcementId)->where('merchant_user_id', $merchantUserId)
            ->update(['version' => $version, 'read_at' => $now]);
        if ($updated === 0 && ! AnnouncementRead::where('announcement_id', $announcementId)->where('merchant_user_id', $merchantUserId)->exists()) {
            AnnouncementRead::insertOrIgnore([
                'announcement_id' => $announcementId,
                'merchant_id' => $merchantId,
                'merchant_user_id' => $merchantUserId,
                'version' => $version,
                'read_at' => $now,
            ]);
        }
    }
}
