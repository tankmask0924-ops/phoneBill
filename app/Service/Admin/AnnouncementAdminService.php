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

namespace App\Service\Admin;

use App\Dao\AdminOperationLogDao;
use App\Dao\AdminUserDao;
use App\Dao\AnnouncementDao;
use App\Dao\MerchantDao;
use App\Dao\MerchantUserDao;
use App\Model\AdminUser;
use App\Model\Announcement;
use App\Model\AnnouncementRead;
use App\Model\MerchantUser;
use App\Service\AbstractService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户中心 - 公告（docs/project.md 4.6「公告」）。
 *
 * - 发给全部商户（含以后新建的）或指定商户（可多选）；内容是纯文本，保留换行；
 * - 已发布的商户后台登录后弹窗，每个账号点「我知道了」后不再弹；编辑时勾「重新提醒」，已读的人会再弹一次；
 * - 可以下线（商户看不到了）、重新发布；删除是软删除；
 * - 新建、编辑、上下线、删除都记操作日志。
 */
class AnnouncementAdminService extends AbstractService
{
    private const MODULE = 'announcement';

    private const MAX_PER_PAGE = 100;

    private const MAX_CONTENT = 5000;

    #[Inject]
    protected AnnouncementDao $announcementDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected MerchantUserDao $merchantUserDao;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @param array<string, mixed> $query keyword / status / page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $keyword = trim(is_string($query['keyword'] ?? null) ? $query['keyword'] : '');
        $status = in_array($query['status'] ?? null, [Announcement::STATUS_PUBLISHED, Announcement::STATUS_OFFLINE], true) ? $query['status'] : null;
        $result = $this->announcementDao->adminPage($keyword === '' ? null : $keyword, $status, $page, $perPage);

