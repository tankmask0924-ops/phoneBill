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
use App\Dao\AdminRolePermissionDao;
use App\Dao\AdminUserDao;
use App\Dao\AfterSaleDao;
use App\Dao\AfterSaleMessageDao;
use App\Dao\MerchantDao;
use App\Dao\MerchantUserDao;
use App\Dao\OrderDao;
use App\Model\AdminUser;
use App\Model\AfterSale;
use App\Model\AfterSaleMessage;
use App\Model\Order;
use App\Service\AbstractService;
use App\Service\AfterSale\AfterSaleRefundService;
use App\Service\AfterSale\AfterSaleService;
use App\Service\FiltersByDateRange;
use App\Service\FiltersByMobiles;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 售后中心 - 售后单（docs/project.md 4.8）：列表、详情、回复、内部备注、退款、关闭。
 *
 * - 看（after_sale.view）、处理（after_sale.manage：回复、备注、关闭）、退款（after_sale.refund）分开授权；
 * - 订单的成本和利润只给有退款权限或订单查看权限的管理员看；
 * - 退款只有这里一个入口，规则见 AfterSaleRefundService。
 */
class AfterSaleAdminService extends AbstractService
{
    use FiltersByDateRange;
    use FiltersByMobiles;
    use ValidatesAdminInput;

    private const MODULE = 'after_sale';

    private const MAX_PER_PAGE = 100;

    #[Inject]
    protected AfterSaleService $afterSaleService;

    #[Inject]
    protected AfterSaleRefundService $refundService;

    #[Inject]
    protected AfterSaleDao $afterSaleDao;

    #[Inject]
    protected AfterSaleMessageDao $messageDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected MerchantUserDao $merchantUserDao;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AdminRolePermissionDao $rolePermissionDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * 待处理的按等待最久的在前，其余最新的在前。
     *
     * @param array<string, mixed> $query keyword（平台 / 商户订单号、售后单号）/ mobile / merchant_id / category_id / status / created_from / created_to
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $builder = $this->afterSaleDao->newQuery();
        $keyword = trim(is_string($query['keyword'] ?? null) ? $query['keyword'] : '');
        if ($keyword !== '') {
            $builder->where(static fn ($q) => $q->where('order_no', $keyword)->orWhere('merchant_order_no', $keyword)
                ->when(ctype_digit($keyword) && strlen($keyword) < 12, static fn ($q) => $q->orWhere('id', (int) $keyword)));
        }
        $byMobile = $this->applyMobileFilter($builder, $query['mobile'] ?? null);
        foreach (['merchant_id', 'category_id'] as $field) {
            if (isset($query[$field]) && is_numeric($query[$field])) {
                $builder->where($field, (int) $query[$field]);
            }
        }
        $status = $query['status'] ?? null;
        $open = in_array($status, [AfterSale::STATUS_PENDING, AfterSale::STATUS_REPLIED], true);
        if (in_array($status, AfterSale::STATUSES, true)) {
            $builder->where('status', $status);
        }
        // 没关闭的不管多久都要能看到，免得漏处理
        $this->applyDateRange($builder, $query, $keyword !== '' || $byMobile || $open);
        $total = (clone $builder)->count();
        if ($status === AfterSale::STATUS_PENDING) {
            $builder->orderBy('pending_since')->orderBy('id');
        } else {
            $builder->orderByDesc('id');
        }
        $rows = $builder->forPage($page, $perPage)->get()->all();
        $merchants = $this->merchantNames($rows);
        $orderIds = array_map(static fn (AfterSale $s) => $s->order_id, $rows);
        $orders = $orderIds === [] ? [] : $this->orderDao->newQuery()->whereIn('id', $orderIds)->get(['id', 'status', 'sale_price', 'after_sale_refund'])->keyBy('id')->all();

