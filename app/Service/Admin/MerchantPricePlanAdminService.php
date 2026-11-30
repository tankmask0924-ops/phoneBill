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
use App\Dao\MerchantPricePlanDao;
use App\Dao\MerchantPricePlanItemDao;
use App\Dao\MerchantProductDao;
use App\Dao\MerchantProductPriceDao;
use App\Dao\ProductDao;
use App\Enum\Operator;
use App\Model\AdminUser;
use App\Model\MerchantPricePlan;
use App\Model\MerchantPricePlanItem;
use App\Service\AbstractService;
use App\Service\Merchant\MerchantPriceLogService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户中心 - 定时调价（docs/project.md 4.6「定时调价与调价记录」）：给一个商户的多个商品 / 运营商一起定一个生效时间调价。
 *
 * - 只能调商户已经开通（含已关闭）的商品、商品支持的运营商；生效时间要晚于现在，最多一年后；
 * - 待生效的可以取消，已生效、已取消的不能再改；到点由 MerchantPricePlanService 执行；
 * - 新建、取消记操作日志；调价记录见 MerchantPriceLogService。
 */
class MerchantPricePlanAdminService extends AbstractService
{
    use ValidatesAdminInput;

    private const MODULE = 'merchant';

    private const MAX_ITEMS = 500;

    private const MAX_PER_PAGE = 50;

    #[Inject]
    protected MerchantAdminService $merchantAdminService;

    #[Inject]
    protected MerchantPricePlanDao $planDao;

    #[Inject]
    protected MerchantPricePlanItemDao $itemDao;

    #[Inject]
    protected MerchantProductDao $merchantProductDao;

    #[Inject]
    protected MerchantProductPriceDao $priceDao;

    #[Inject]
    protected ProductDao $productDao;

    #[Inject]
    protected ProductAdminService $productAdminService;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    #[Inject]
    protected MerchantPriceLogService $priceLogService;

    /**
     * @param array<string, mixed> $query status / page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(int $merchantId, array $query): array
    {
        $this->merchantAdminService->findOrFail($merchantId);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $status = in_array($query['status'] ?? null, [MerchantPricePlan::STATUS_PENDING, MerchantPricePlan::STATUS_APPLIED, MerchantPricePlan::STATUS_CANCELLED], true) ? $query['status'] : null;
        $result = $this->planDao->pageForMerchant($merchantId, $status, $page, $perPage);

        return [
            'data' => $this->formatMany($merchantId, $result['data']),
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $data effective_at（Y-m-d H:i[:s]）/ remark / items（[{product_id, operator, price}]）
     * @return array<string, mixed>
     */
    public function create(AdminUser $operator, int $merchantId, array $data, ?string $ip): array
    {
        $this->merchantAdminService->findOrFail($merchantId);
        $effectiveAt = $this->effectiveAt($data['effective_at'] ?? null);
        $remark = $this->remark($data['remark'] ?? null);
        $items = $this->validateItems($merchantId, $data['items'] ?? null);

        $plan = Db::transaction(function () use ($operator, $merchantId, $effectiveAt, $remark, $items, $ip) {
            /** @var MerchantPricePlan $plan */
            $plan = $this->planDao->create([
                'merchant_id' => $merchantId,
                'effective_at' => $effectiveAt,
                'status' => MerchantPricePlan::STATUS_PENDING,
                'remark' => $remark,
                'admin_user_id' => $operator->id,
            ]);
            $this->itemDao->insertMany(array_map(static fn (array $i) => ['plan_id' => $plan->id] + $i, $items));
            $this->operationLogDao->record($operator->id, self::MODULE, 'create_price_plan', 'merchant', $merchantId, null, [
                'plan_id' => $plan->id, 'effective_at' => $effectiveAt, 'remark' => $remark, 'items' => $items,
            ], $ip);

            return $plan;
        });

        return $this->formatMany($merchantId, [$plan])[0];
    }

    /**
     * 取消待生效的计划。
     *
     * @return array<string, mixed>
     */
    public function cancel(AdminUser $operator, int $merchantId, int $planId, ?string $ip): array
    {
        $this->merchantAdminService->findOrFail($merchantId);
        $plan = $this->planDao->findForMerchant($merchantId, $planId);
        if ($plan === null) {
            throw new HttpException(404, '调价计划不存在');
        }
        $now = date('Y-m-d H:i:s');
        if (! $this->planDao->transition($plan->id, MerchantPricePlan::STATUS_PENDING, MerchantPricePlan::STATUS_CANCELLED, ['cancelled_by' => $operator->id, 'cancelled_at' => $now])) {
            throw new HttpException(422, '这个计划已经生效或已取消，不能再取消');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'cancel_price_plan', 'merchant', $merchantId, ['plan_id' => $plan->id, 'status' => $plan->status], ['plan_id' => $plan->id, 'status' => MerchantPricePlan::STATUS_CANCELLED], $ip);

        return $this->formatMany($merchantId, [$this->planDao->findForMerchant($merchantId, $planId)])[0];
    }

