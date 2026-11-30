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

namespace App\Service\Merchant;

use App\Dao\MerchantPricePlanDao;
use App\Dao\MerchantPricePlanItemDao;
use App\Dao\MerchantProductDao;
use App\Dao\MerchantProductPriceDao;
use App\Model\MerchantPriceLog;
use App\Model\MerchantPricePlan;
use App\Model\MerchantPricePlanItem;
use App\Service\AbstractService;
use App\Service\Admin\ProductAdminService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;

/**
 * 执行定时调价（docs/project.md 4.6「定时调价与调价记录」），计划的新建、取消见 MerchantPricePlanAdminService。
 *
 * - MerchantPricePlanCrontab 每分钟把到点的计划执行掉，所以实际生效最多晚 1 分钟左右；
 * - 一个计划在一个事务里执行：锁住计划行（只有还是待生效的才执行，重复触发只执行一次），逐项锁住商户的开通记录再改价、写调价记录；
 * - 执行时商户已经没有开通这个商品、商品已删除或不再支持这个运营商的，这一项跳过并记下原因，其他项照常调；
 *   商户的商品是关闭状态的照样改价（重新开通后就是新价）；
 * - 事务提交后清商户价格缓存。改价只影响之后的订单。
 */
class MerchantPricePlanService extends AbstractService
{
    /** 一次最多执行多少个到期的计划，剩下的下一分钟接着执行 */
    private const BATCH = 100;

    #[Inject]
    protected MerchantPricePlanDao $planDao;

    #[Inject]
    protected MerchantPricePlanItemDao $itemDao;

    #[Inject]
    protected MerchantProductDao $merchantProductDao;

    #[Inject]
    protected MerchantProductPriceDao $priceDao;

    #[Inject]
    protected MerchantPriceLogService $priceLogService;

    #[Inject]
    protected ProductAdminService $productAdminService;

    #[Inject]
    protected MerchantPriceService $priceService;

    /**
     * @return int 执行了几个计划
     */
    public function applyDue(?string $now = null): int
    {
        $now ??= date('Y-m-d H:i:s');
        $applied = 0;
        foreach ($this->planDao->dueIds($now, self::BATCH) as $id) {
            if ($this->apply($id)) {
                ++$applied;
            }
        }
        if ($applied > 0) {
            $this->priceService->flush();
        }

        return $applied;
    }

    /**
     * 执行一个计划。不是待生效（已执行、已取消）返回 false。调用方负责清价格缓存。
     */
    public function apply(int $planId): bool
    {
        $items = $this->itemDao->forPlans([$planId])[$planId] ?? [];
        $products = $this->productAdminService->describe(array_values(array_unique(array_map(static fn (MerchantPricePlanItem $i) => $i->product_id, $items))));

        return Db::transaction(function () use ($planId, $items, $products) {
            $plan = $this->planDao->lockForUpdate($planId);
            if ($plan === null || $plan->status !== MerchantPricePlan::STATUS_PENDING) {
                return false;
            }
            $now = date('Y-m-d H:i:s');
            foreach ($items as $item) {
                $product = $products[$item->product_id] ?? null;
                $merchantProduct = $product === null ? null : $this->merchantProductDao->lockFor($plan->merchant_id, $item->product_id);
                $reason = match (true) {
                    $product === null => '平台商品已删除',
                    ! in_array($item->operator, $product['operators'], true) => '平台商品已经不支持这个运营商',
                    $merchantProduct === null => '商户没有开通这个商品',
                    default => null,
                };
                if ($reason !== null) {
                    $this->itemDao->update($item->id, ['result' => MerchantPricePlanItem::RESULT_SKIPPED, 'result_message' => $reason]);
                    continue;
                }
                $old = $this->priceDao->priceFor($merchantProduct->id, $item->operator);
                $this->priceDao->setPrice($merchantProduct->id, $item->operator, $item->price);
                $this->itemDao->update($item->id, ['old_price' => $old, 'result' => MerchantPricePlanItem::RESULT_APPLIED, 'result_message' => null]);
                $this->priceLogService->record(
                    $plan->merchant_id,
                    $item->product_id,
                    $old === null ? [] : [$item->operator => $old],
                    [$item->operator => $item->price],
                    MerchantPriceLog::SOURCE_SCHEDULE,
                    $plan->admin_user_id,
                    $plan->id,
                    $now
                );
            }

            return $this->planDao->transition($plan->id, MerchantPricePlan::STATUS_PENDING, MerchantPricePlan::STATUS_APPLIED, ['applied_at' => $now]);
        });
    }

    /**
     * 商户待生效的调价（商户后台显示「x 起调整为 y」）：每个商品 + 运营商取最早生效的一项。
     *
     * @return array<int, array<string, array{price: string, effective_at: string}>> product_id => 运营商 =>
     */
    public function upcoming(int $merchantId): array
    {
        $plans = $this->planDao->findMany($this->planDao->pendingIdsForMerchant($merchantId, date('Y-m-d H:i:s')));
        uasort($plans, static fn (MerchantPricePlan $a, MerchantPricePlan $b) => [$a->effective_at, $a->id] <=> [$b->effective_at, $b->id]);
        $items = $this->itemDao->forPlans(array_keys($plans));
        $result = [];
        foreach ($plans as $plan) {
            foreach ($items[$plan->id] ?? [] as $item) {
                $result[$item->product_id][$item->operator] ??= [
                    'price' => $item->price,
                    'effective_at' => $plan->effective_at->toDateTimeString(),
                ];
            }
        }

        return $result;
    }
}
