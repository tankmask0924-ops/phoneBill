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

namespace App\Service\MerchantPortal;

use App\Dao\AnnouncementDao;
use App\Model\Announcement;
use App\Model\Merchant;
use App\Model\MerchantUser;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户后台的公告（docs/project.md 4.6「公告」）：能看到发给全部商户、或指定了自己的已发布公告；
 * 已读按账号记（同一个商户的每个账号各自弹一次），读的是当前版本，平台「重新提醒」后会再弹。
 */
class MerchantAnnouncementService extends AbstractService
{
    private const MAX_PER_PAGE = 50;

    /** 一次最多弹几条 */
    private const MAX_UNREAD = 20;

    #[Inject]
    protected AnnouncementDao $announcementDao;

    /**
     * @param array<string, mixed> $query page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(Merchant $merchant, MerchantUser $user, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $result = $this->announcementDao->pageVisibleTo($merchant->id, $page, $perPage);
        $read = $this->announcementDao->readVersions($user->id, array_map(static fn (Announcement $a) => $a->id, $result['data']));

        return [
            'data' => array_map(static fn (Announcement $a) => self::present($a) + ['read' => ($read[$a->id] ?? 0) >= $a->version], $result['data']),
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 还没读的（要弹窗的），新的在前。
     *
     * @return list<array<string, mixed>>
     */
    public function unread(Merchant $merchant, MerchantUser $user): array
    {
        return array_map(static fn (Announcement $a) => self::present($a), $this->announcementDao->unreadFor($merchant->id, $user->id, self::MAX_UNREAD));
    }

    public function markRead(Merchant $merchant, MerchantUser $user, int $id): void
    {
        /** @var null|Announcement $announcement */
        $announcement = $this->announcementDao->visibleTo($merchant->id)->where('id', $id)->first();
        if ($announcement === null) {
            throw new HttpException(404, '公告不存在');
        }
        $this->announcementDao->markRead($announcement->id, $merchant->id, $user->id, $announcement->version);
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(Announcement $a): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'content' => $a->content,
            'published_at' => $a->published_at?->toDateTimeString(),
        ];
    }
}
