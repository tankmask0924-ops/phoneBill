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
use App\Service\Admin\AfterSaleAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 售后中心 - 售后单，规则见 AfterSaleAdminService。
 */
#[Controller(prefix: '/admin/after-sales')]
class AfterSaleController extends AbstractController
{
    #[Inject]
    protected AfterSaleAdminService $afterSaleAdminService;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.view')]
    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->afterSaleAdminService->list($this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.view')]
    #[GetMapping(path: 'refund-orders')]
    public function refundOrders(): array
    {
        return $this->afterSaleAdminService->refundOrders($this->admin(), $this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.view')]
    #[GetMapping(path: 'filter-options')]
    public function filterOptions(): array
    {
        return $this->afterSaleAdminService->filterOptions();
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.view')]
    #[GetMapping(path: '{id:\d+}')]
    public function show(int $id): array
    {
        return $this->afterSaleAdminService->detail($this->admin(), $id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.manage')]
    #[PostMapping(path: 'images')]
    public function uploadImage(): array
    {
        return $this->afterSaleAdminService->uploadImage($this->admin(), $this->request->file('file'));
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.manage')]
    #[PostMapping(path: '{id:\d+}/reply')]
    public function reply(int $id): array
    {
        return $this->afterSaleAdminService->reply($this->admin(), $id, $this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.manage')]
    #[PostMapping(path: '{id:\d+}/note')]
    public function note(int $id): array
    {
        return $this->afterSaleAdminService->note($this->admin(), $id, $this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.manage')]
    #[PostMapping(path: '{id:\d+}/close')]
    public function close(int $id): array
    {
        return $this->afterSaleAdminService->close($this->admin(), $id, $this->request->all(), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('after_sale.refund')]
    #[PostMapping(path: '{id:\d+}/refund')]
    public function refund(int $id): array
    {
        return $this->afterSaleAdminService->refund($this->admin(), $id, $this->request->all(), $this->clientIp());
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
