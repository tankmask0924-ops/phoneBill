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

namespace App\Controller\Merchant;

use App\Controller\AbstractController;
use App\Middleware\MerchantAuthMiddleware;
use App\Model\Merchant;
use App\Model\MerchantUser;
use App\Service\MerchantPortal\MerchantAnnouncementService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 商户后台 - 公告，规则见 MerchantAnnouncementService。
 */
#[Controller(prefix: '/merchant/announcements')]
#[Middleware(MerchantAuthMiddleware::class)]
class AnnouncementController extends AbstractController
{
    #[Inject]
    protected MerchantAnnouncementService $announcementService;

    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->announcementService->list($this->merchant(), $this->user(), $this->request->all());
    }

    #[GetMapping(path: 'unread')]
    public function unread(): array
    {
        return $this->announcementService->unread($this->merchant(), $this->user());
    }

    #[PostMapping(path: '{id:\d+}/read')]
    public function read(int $id): array
    {
        $this->announcementService->markRead($this->merchant(), $this->user(), $id);

        return ['success' => true];
    }

    private function merchant(): Merchant
    {
        /* @var Merchant */
        return $this->request->getAttribute('merchant');
    }

    private function user(): MerchantUser
    {
        /* @var MerchantUser */
        return $this->request->getAttribute('merchant_user');
    }
}