        return [
            'data' => array_map(fn (AfterSale $s) => $this->format($s, $merchants) + [
                'order_status' => ($orders[$s->order_id] ?? null)?->status,
                'sale_price' => ($orders[$s->order_id] ?? null)?->sale_price,
                'after_sale_refund' => ($orders[$s->order_id] ?? null)?->after_sale_refund,
            ], $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 筛选下拉框：商户（含已删除的）。
     *
     * @return array{merchants: list<array<string, mixed>>}
     */
    public function filterOptions(): array
    {
        return ['merchants' => $this->merchantDao->optionsWithTrashed()];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(AdminUser $operator, int $id): array
    {
        $s = $this->findOrFail($id);
        $messages = $this->messageDao->forAfterSale($s->id, true);
        $names = $this->senderNames($messages);
        $order = $this->orderDao->find($s->order_id);

        return $this->format($s, $this->merchantNames([$s])) + [
            'order' => $order === null ? null : $this->presentOrder($operator, $order),
            'messages' => array_map(fn (AfterSaleMessage $m) => [
                'id' => $m->id,
                'type' => $m->type,
                'sender_type' => $m->sender_type,
                'sender_name' => $names[$m->sender_type][$m->sender_id] ?? null,
                'content' => $m->content,
                'image_count' => count($m->images ?? []),
                'image_urls' => $this->afterSaleService->imageUrls($m->images ?? []),
                'amount' => $m->amount,
                'created_at' => $m->created_at?->toDateTimeString(),
            ], $messages),
        ];
    }

    /**
     * @return array{key: string, url: string}
     */
    public function uploadImage(AdminUser $operator, mixed $file): array
    {
        return $this->afterSaleService->uploadImage(AfterSaleService::adminImageDir($operator->id), $file);
    }

    /**
     * @param array<string, mixed> $data content / images / last_merchant_message_id
     * @return array<string, mixed>
     */
    public function reply(AdminUser $operator, int $id, array $data): array
    {
        $this->afterSaleService->adminReply($this->findOrFail($id), $operator, $data);

        return $this->detail($operator, $id);
    }

    /**
     * @param array<string, mixed> $data content / images
     * @return array<string, mixed>
     */
    public function note(AdminUser $operator, int $id, array $data): array
    {
        $this->afterSaleService->adminNote($this->findOrFail($id), $operator, $data);

        return $this->detail($operator, $id);
    }

    /**
     * @param array<string, mixed> $data conclusion / last_merchant_message_id
     * @return array<string, mixed>
     */
    public function close(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $s = $this->findOrFail($id);
        $this->afterSaleService->adminClose($s, $operator, $data['conclusion'] ?? null, $data['last_merchant_message_id'] ?? null);
        $this->operationLogDao->record($operator->id, self::MODULE, 'close_after_sale', 'after_sale', $s->id, ['status' => $s->status], [
            'status' => AfterSale::STATUS_CLOSED,
            'order_no' => $s->order_no,
            'conclusion' => trim((string) $data['conclusion']),
        ], $ip);

        return $this->detail($operator, $id);
    }

    /**
     * 退款：金额、说明（商户可见）、页面看到的已退金额都必填。
     *
     * @param array<string, mixed> $data amount / remark / refunded
     * @return array<string, mixed>
     */
    public function refund(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $s = $this->findOrFail($id);
        $amount = $this->money($data['amount'] ?? null, '退款金额');
        $remark = $this->requiredString($data['remark'] ?? null, '退款说明', 200);
        $seen = $data['refunded'] ?? null;
        if (! is_string($seen) || preg_match('/^\d{1,10}(\.\d{1,2})?$/', $seen) !== 1) {
            throw new HttpException(422, '请刷新后再操作');
        }
        $result = $this->refundService->refund($s, $operator, $amount, $seen, $remark);
        $this->operationLogDao->record($operator->id, self::MODULE, 'refund_after_sale', 'after_sale', $s->id, $result['before'], $result['after'], $ip);

        return $this->detail($operator, $id);
    }

    private function findOrFail(int $id): AfterSale
    {
        $s = $this->afterSaleDao->find($id);
        if ($s === null) {
            throw new HttpException(404, '售后单不存在');
        }

        return $s;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOrder(AdminUser $operator, Order $order): array
    {
        $result = [
            'id' => $order->id,
            'status' => $order->status,
            'product_code' => $order->product_code,
            'operator' => $order->operator,
            'province' => $order->province,
            'sale_price' => $order->sale_price,
            'after_sale_refund' => $order->after_sale_refund,
            'refundable_amount' => $order->refundableAmount(),
            'created_at' => $order->created_at?->toDateTimeString(),
            'finished_at' => $order->finished_at?->toDateTimeString(),
        ];
        foreach (['order.view', 'after_sale.refund'] as $code) {
            if ($this->rolePermissionDao->roleHasPermission($operator->role_id, $code)) {
                return $result + ['cost_price' => $order->cost_price, 'profit' => $order->profit];
            }
        }

        return $result;
    }

    /**
     * @param array<int, string> $merchants
     * @return array<string, mixed>
     */
    private function format(AfterSale $s, array $merchants): array
    {
        return [
            'id' => $s->id,
            'merchant_id' => $s->merchant_id,
            'merchant_name' => $merchants[$s->merchant_id] ?? null,
            'order_id' => $s->order_id,
            'order_no' => $s->order_no,
            'merchant_order_no' => $s->merchant_order_no,
            'mobile' => $s->mobile,
            'product_name' => $s->product_name,
            'face_value' => $s->face_value,
            'category_id' => $s->category_id,
            'category_name' => $s->category_name,
            'status' => $s->status,
            'last_merchant_message_id' => $s->last_merchant_message_id,
            'last_message_at' => $s->last_message_at?->toDateTimeString(),
            'pending_since' => $s->pending_since?->toDateTimeString(),
            'closed_by_type' => $s->closed_by_type,
            'closed_at' => $s->closed_at?->toDateTimeString(),
            'created_at' => $s->created_at?->toDateTimeString(),
        ];
    }

    /**
     * @param list<AfterSale> $rows
     * @return array<int, string>
     */
    private function merchantNames(array $rows): array
    {
        return $this->merchantDao->namesWithTrashed(array_values(array_unique(array_map(static fn (AfterSale $s) => $s->merchant_id, $rows))));
    }

    /**
     * 发消息的人的名字：商户账号（含已删除的）和管理员。
     *
     * @param list<AfterSaleMessage> $messages
     * @return array{merchant: array<int, string>, admin: array<int, string>}
     */
    private function senderNames(array $messages): array
    {
        $ids = [AfterSaleMessage::SENDER_MERCHANT => [], AfterSaleMessage::SENDER_ADMIN => []];
        foreach ($messages as $m) {
            $ids[$m->sender_type][$m->sender_id] = $m->sender_id;
        }

        return [
            AfterSaleMessage::SENDER_MERCHANT => $this->merchantUserDao->usernamesWithTrashed(array_values($ids[AfterSaleMessage::SENDER_MERCHANT])),
            AfterSaleMessage::SENDER_ADMIN => $this->adminUserDao->newQuery()->whereIn('id', array_values($ids[AfterSaleMessage::SENDER_ADMIN]))->pluck('real_name', 'id')->all(),
        ];
    }
}
