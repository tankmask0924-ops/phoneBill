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

use App\Dao\AdminUserDao;
use App\Dao\MerchantPriceLogDao;
use App\Dao\ProductDao;
use App\Enum\Operator;
use App\Model\MerchantPriceLog;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;

/**
 * 商户调价记录（docs/project.md 4.6「定时调价与调价记录」）：后台手动改价、定时调价时每个变了的运营商记一条，
 * 后台「调价记录」和商户后台的价格走势图都从这里查。
 */
class MerchantPriceLogService extends AbstractService
{
    private const MAX_PER_PAGE = 100;

    /** 走势图最多看多少天 */
    private const MAX_TREND_DAYS = 366;

    #[Inject]
    protected MerchantPriceLogDao $logDao;

    #[Inject]
    protected ProductDao $productDao;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    /**
     * 对比改价前后，每个变了的运营商记一条（新设、改价、清掉）。要在改价的同一个事务里调。
     *
     * @param array<string, string> $old 运营商 => 原价
     * @param array<string, string> $new 运营商 => 新价
     */
    public function record(int $merchantId, int $productId, array $old, array $new, string $source, ?int $adminUserId, ?int $planId = null, ?string $at = null): void
    {
        $at ??= date('Y-m-d H:i:s');
        $rows = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $operator) {
            $from = isset($old[$operator]) ? (string) $old[$operator] : null;
            $to = isset($new[$operator]) ? (string) $new[$operator] : null;
            if ($from !== null && $to !== null && bccomp($from, $to, 2) === 0) {
                continue;
            }
            $rows[] = [
                'merchant_id' => $merchantId,
                'product_id' => $productId,
                'operator' => $operator,
                'old_price' => $from,
                'new_price' => $to,
                'source' => $source,
                'plan_id' => $planId,
                'admin_user_id' => $adminUserId,
                'created_at' => $at,
            ];
        }
        $this->logDao->insertMany($rows);
    }

    /**
     * 后台「调价记录」。
     *
     * @param array<string, mixed> $query product_id / operator / page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminPage(int $merchantId, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $productId = isset($query['product_id']) && is_numeric($query['product_id']) ? (int) $query['product_id'] : null;
        $operator = Operator::tryFrom((string) ($query['operator'] ?? ''))?->value;
        $result = $this->logDao->pageForMerchant($merchantId, $productId, $operator, $page, $perPage);
        $products = $this->productDao->findManyWithTrashed(array_values(array_unique(array_map(static fn (MerchantPriceLog $l) => $l->product_id, $result['data']))));
        $admins = $this->adminUserDao->namesFor(array_map(static fn (MerchantPriceLog $l) => (int) $l->admin_user_id, $result['data']));

        return [
            'data' => array_map(static fn (MerchantPriceLog $l) => [
                'id' => $l->id,
                'product_id' => $l->product_id,
                'product_code' => ($products[$l->product_id] ?? null)?->code,
                'product_name' => ($products[$l->product_id] ?? null)?->name,
                'operator' => $l->operator,
                'old_price' => $l->old_price,
                'new_price' => $l->new_price,
                'source' => $l->source,
                'plan_id' => $l->plan_id,
                'admin_name' => $l->admin_user_id ? ($admins[$l->admin_user_id] ?? null) : null,
                'created_at' => $l->created_at?->toDateTimeString(),
            ], $result['data']),
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 价格走势：最近 $days 天每次变价后的价格，按时间先后。起点之前就有的价格作为起点那一刻的值；价格被清掉时为 null。
     *
     * @return list<array{time: string, price: null|string}>
     */
    public function trend(int $merchantId, int $productId, string $operator, int $days): array
    {
        $days = min(self::MAX_TREND_DAYS, max(1, $days));
        $from = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $points = [];
        foreach ($this->logDao->trend($merchantId, $productId, $operator, $from) as $log) {
            $time = $log->created_at?->toDateTimeString() ?? $from;
            $points[] = ['time' => max($time, $from), 'price' => $log->new_price];
        }

        return $points;
    }
}
