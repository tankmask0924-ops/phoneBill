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

namespace App\Controller\Admin;

use App\Annotation\RequiresPermission;
use App\Controller\AbstractController;
use App\Middleware\AdminAuthMiddleware;
use App\Middleware\AdminPermissionMiddleware;
use App\Model\AdminUser;
use App\Network\ClientIpResolver;
use App\Service\Admin\AnnouncementAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\DeleteMapping;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 商户中心 - 公告，规则见 AnnouncementAdminService。
 */
#[Controller(prefix: '/admin/announcements')]
#[Middleware(AdminAuthMiddleware::class)]
#[Middleware(AdminPermissionMiddleware::class)]
class AnnouncementController extends AbstractController
{
    #[Inject]
    protected AnnouncementAdminService $announcementService;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[RequiresPermission('announcement.manage')]
    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->announcementService->list($this->request->all());
    }

    #[RequiresPermission('announcement.manage')]
    #[GetMapping(path: 'merchant-options')]
    public function merchantOptions(): array
    {
        return $this->announcementService->merchantOptions();
    }

    #[RequiresPermission('announcement.manage')]
    #[PostMapping(path: '')]
    public function store(): array
    {
        return $this->announcementService->create($this->admin(), $this->request->all(), $this->clientIp());
    }

    #[RequiresPermission('announcement.manage')]
    #[PutMapping(path: '{id:\d+}')]
    public function update(int $id): array
    {
        return $this->announcementService->update($this->admin(), $id, $this->request->all(), $this->clientIp());
    }

    #[RequiresPermission('announcement.manage')]
    #[PostMapping(path: '{id:\d+}/status')]
    public function changeStatus(int $id): array
    {
        return $this->announcementService->changeStatus($this->admin(), $id, $this->request->input('status'), $this->clientIp());
    }

    #[RequiresPermission('announcement.manage')]
    #[DeleteMapping(path: '{id:\d+}')]
    public function destroy(int $id): array
    {
        $this->announcementService->delete($this->admin(), $id, $this->clientIp());

        return ['success' => true];
    }

    #[RequiresPermission('announcement.manage')]
    #[GetMapping(path: '{id:\d+}/reads')]
    public function reads(int $id): array
    {
        return $this->announcementService->reads($id);
    }

    private function admin(): AdminUser
    {
        /* @var AdminUser */
        return $this->request->getAttribute('admin');
    }

    private function clientIp(): ?string
    {
        return $this->clientIpResolver->resolve($this->request);
    }
}
