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

use App\Dao\AfterSaleCategoryDao;
use App\Dao\AfterSaleDao;
use App\Dao\AfterSaleMessageDao;
use App\Dao\OrderDao;
use App\Model\AfterSale;
use App\Model\AfterSaleCategory;
use App\Model\AfterSaleMessage;
use App\Model\Merchant;
use App\Model\MerchantUser;
use App\Service\AbstractService;
use App\Service\AfterSale\AfterSaleService;
use App\Service\FiltersByDateRange;
use App\Service\FiltersByMobiles;
use App\Support\RateLimiter;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Hyperf\Logger\LoggerFactory;

/**
 * 商户后台 - 售后：发起、看列表和详情、回复、确认已解决，规则见 AfterSaleService。
 * 所有查询按当前登录商户过滤；不返回内部备注、管理员是谁等平台内部信息。操作记到 merchant 日志渠道。
 */
class MerchantAfterSaleService extends AbstractService
{
    use FiltersByDateRange;
    use FiltersByMobiles;

    private const MAX_PER_PAGE = 100;

    /** 每个账号每分钟：发起 / 回复 / 传图 */
    private const LIMITS = ['open' => 20, 'reply' => 20, 'image' => 30];

    #[Inject]
    protected AfterSaleService $afterSaleService;

    #[Inject]
    protected AfterSaleDao $afterSaleDao;

    #[Inject]
    protected AfterSaleMessageDao $messageDao;

    #[Inject]
    protected AfterSaleCategoryDao $categoryDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected MerchantPortalService $portalService;

    #[Inject]
    protected RateLimiter $rateLimiter;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    /**
     * 能选的售后分类（启用中的）。
     *
     * @return list<array{id: int, name: string, tip: null|string}>
     */
    public function categories(): array
    {
        return array_map(static fn (AfterSaleCategory $c) => ['id' => $c->id, 'name' => $c->name, 'tip' => $c->tip], $this->categoryDao->ordered(true));
    }

    /**
     * @return array{key: string, url: string}
     */
    public function uploadImage(Merchant $merchant, MerchantUser $user, mixed $file): array
    {
        $this->limit($user, 'image');

        return $this->afterSaleService->uploadImage(AfterSaleService::merchantImageDir($merchant->id), $file);
    }

    /**
     * 最新的在前，没选日期就不限时间。status_counts 是同样的筛选条件下（不含状态）每个状态的数量。
     *
     * @param array<string, mixed> $query keyword（平台 / 商户订单号、售后单号）/ mobile / category_id / status / unread / created_from / created_to
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, status_counts: array<string, int>}
     */
    public function list(Merchant $merchant, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $builder = $this->afterSaleDao->newQuery()->where('merchant_id', $merchant->id);
        $keyword = trim(is_string($query['keyword'] ?? null) ? $query['keyword'] : '');
        if ($keyword !== '') {
            $builder->where(static fn ($q) => $q->where('order_no', $keyword)->orWhere('merchant_order_no', $keyword)
                ->when(ctype_digit($keyword) && strlen($keyword) < 12, static fn ($q) => $q->orWhere('id', (int) $keyword)));
        }
        $this->applyMobileFilter($builder, $query['mobile'] ?? null);
        if (isset($query['category_id']) && is_numeric($query['category_id'])) {
            $builder->where('category_id', (int) $query['category_id']);
        }
        if (in_array($query['unread'] ?? null, [1, '1', true, 'true'], true)) {
            $builder->where('merchant_unread', true);
        }
        $this->applyDateRange($builder, $query, true);
        $counts = $this->afterSaleDao->statusCounts($builder);
        $status = in_array($query['status'] ?? null, AfterSale::STATUSES, true) ? $query['status'] : null;
        if ($status !== null) {
            $builder->where('status', $status);
        }

        return [
            'data' => $builder->orderByDesc('id')->forPage($page, $perPage)->get()->map(fn (AfterSale $s) => $this->format($s))->values()->all(),
            'total' => $counts[$status ?? 'all'],
            'page' => $page,
            'per_page' => $perPage,
            'status_counts' => $counts,
        ];
    }

    /**
     * @return array{count: int}
     */
    public function unreadCount(Merchant $merchant): array
    {
        return ['count' => $this->afterSaleDao->unreadCount($merchant->id)];
    }