    /**
     * @param array<string, mixed> $query product_id / operator / page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function logs(int $merchantId, array $query): array
    {
        $this->merchantAdminService->findOrFail($merchantId);

        return $this->priceLogService->adminPage($merchantId, $query);
    }

    private function effectiveAt(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $value) !== 1 || ($time = strtotime($value)) === false || date('Y-m-d H:i', $time) !== substr($value, 0, 16)) {
            throw new HttpException(422, '生效时间格式是 YYYY-MM-DD HH:mm');
        }
        if ($time <= time()) {
            throw new HttpException(422, '生效时间要晚于现在');
        }
        if ($time > strtotime('+1 year')) {
            throw new HttpException(422, '生效时间最多设到一年后');
        }

        return date('Y-m-d H:i:00', $time);
    }

    /**
     * @return list<array{product_id: int, operator: string, price: string}>
     */
    private function validateItems(int $merchantId, mixed $items): array
    {
        if (! is_array($items) || $items === []) {
            throw new HttpException(422, '至少调一个商品的价格');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new HttpException(422, '一个计划最多 ' . self::MAX_ITEMS . ' 项');
        }
        $opened = $this->merchantProductDao->newQuery()->where('merchant_id', $merchantId)->pluck('product_id')->map(static fn ($v) => (int) $v)->all();
        $products = $this->productAdminService->describe($opened);
        $result = [];
        foreach ($items as $item) {
            $productId = is_array($item) && is_numeric($item['product_id'] ?? null) ? (int) $item['product_id'] : 0;
            $product = $products[$productId] ?? null;
            if ($product === null) {
                throw new HttpException(422, '只能调这个商户已开通的商品');
            }
            $op = Operator::tryFrom((string) ($item['operator'] ?? ''));
            if ($op === null || ! in_array($op->value, $product['operators'], true)) {
                throw new HttpException(422, "「{$product['name']}」不支持这个运营商");
            }
            $key = $productId . '|' . $op->value;
            if (isset($result[$key])) {
                throw new HttpException(422, "「{$product['name']}」{$op->label()}重复了");
            }
            $result[$key] = ['product_id' => $productId, 'operator' => $op->value, 'price' => $this->money($item['price'] ?? null, "「{$product['name']}」{$op->label()}价格")];
        }

        return array_values($result);
    }

    /**
     * @param list<MerchantPricePlan> $plans
     * @return list<array<string, mixed>>
     */
    private function formatMany(int $merchantId, array $plans): array
    {
        $items = $this->itemDao->forPlans(array_map(static fn (MerchantPricePlan $p) => $p->id, $plans));
        $productIds = [];
        foreach ($items as $list) {
            foreach ($list as $item) {
                $productIds[$item->product_id] = $item->product_id;
            }
        }
        $products = $this->productDao->findManyWithTrashed(array_values($productIds));
        $currentPrices = $this->currentPrices($merchantId, array_values($productIds));
        $admins = $this->adminUserDao->namesFor(array_merge(
            array_map(static fn (MerchantPricePlan $p) => $p->admin_user_id, $plans),
            array_map(static fn (MerchantPricePlan $p) => (int) $p->cancelled_by, $plans),
        ));

        return array_map(static fn (MerchantPricePlan $p) => [
            'id' => $p->id,
            'merchant_id' => $p->merchant_id,
            'effective_at' => $p->effective_at->format('Y-m-d H:i'),
            'status' => $p->status,
            'remark' => $p->remark,
            'admin_name' => $admins[$p->admin_user_id] ?? null,
            'applied_at' => $p->applied_at?->toDateTimeString(),
            'cancelled_by_name' => $p->cancelled_by ? ($admins[$p->cancelled_by] ?? null) : null,
            'cancelled_at' => $p->cancelled_at?->toDateTimeString(),
            'created_at' => $p->created_at?->toDateTimeString(),
            'items' => array_map(static fn (MerchantPricePlanItem $i) => [
                'product_id' => $i->product_id,
                'product_code' => ($products[$i->product_id] ?? null)?->code,
                'product_name' => ($products[$i->product_id] ?? null)?->name,
                'face_value' => ($products[$i->product_id] ?? null)?->face_value,
                'operator' => $i->operator,
                'price' => $i->price,
                'old_price' => $i->old_price,
                'current_price' => $currentPrices[$i->product_id][$i->operator] ?? null,
                'result' => $i->result,
                'result_message' => $i->result_message,
            ], $items[$p->id] ?? []),
        ], $plans);
    }

    /**
     * @param list<int> $productIds
     * @return array<int, array<string, string>> product_id => 运营商 => 现在的价格
     */
    private function currentPrices(int $merchantId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $opened = $this->merchantProductDao->newQuery()->where('merchant_id', $merchantId)->whereIn('product_id', $productIds)->pluck('product_id', 'id')->all();
        $result = [];
        foreach ($this->priceDao->pricesFor(array_map('intval', array_keys($opened))) as $merchantProductId => $prices) {
            $result[(int) $opened[$merchantProductId]] = $prices;
        }

        return $result;
    }
}
