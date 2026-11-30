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

namespace HyperfTest\Cases\Admin;

use App\Model\Announcement;
use App\Model\AnnouncementMerchant;
use App\Model\AnnouncementRead;
use App\Model\Merchant;
use App\Model\MerchantUser;
use HyperfTest\HttpTestCase;

/**
 * 商户公告：发给全部 / 指定商户，商户后台按账号记已读，重新提醒后再弹，下线、删除后看不到。
 *
 * @internal
 * @coversNothing
 */
class AnnouncementTest extends HttpTestCase
{
    use CreatesAdmins;
    use CreatesCatalog;

    private const PASSWORD = 'correct-password';

    private array $announcementIds = [];

    protected function tearDown(): void
    {
        AnnouncementRead::whereIn('announcement_id', $this->announcementIds)->delete();
        AnnouncementMerchant::whereIn('announcement_id', $this->announcementIds)->delete();
        Announcement::withTrashed()->whereIn('id', $this->announcementIds)->forceDelete();
        $this->cleanUpCatalog();
        $this->cleanUpAdmins();
        parent::tearDown();
    }

    public function testPublishReadRenotifyAndOffline()
    {
        $admin = $this->loginAs($this->createAdminWithPermissions(['announcement.manage']));
        $a = $this->createMerchant();
        $b = $this->createMerchant();
        $c = $this->createMerchant();
        $a1 = $this->merchantLogin($a);
        $a2 = $this->merchantLogin($a);
        $bToken = $this->merchantLogin($b);
        $cToken = $this->merchantLogin($c);

        foreach ([
            ['title' => '', 'content' => 'x', 'audience' => 'all'],
            ['title' => 't', 'content' => '', 'audience' => 'all'],
            ['title' => 't', 'content' => 'x', 'audience' => 'some'],
            ['title' => 't', 'content' => 'x', 'audience' => 'selected', 'merchant_ids' => []],
            ['title' => 't', 'content' => 'x', 'audience' => 'selected', 'merchant_ids' => [$a->id, 999999999]],
        ] as $invalid) {
            $this->assertSame(422, $this->jsonRequest('POST', '/admin/announcements', $admin, $invalid)->getStatusCode(), json_encode($invalid));
        }

        $selected = $this->create($admin, ['title' => $this->uniq('指定'), 'content' => "第一行\n第二行", 'audience' => 'selected', 'merchant_ids' => [$a->id, $b->id]]);
        $this->assertSame([$a->id, $b->id], $selected['merchant_ids']);
        $this->assertSame([2, 0, 'published'], [$selected['target_count'], $selected['read_count'], $selected['status']]);
        $all = $this->create($admin, ['title' => $this->uniq('全部'), 'content' => '全部商户都看得到', 'audience' => 'all']);
        $draft = $this->create($admin, ['title' => $this->uniq('草稿'), 'content' => '还没发', 'audience' => 'all', 'status' => 'offline']);
        $mine = [$selected['id'], $all['id'], $draft['id']];

        $unread = fn (?string $token) => array_values(array_intersect(array_column($this->body($this->jsonRequest('GET', '/merchant/announcements/unread', $token)), 'id'), $mine));
        $this->assertSame([$all['id'], $selected['id']], $unread($a1), '新的在前，下线的不弹');
        $this->assertSame([$all['id']], $unread($cToken), '没指定的商户只看到全部商户的');
        $this->assertSame("第一行\n第二行", array_column($this->body($this->jsonRequest('GET', '/merchant/announcements/unread', $a1)), 'content', 'id')[$selected['id']]);

        // 按账号记已读：a1 读了，a2 还要弹
        $this->assertSame(200, $this->jsonRequest('POST', "/merchant/announcements/{$selected['id']}/read", $a1)->getStatusCode());
        $this->assertSame(200, $this->jsonRequest('POST', "/merchant/announcements/{$selected['id']}/read", $a1)->getStatusCode(), '重复点不报错');
        $this->assertSame([$all['id']], $unread($a1));
        $this->assertSame([$all['id'], $selected['id']], $unread($a2));
        $this->assertSame(404, $this->jsonRequest('POST', "/merchant/announcements/{$selected['id']}/read", $cToken)->getStatusCode(), '没发给的不能读');
        $this->assertSame(404, $this->jsonRequest('POST', "/merchant/announcements/{$draft['id']}/read", $a1)->getStatusCode());
        $list = array_column($this->body($this->jsonRequest('GET', '/merchant/announcements', $a1))['data'], 'read', 'id');
        $this->assertTrue($list[$selected['id']]);
        $this->assertFalse($list[$all['id']]);

        $reads = $this->body($this->jsonRequest('GET', "/admin/announcements/{$selected['id']}/reads", $admin));
        $byMerchant = array_column($reads['merchants'], null, 'merchant_id');
        $this->assertSame([1, 0], [$byMerchant[$a->id]['read_count'], $byMerchant[$b->id]['read_count']]);
        $this->assertCount(2, $byMerchant[$a->id]['users']);
        $this->assertSame(1, $this->find($admin, $selected['id'])['read_count']);

        // 编辑不勾重新提醒：读过的不再弹；勾了：再弹一次
        $edit = ['title' => $selected['title'], 'content' => '改过的内容', 'audience' => 'selected', 'merchant_ids' => [$a->id]];
        $this->assertSame(200, $this->jsonRequest('PUT', "/admin/announcements/{$selected['id']}", $admin, $edit)->getStatusCode());
        $this->assertSame([$all['id']], $unread($a1));
        $this->assertSame([$all['id']], $unread($bToken), '去掉 b 之后 b 看不到了');
        $renotified = $this->body($this->jsonRequest('PUT', "/admin/announcements/{$selected['id']}", $admin, $edit + ['renotify' => true]));
        $this->assertSame([2, 0], [$renotified['version'], $renotified['read_count']]);
        $this->assertSame([$all['id'], $selected['id']], $unread($a1));

        // 下线、删除后看不到；重新发布又能看到
        $this->assertSame('offline', $this->body($this->jsonRequest('POST', "/admin/announcements/{$all['id']}/status", $admin, ['status' => 'offline']))['status']);
        $this->assertSame([$selected['id']], $unread($a1));
        $this->assertSame([], $unread($cToken));
        $this->assertSame('published', $this->body($this->jsonRequest('POST', "/admin/announcements/{$draft['id']}/status", $admin, ['status' => 'published']))['status']);
        $this->assertNotNull($this->find($admin, $draft['id'])['published_at']);
        $this->assertSame(200, $this->jsonRequest('DELETE', "/admin/announcements/{$draft['id']}", $admin)->getStatusCode());
        $this->assertNotNull(Announcement::withTrashed()->find($draft['id']), '软删除');
        $this->assertSame([], $unread($cToken));
        $this->assertSame(404, $this->jsonRequest('GET', "/admin/announcements/{$draft['id']}/reads", $admin)->getStatusCode());

        $this->assertSame(403, $this->jsonRequest('GET', '/admin/announcements', $this->loginAs($this->createAdminWithPermissions(['merchant.view'])))->getStatusCode());
        $this->assertContains($a->id, array_column($this->body($this->jsonRequest('GET', '/admin/announcements/merchant-options', $admin)), 'id'));
    }

    public function testListWithNoMatches()
    {
        $admin = $this->loginAs($this->createAdminWithPermissions(['announcement.manage']));
        $response = $this->jsonRequest('GET', '/admin/announcements?keyword=' . $this->uniq('none_'), $admin);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->body($response)['data']);
    }

    /**
     * @return array<string, mixed>
     */
    private function create(string $token, array $data): array
    {
        $response = $this->jsonRequest('POST', '/admin/announcements', $token, $data);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->body($response);
        $this->announcementIds[] = $body['id'];

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function find(string $token, int $id): array
    {
        $title = Announcement::withTrashed()->find($id)->title;

        return array_column($this->body($this->jsonRequest('GET', '/admin/announcements?keyword=' . urlencode($title), $token))['data'], null, 'id')[$id];
    }

    private function merchantLogin(Merchant $merchant): ?string
    {
        $user = MerchantUser::create([
            'merchant_id' => $merchant->id,
            'username' => $this->uniq('mu_'),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ]);
        $response = $this->client->request('POST', '/merchant/auth/login', [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => ['username' => $user->username, 'password' => self::PASSWORD],
        ]);

        return $this->body($response)['token'] ?? null;
    }
}