    /**
     * 详情：订单当前状态和已退金额、对话（不含内部备注）。
     *
     * @return array<string, mixed>
     */
    public function detail(Merchant $merchant, int $id): array
    {
        return $this->present($this->find($merchant, $id));
    }

    /**
     * 发起；这笔订单已有没关闭的售后单时返回那张（created 为 false）。
     *
     * @param array<string, mixed> $data order_id / category_id / content / images
     * @return array<string, mixed>
     */
    public function open(Merchant $merchant, MerchantUser $user, array $data): array
    {
        $this->limit($user, 'open');
        $result = $this->afterSaleService->open($merchant, $user, $data);
        if ($result['created']) {
            $this->log('商户发起售后', $merchant, $user, $result['after_sale']);
        }

        return ['created' => $result['created']] + $this->present($result['after_sale']);
    }

    /**
     * @param array<string, mixed> $data content / images
     * @return array<string, mixed>
     */
    public function reply(Merchant $merchant, MerchantUser $user, int $id, array $data): array
    {
        $s = $this->find($merchant, $id);
        $this->limit($user, 'reply');
        $this->afterSaleService->merchantReply($s, $user, $data);
        $this->log('商户回复售后', $merchant, $user, $s);

        return $this->detail($merchant, $s->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function close(Merchant $merchant, MerchantUser $user, int $id): array
    {
        $s = $this->find($merchant, $id);
        $this->afterSaleService->merchantClose($s, $user);
        $this->log('商户完成售后', $merchant, $user, $s);

        return $this->detail($merchant, $s->id);
    }

    /**
     * 记为已读，$lastMessageId 是页面看到的最后一条消息。返回剩下的未读数。
     *
     * @return array{count: int}
     */
    public function read(Merchant $merchant, int $id, mixed $lastMessageId): array
    {
        $s = $this->find($merchant, $id);
        if (is_numeric($lastMessageId)) {
            $this->afterSaleDao->markRead($merchant->id, $s->id, (int) $lastMessageId);
        }

        return $this->unreadCount($merchant);
    }

    private function find(Merchant $merchant, int $id): AfterSale
    {
        $s = $this->afterSaleDao->findForMerchant($merchant->id, $id);
        if ($s === null) {
            throw new HttpException(404, '售后单不存在');
        }

        return $s;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AfterSale $s): array
    {
        $order = $this->orderDao->find($s->order_id);

        return $this->format($s) + [
            'order' => $order === null ? null : $this->portalService->presentOrders([$order])[0],
            'messages' => array_map(fn (AfterSaleMessage $m) => [
                'id' => $m->id,
                'type' => $m->type,
                'sender_type' => $m->sender_type,
                'content' => $m->content,
                'image_count' => count($m->images ?? []),
                'image_urls' => $this->afterSaleService->imageUrls($m->images ?? []),
                'amount' => $m->amount,
                'created_at' => $m->created_at?->toDateTimeString(),
            ], $this->messageDao->forAfterSale($s->id, false)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function format(AfterSale $s): array
    {
        return [
            'id' => $s->id,
            'order_id' => $s->order_id,
            'order_no' => $s->order_no,
            'merchant_order_no' => $s->merchant_order_no,
            'mobile' => $s->mobile,
            'product_name' => $s->product_name,
            'face_value' => $s->face_value,
            'category_id' => $s->category_id,
            'category_name' => $s->category_name,
            'status' => $s->status,
            'unread' => $s->merchant_unread,
            'last_message_id' => $s->last_message_id,
            'last_message_at' => $s->last_message_at?->toDateTimeString(),
            'closed_by_type' => $s->closed_by_type,
            'closed_at' => $s->closed_at?->toDateTimeString(),
            'duration' => $s->duration(),
            'created_at' => $s->created_at?->toDateTimeString(),
        ];
    }

    private function limit(MerchantUser $user, string $action): void
    {
        if (! $this->rateLimiter->attempt("after-sale:{$action}:{$user->id}", self::LIMITS[$action], 60)) {
            throw new HttpException(429, '操作太频繁，请稍后再试');
        }
    }

    private function log(string $message, Merchant $merchant, MerchantUser $user, AfterSale $s): void
    {
        $this->loggerFactory->get('merchant')->info($message, ['merchant_id' => $merchant->id, 'user_id' => $user->id, 'after_sale_id' => $s->id, 'order_no' => $s->order_no]);
    }
}