        return [
            'data' => $this->formatMany($result['data']),
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 发公告时选商户。
     *
     * @return list<array{id: int, name: string, status: string}>
     */
    public function merchantOptions(): array
    {
        return $this->merchantDao->options();
    }

    /**
     * @param array<string, mixed> $data title / content / audience / merchant_ids / status
     * @return array<string, mixed>
     */
    public function create(AdminUser $operator, array $data, ?string $ip): array
    {
        $attrs = $this->validate($data);
        $status = $this->status($data['status'] ?? Announcement::STATUS_PUBLISHED);
        $announcement = Db::transaction(function () use ($operator, $attrs, $status, $ip) {
            /** @var Announcement $announcement */
            $announcement = $this->announcementDao->create([
                'title' => $attrs['title'],
                'content' => $attrs['content'],
                'audience' => $attrs['audience'],
                'status' => $status,
                'version' => 1,
                'admin_user_id' => $operator->id,
                'published_at' => $status === Announcement::STATUS_PUBLISHED ? date('Y-m-d H:i:s') : null,
            ]);
            $this->announcementDao->replaceMerchants($announcement->id, $attrs['merchant_ids']);
            $after = $this->formatMany([$announcement])[0];
            $this->operationLogDao->record($operator->id, self::MODULE, 'create_announcement', 'announcement', $announcement->id, null, $after, $ip);

            return $announcement;
        });

        return $this->formatMany([$this->findOrFail($announcement->id)])[0];
    }

    /**
     * @param array<string, mixed> $data title / content / audience / merchant_ids / renotify（重新提醒，已读的再弹一次）
     * @return array<string, mixed>
     */
    public function update(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $announcement = $this->findOrFail($id);
        $attrs = $this->validate($data);
        $renotify = filter_var($data['renotify'] ?? false, FILTER_VALIDATE_BOOLEAN);
        Db::transaction(function () use ($operator, $announcement, $attrs, $renotify, $ip) {
            $before = $this->formatMany([$announcement])[0];
            $update = ['title' => $attrs['title'], 'content' => $attrs['content'], 'audience' => $attrs['audience']];
            if ($renotify) {
                $update['version'] = $announcement->version + 1;
                if ($announcement->status === Announcement::STATUS_PUBLISHED) {
                    $update['published_at'] = date('Y-m-d H:i:s');
                }
            }
            $this->announcementDao->update($announcement->id, $update);
            $this->announcementDao->replaceMerchants($announcement->id, $attrs['merchant_ids']);
            $after = $this->formatMany([$this->findOrFail($announcement->id)])[0];
            $this->operationLogDao->record($operator->id, self::MODULE, 'update_announcement', 'announcement', $announcement->id, $before, $after + ['renotify' => $renotify], $ip);
        });

        return $this->formatMany([$this->findOrFail($id)])[0];
    }

    /**
     * 发布 / 下线。第一次发布时记发布时间。
     *
     * @return array<string, mixed>
     */
    public function changeStatus(AdminUser $operator, int $id, mixed $status, ?string $ip): array
    {
        $status = $this->status($status);
        $announcement = $this->findOrFail($id);
        if ($status !== $announcement->status) {
            $update = ['status' => $status];
            if ($status === Announcement::STATUS_PUBLISHED && $announcement->published_at === null) {
                $update['published_at'] = date('Y-m-d H:i:s');
            }
            $this->announcementDao->update($announcement->id, $update);
            $this->operationLogDao->record(
                $operator->id,
                self::MODULE,
                $status === Announcement::STATUS_PUBLISHED ? 'publish_announcement' : 'offline_announcement',
                'announcement',
                $announcement->id,
                ['status' => $announcement->status],
                ['status' => $status],
                $ip
            );
        }

        return $this->formatMany([$this->findOrFail($id)])[0];
    }

    /**
     * 软删除，商户那边立即看不到。
     */
    public function delete(AdminUser $operator, int $id, ?string $ip): void
    {
        $announcement = $this->findOrFail($id);
        $before = $this->formatMany([$announcement])[0];
        $this->announcementDao->delete($announcement->id);
        $this->operationLogDao->record($operator->id, self::MODULE, 'delete_announcement', 'announcement', $announcement->id, $before, null, $ip);
    }

    /**
     * 已读情况：发给的每个商户、每个后台账号有没有读过当前版本。
     *
     * @return array{version: int, merchants: list<array<string, mixed>>}
     */
    public function reads(int $id): array
    {
        $announcement = $this->findOrFail($id);
        $merchantIds = $announcement->audience === Announcement::AUDIENCE_ALL
            ? array_column($this->merchantDao->options(), 'id')
            : $this->merchantDao->existingIds($this->announcementDao->merchantIdsFor([$announcement->id])[$announcement->id] ?? []);
        $names = $this->merchantDao->namesWithTrashed($merchantIds);
        $reads = [];
        foreach ($this->announcementDao->readsFor($announcement->id, $announcement->version) as $read) {
            /* @var AnnouncementRead $read */
            $reads[$read->merchant_user_id] = $read->read_at->toDateTimeString();
        }
        $users = [];
        foreach ($this->merchantUserDao->forMerchants($merchantIds) as $user) {
            /* @var MerchantUser $user */
            $users[$user->merchant_id][] = [
                'id' => $user->id,
                'username' => $user->username,
                'real_name' => $user->real_name,
                'status' => $user->status,
                'read_at' => $reads[$user->id] ?? null,
            ];
        }

        return [
            'version' => $announcement->version,
            'merchants' => array_map(static fn (int $mid) => [
                'merchant_id' => $mid,
                'merchant_name' => $names[$mid] ?? "#{$mid}",
                'users' => $users[$mid] ?? [],
                'read_count' => count(array_filter($users[$mid] ?? [], static fn ($u) => $u['read_at'] !== null)),
            ], $merchantIds),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{title: string, content: string, audience: string, merchant_ids: list<int>}
     */
    private function validate(array $data): array
    {
        $title = trim(is_string($data['title'] ?? null) ? $data['title'] : '');
        if ($title === '' || mb_strlen($title) > 100) {
            throw new HttpException(422, '标题必填，最多 100 个字');
        }
        $content = trim(is_string($data['content'] ?? null) ? str_replace("\r\n", "\n", $data['content']) : '');
        if ($content === '' || mb_strlen($content) > self::MAX_CONTENT) {
            throw new HttpException(422, '内容必填，最多 ' . self::MAX_CONTENT . ' 个字');
        }
        $audience = $data['audience'] ?? null;
        if (! in_array($audience, [Announcement::AUDIENCE_ALL, Announcement::AUDIENCE_SELECTED], true)) {
            throw new HttpException(422, '发布范围只能是全部商户或指定商户');
        }
        $merchantIds = [];
        if ($audience === Announcement::AUDIENCE_SELECTED) {
            $raw = is_array($data['merchant_ids'] ?? null) ? $data['merchant_ids'] : [];
            $ids = array_values(array_unique(array_map('intval', array_filter($raw, 'is_numeric'))));
            $merchantIds = $this->merchantDao->existingIds($ids);
            sort($merchantIds);
            if ($merchantIds === [] || count($merchantIds) !== count($ids)) {
                throw new HttpException(422, $merchantIds === [] ? '请选择要发给哪些商户' : '有商户不存在或已删除');
            }
        }

        return ['title' => $title, 'content' => $content, 'audience' => $audience, 'merchant_ids' => $merchantIds];
    }

    private function status(mixed $status): string
    {
        if (! in_array($status, [Announcement::STATUS_PUBLISHED, Announcement::STATUS_OFFLINE], true)) {
            throw new HttpException(422, 'status 只能是 published 或 offline');
        }

        return $status;
    }

    private function findOrFail(int $id): Announcement
    {
        $announcement = $this->announcementDao->find($id);
        if ($announcement === null) {
            throw new HttpException(404, '公告不存在');
        }

        return $announcement;
    }

    /**
     * @param list<Announcement> $rows
     * @return list<array<string, mixed>>
     */
    private function formatMany(array $rows): array
    {
        $ids = array_map(static fn (Announcement $a) => $a->id, $rows);
        $merchantIds = $this->announcementDao->merchantIdsFor($ids);
        $names = $this->merchantDao->namesWithTrashed(array_values(array_unique(array_merge([], ...array_values($merchantIds)))));
        $readCounts = $this->announcementDao->readCounts(array_combine($ids, array_map(static fn (Announcement $a) => $a->version, $rows)) ?: []);
        $admins = $this->adminUserDao->namesFor(array_map(static fn (Announcement $a) => $a->admin_user_id, $rows));
        $allCount = null;

        return array_map(function (Announcement $a) use ($merchantIds, $names, $readCounts, $admins, &$allCount) {
            $selected = $merchantIds[$a->id] ?? [];
            if ($a->audience === Announcement::AUDIENCE_ALL) {
                $allCount ??= $this->merchantDao->countAll();
            }

            return [
                'id' => $a->id,
                'title' => $a->title,
                'content' => $a->content,
                'audience' => $a->audience,
                'merchant_ids' => $selected,
                'merchant_names' => array_map(static fn (int $id) => $names[$id] ?? "#{$id}", $selected),
                'target_count' => $a->audience === Announcement::AUDIENCE_ALL ? $allCount : count($selected),
                'read_count' => $readCounts[$a->id] ?? 0,
                'status' => $a->status,
                'version' => $a->version,
                'admin_name' => $admins[$a->admin_user_id] ?? null,
                'published_at' => $a->published_at?->toDateTimeString(),
                'created_at' => $a->created_at?->toDateTimeString(),
                'updated_at' => $a->updated_at?->toDateTimeString(),
            ];
        }, $rows);
    }
}
