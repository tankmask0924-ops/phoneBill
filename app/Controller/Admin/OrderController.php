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
use App\Service\Admin\OrderAdminService;
use App\Service\Admin\OrderHandlingAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Psr\Http\Message\ResponseInterface;

/**
 * 订单中心，规则见 OrderAdminService（列表、详情、导出）和 OrderHandlingAdminService（人工处理）。
 */
#[Controller(prefix: '/admin/orders')]
class OrderController extends AbstractController
{
    #[Inject]
    protected OrderAdminService $orderAdminService;

    #[Inject]
    protected OrderHandlingAdminService $handlingService;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.view')]
    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->orderAdminService->list($this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.view')]
    #[GetMapping(path: 'summary')]
    public function summary(): array
    {
        return $this->orderAdminService->summary($this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.view')]
    #[GetMapping(path: 'filter-options')]
    public function filterOptions(): array
    {
        return $this->orderAdminService->filterOptions();
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.view')]
    #[GetMapping(path: 'export')]
    public function export(): ResponseInterface
    {
        $csv = $this->orderAdminService->exportCsv($this->request->all());

        return $this->response->raw($csv)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="orders-' . date('YmdHis') . '.csv"');
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.view')]
    #[GetMapping(path: '{id:\d+}')]
    public function show(int $id): array
    {
        return $this->orderAdminService->detail($id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: '{id:\d+}/query')]
    public function query(int $id): array
    {
        return $this->handlingService->query($this->admin(), $id, $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: '{id:\d+}/success')]
    public function confirmSuccess(int $id): array
    {
        return $this->handlingService->confirmSuccess($this->admin(), $id, $this->request->input('remark'), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: '{id:\d+}/fail')]
    public function confirmFailed(int $id): array
    {
        return $this->handlingService->confirmFailed($this->admin(), $id, $this->request->input('remark'), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.reverse')]
    #[PostMapping(path: '{id:\d+}/reverse')]
    public function reverse(int $id): array
    {
        return $this->handlingService->reverse($this->admin(), $id, $this->request->input('remark'), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: '{id:\d+}/notify')]
    public function manualNotify(int $id): array
    {
        return $this->handlingService->manualNotify($this->admin(), $id, $this->request->input('result'), $this->request->input('remark'), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: 'batch-query')]
    public function batchQuery(): array
    {
        return $this->handlingService->batchQuery($this->admin(), $this->request->input('ids'), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: 'batch-notify')]
    public function batchManualNotify(): array
    {
        return $this->handlingService->batchManualNotify($this->admin(), $this->request->input('ids'), $this->request->input('result'), $this->request->input('remark'), $this->clientIp());
    }

    /**
     * 撤单：向上游申请撤单（没提交出去的直接失败退款），不受商品分类撤单开关限制。
     */
    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: '{id:\d+}/cancel')]
    public function cancel(int $id): array
    {
        return $this->handlingService->cancel($this->admin(), $id, $this->request->input('remark'), $this->clientIp());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[GetMapping(path: '{id:\d+}/resupply-options')]
    public function resupplyOptions(int $id): array
    {
        return $this->handlingService->resupplyOptions($id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: '{id:\d+}/resupply')]
    public function resupply(int $id): array
    {
        return $this->handlingService->resupply($this->admin(), $id, $this->request->input('supplier_product_id'), $this->request->input('remark'), $this->clientIp());
    }

    /**
     * 等待处理订单重新提交可选的供应商商品（全部启用中的）。
     */
    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[GetMapping(path: 'resubmit-options')]
    public function resubmitOptions(): array
    {
        return $this->handlingService->resubmitOptions();
    }

    /**
     * 批量重新提交等待处理订单：都提交给同一个供应商商品，只能是同一面值的订单。
     */
    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('order.manage')]
    #[PostMapping(path: 'batch-resupply')]
    public function batchResupply(): array
    {
        return $this->handlingService->batchResupply($this->admin(), $this->request->input('ids'), $this->request->input('supplier_product_id'), $this->request->input('remark'), $this->clientIp());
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
