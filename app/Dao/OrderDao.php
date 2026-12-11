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

namespace App\Dao;

use App\Dao\Concerns\FiltersLists;
use App\Model\Order;
use App\Model\OrderAttempt;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\DbConnection\Db;

class OrderDao extends AbstractDao
{
    use FiltersLists;

    /** 商户看到的状态 → 实际的订单状态（人工处理单手动回调之前，成功、失败也算处理中，见 whereMerchantStatus()） */
    public const MERCHANT_STATUSES = [
        'processing' => Order::UNFINISHED,
        'success' => [Order::STATUS_SUCCESS],
        'failed' => [Order::STATUS_FAILED],
    ];

    /** 商户看得到结果的订单：不是人工处理单，或者已经手动回调过 */
    private const MERCHANT_VISIBLE = '(manual_only = 0 or manual_notified_at is not null)';

    protected string $model = Order::class;

    public function find(int $id): ?Order
    {
        return Order::find($id);
    }

    public function lockForUpdate(int $id): ?Order
    {
        /* @var null|Order */
        return $this->newQuery()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * 售后退款：累计退款加上这次的，利润减掉这次的（没有利润的不动）。调用方已经锁住订单并检查过金额。
     */
    public function addAfterSaleRefund(int $id, string $total, ?string $profit): void
    {
        $this->newQuery()->where('id', $id)->update(['after_sale_refund' => $total, 'profit' => $profit]);
    }

    /**
     * 这些订单的下单日期（去重）。
     *
     * @param list<int> $ids
     * @return list<string>
     */
    public function createdDates(array $ids): array
    {
        return $ids === [] ? [] : $this->newQuery()->whereIn('id', $ids)->distinct()->selectRaw('date(created_at) as day')->orderBy('day')->toBase()->pluck('day')->all();
    }

    /**
     * 还没记市的订单（补历史数据用），按 id 往后取一批。
     *
     * @return array<int, string> 订单 id => 手机号
     */
    public function withoutCityAfter(int $afterId, int $limit): array
    {
        return $this->newQuery()->whereNull('city')->where('id', '>', $afterId)->orderBy('id')->limit($limit)->pluck('mobile', 'id')->all();
    }

    /**
     * 批量记市。走查询构造器，不动 updated_at（补提交任务按它判断订单多久没动过）。
     *
     * @param list<int> $ids
     */
    public function setCity(array $ids, string $city): void
    {
        $this->newQuery()->toBase()->whereIn('id', $ids)->update(['city' => $city]);
    }

    /**
     * 一段时间内下单的订单，按「省份 + 市 + 运营商」汇总，没记市的市为空字符串。
     *
     * @return list<array{province: string, city: string, operator: string, order_count: int, success_count: int, failed_count: int, success_amount: string, profit: string}>
     */
    public function provinceCityTotals(string $from, string $to): array
    {
        $rows = $this->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw(
                "province, coalesce(city, '') as city_name, operator,
                count(*) as order_count,
                coalesce(sum(status = 'success'), 0) as success_count,
                coalesce(sum(status = 'failed'), 0) as failed_count,
                coalesce(sum(case when status = 'success' then sale_price end), 0) as success_amount,
                coalesce(sum(case when status = 'success' then profit end), 0) as profit"
            )
            ->groupBy('province', 'city_name', 'operator')
            ->toBase()
            ->get();

        return $rows->map(static fn ($row) => [
            'province' => (string) $row->province,
            'city' => (string) $row->city_name,
            'operator' => (string) $row->operator,
            'order_count' => (int) $row->order_count,
            'success_count' => (int) $row->success_count,
            'failed_count' => (int) $row->failed_count,
            'success_amount' => bcadd((string) $row->success_amount, '0', 2),
            'profit' => bcadd((string) $row->profit, '0', 2),
        ])->values()->all();
    }

    /**
     * 订单数、成功数、成功订单的扣款合计和利润合计；$from 为空时统计全部订单。
     *
     * @return array{order_count: int, success_count: int, sales: string, profit: string}
     */
    public function aggregate(?string $from = null): array
    {
        $row = $this->newQuery()
            ->when($from !== null, static fn ($q) => $q->where('created_at', '>=', $from))
            ->selectRaw(
                "count(*) as order_count,
                coalesce(sum(status = 'success'), 0) as success_count,
                coalesce(sum(case when status = 'success' then sale_price end), 0) as sales,
                coalesce(sum(case when status = 'success' then profit end), 0) as profit"
            )->toBase()->first();

        return [
            'order_count' => (int) $row->order_count,
            'success_count' => (int) $row->success_count,
            'sales' => bcadd((string) $row->sales, '0', 2),
            'profit' => bcadd((string) $row->profit, '0', 2),
        ];
    }

    /**
     * 这些商户从 $from 起（按下单时间）每天的成功订单售价合计。
     *
     * @param list<int> $merchantIds
     * @return list<array{merchant_id: int, day: string, amount: string}>
     */
    public function merchantDailySuccessAmounts(array $merchantIds, string $from): array
    {
        if ($merchantIds === []) {
            return [];
        }

        return $this->newQuery()
            ->whereIn('merchant_id', $merchantIds)
            ->where('created_at', '>=', $from)
            ->where('status', Order::STATUS_SUCCESS)
            ->selectRaw('merchant_id, date(created_at) as day, sum(sale_price) as amount')
            ->groupBy('merchant_id', Db::raw('date(created_at)'))
            ->toBase()->get()
            ->map(static fn ($r) => ['merchant_id' => (int) $r->merchant_id, 'day' => (string) $r->day, 'amount' => bcadd((string) $r->amount, '0', 2)])
            ->all();
    }

    /**
     * [$from, $to) 下单的订单按「商户 + 商品 + 运营商 + 面值」汇总（商户对账单用）：订单数、成功 / 失败数、
     * 成功订单的扣款合计。商品名取订单上记的（商品后来改名、删除不影响）。
     *
     * @return list<array{merchant_id: int, product_id: int, product_name: string, operator: string, face_value: int, order_count: int, success_count: int, failed_count: int, consumed_amount: string}>
     */
    public function merchantProductTotals(string $from, string $to): array
    {
        return $this->newQuery()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->groupBy('merchant_id', 'product_id', 'operator', 'face_value')
            ->selectRaw("merchant_id, product_id, max(product_name) as product_name, operator, face_value, count(*) as order_count,
                sum(status = 'success') as success_count, sum(status = 'failed') as failed_count,
                sum(case when status = 'success' then sale_price else 0 end) as consumed_amount")
            ->orderBy('merchant_id')->orderBy('face_value')->orderBy('product_id')->orderBy('operator')
            ->toBase()->get()
            ->map(static fn ($r) => [
                'merchant_id' => (int) $r->merchant_id,
                'product_id' => (int) $r->product_id,
                'product_name' => (string) $r->product_name,
                'operator' => (string) $r->operator,
                'face_value' => (int) $r->face_value,
                'order_count' => (int) $r->order_count,
                'success_count' => (int) $r->success_count,
                'failed_count' => (int) $r->failed_count,
                'consumed_amount' => bcadd((string) $r->consumed_amount, '0', 2),
            ])
            ->all();
    }

    /**
     * 一段时间内下单的订单按「商品 + 运营商」汇总：订单数、成功数、失败数（商品统计用）。
     *
     * @return list<object{product_id: int, operator: string, order_count: int|string, success_count: int|string, failed_count: int|string}>
     */
    public function productOperatorTotals(string $from, string $to): array
    {
        return $this->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('product_id', 'operator')
            ->selectRaw("product_id, operator, count(*) as order_count, sum(status = 'success') as success_count, sum(status = 'failed') as failed_count")
            ->toBase()
            ->get()
            ->all();
    }

    /**
     * 一段时间内下单的成功订单的耗时（秒），按商品、运营商、耗时排好，逐行读（数据量大时不一次载入内存）。
     *
     * @return iterable<object{product_id: int, operator: string, duration: int|string}>
     */
    public function successDurations(string $from, string $to): iterable
    {
        return $this->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', Order::STATUS_SUCCESS)
            ->whereNotNull('finished_at')
            ->selectRaw('product_id, operator, greatest(timestampdiff(second, created_at, finished_at), 0) as duration')
            ->orderBy('product_id')
            ->orderBy('operator')
            ->orderBy('duration')
            ->toBase()
            ->cursor();
    }

    /**
     * 一个商户在 [$from, $to) 下单的成功订单售价合计，$from 为空表示从头算。
     */
    public function merchantSuccessAmount(int $merchantId, ?string $from, string $to): string
    {
        $sum = $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->when($from !== null, static fn ($q) => $q->where('created_at', '>=', $from))
            ->where('created_at', '<', $to)
            ->where('status', Order::STATUS_SUCCESS)
            ->sum('sale_price');

        return bcadd((string) ($sum ?? '0'), '0', 2);
    }

    /**
     * 一段时间内下单的订单，按「省份 + 运营商 + 最终供应商」汇总：成功的取成交供应商，其余取最后一次提交的，没提交过记 0。
     *
     * @return list<array{province: string, operator: string, supplier_id: int, order_count: int, success_count: int, failed_count: int, success_amount: string, profit: string}>
     */
    public function provinceSupplierTotals(string $from, string $to): array
    {
        $rows = $this->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw(
                "province, operator,
                coalesce(supplier_id, (select a.supplier_id from order_attempts a where a.order_id = orders.id order by a.id desc limit 1), 0) as final_supplier_id,
                count(*) as order_count,
                coalesce(sum(status = 'success'), 0) as success_count,
                coalesce(sum(status = 'failed'), 0) as failed_count,
                coalesce(sum(case when status = 'success' then sale_price end), 0) as success_amount,
                coalesce(sum(case when status = 'success' then profit end), 0) as profit"
            )
            ->groupBy('province', 'operator', 'final_supplier_id')
            ->toBase()
            ->get();

        return $rows->map(static fn ($row) => [
            'province' => (string) $row->province,
            'operator' => (string) $row->operator,
            'supplier_id' => (int) $row->final_supplier_id,
            'order_count' => (int) $row->order_count,
            'success_count' => (int) $row->success_count,
            'failed_count' => (int) $row->failed_count,
            'success_amount' => bcadd((string) $row->success_amount, '0', 2),
            'profit' => bcadd((string) $row->profit, '0', 2),
        ])->values()->all();
    }

    /**
     * 一段时间内下单的订单，按「省份 + 运营商 + 平台商品」汇总。
     *
     * @return list<array{province: string, operator: string, product_id: int, order_count: int, success_count: int, failed_count: int, success_amount: string, profit: string}>
     */
    public function provinceProductTotals(string $from, string $to): array
    {
        $rows = $this->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw(
                "province, operator, product_id,
                count(*) as order_count,
                coalesce(sum(status = 'success'), 0) as success_count,
                coalesce(sum(status = 'failed'), 0) as failed_count,
                coalesce(sum(case when status = 'success' then sale_price end), 0) as success_amount,
                coalesce(sum(case when status = 'success' then profit end), 0) as profit"
            )
            ->groupBy('province', 'operator', 'product_id')
            ->toBase()
            ->get();

        return $rows->map(static fn ($row) => [
            'province' => (string) $row->province,
            'operator' => (string) $row->operator,
            'product_id' => (int) $row->product_id,
            'order_count' => (int) $row->order_count,
            'success_count' => (int) $row->success_count,
            'failed_count' => (int) $row->failed_count,
            'success_amount' => bcadd((string) $row->success_amount, '0', 2),
            'profit' => bcadd((string) $row->profit, '0', 2),
        ])->values()->all();
    }

    /**
     * 这个商户在 [$from, $to)（日期）下单、现在还没出结果的订单里最早的下单日期，没有为 null。
     */
    public function earliestUnfinishedDate(int $merchantId, string $from, string $to): ?string
    {
        $earliest = $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', Order::UNFINISHED)
            ->where('created_at', '>=', "{$from} 00:00:00")
            ->where('created_at', '<', "{$to} 00:00:00")
            ->min('created_at');

        return $earliest === null ? null : substr((string) $earliest, 0, 10);
    }

    /**
     * 一段时间内下单、现在还没出结果的订单数，按下单日期分组（走 (status, created_at) 索引）。
     *
     * @return array<string, int> 日期 => 未出结果数
     */
    public function unfinishedCountByDate(string $from, string $to): array
    {
        return $this->newQuery()
            ->whereIn('status', Order::UNFINISHED)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('date(created_at) as day, count(*) as total')
            ->groupBy('day')
            ->toBase()
            ->get()
            ->mapWithKeys(static fn ($row) => [(string) $row->day => (int) $row->total])
            ->all();
    }

    /**
     * 这个平台商品还有没有没出结果的订单（等待中、充值中、异常、超时、压单），删除商品前检查。
     */
    public function hasUnfinishedForProduct(int $productId): bool
    {
        return $this->newQuery()
            ->whereIn('status', Order::UNFINISHED)
            ->where('product_id', $productId)
            ->exists();
    }

    /**
     * 这个商户还有没有没出结果的订单（等待中、充值中、异常、超时、压单），删除商户前检查。
     */
    public function hasUnfinishedForMerchant(int $merchantId): bool
    {
        return $this->newQuery()
            ->whereIn('status', Order::UNFINISHED)
            ->where('merchant_id', $merchantId)
            ->exists();
    }

    public function findByOrderNo(string $orderNo): ?Order
    {
        return $this->newQuery()->where('order_no', $orderNo)->first();
    }

    /**
     * 这个商户下平台订单号或商户订单号等于 $no 的订单 id（两个都走唯一索引）。
     *
     * @return list<int>
     */
    public function idsForMerchantByNo(int $merchantId, string $no): array
    {
        // 分两次查，各走各的唯一索引；合成一条 OR 可能只用上 merchant_id 前缀，扫这个商户的全部订单
        $ids = [
            $this->newQuery()->where('order_no', $no)->where('merchant_id', $merchantId)->value('id'),
            $this->newQuery()->where('merchant_id', $merchantId)->where('merchant_order_no', $no)->value('id'),
        ];

        return array_values(array_unique(array_map('intval', array_filter($ids))));
    }

    public function findByMerchantOrderNo(int $merchantId, string $merchantOrderNo): ?Order
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('merchant_order_no', $merchantOrderNo)->first();
    }

    /**
     * 带条件的状态变更：只有当前状态在 $from 里才改，返回是否改成功（并发时只有一方成功）。
     * $to 必须和 $from 里的状态都不一样：MySQL 对值没变的行不算影响行数，会被当成没改成功。
     *
     * 改成成功 / 失败时顺带了结撤单中的状态（不管从哪条路径出的结果）：失败 → 已撤单，成功 → 撤单失败（上游已经充上）。
     *
     * @param list<string> $from
     * @param array<string, mixed> $attrs 一起更新的其他字段
     */
    public function transition(int $id, array $from, string $to, array $attrs = []): bool
    {
        $outcome = match ($to) {
            Order::STATUS_FAILED => Order::CANCEL_CANCELLED,
            Order::STATUS_SUCCESS => Order::CANCEL_REJECTED,
            default => null,
        };
        if ($outcome !== null && ! array_key_exists('cancel_status', $attrs)) {
            $attrs['cancel_status'] = Db::raw("case when cancel_status = '" . Order::CANCEL_CANCELLING . "' then '{$outcome}' else cancel_status end");
        }

        return $this->newQuery()->where('id', $id)->whereIn('status', $from)->update(['status' => $to] + $attrs) === 1;
    }

    /**
     * 上游在充值成功后又返回失败：成功 → 异常，转人工处理单，清掉利润和完成时间、重新等手动回调（通知轮次加一）。返回是否改了。
     */
    public function reopenSuccessAsAbnormal(int $id): bool
    {
        return $this->transition($id, [Order::STATUS_SUCCESS], Order::STATUS_ABNORMAL, [
            'manual_only' => true,
            'profit' => null,
            'finished_at' => null,
            'notify_status' => Order::NOTIFY_NONE,
            'notify_round' => Db::raw('notify_round + 1'),
        ]);
    }

    /**
     * 还是异常订单时才改人工处理单标记。
     */
    public function setManualOnlyWhileAbnormal(int $id, bool $manualOnly): void
    {
        $this->newQuery()->where('id', $id)->where('status', Order::STATUS_ABNORMAL)->update(['manual_only' => $manualOnly]);
    }

    /**
     * $createdBefore 之前下单、还在待提交 / 处理中的订单（只取 id、status），超时任务用。
     *
     * @return Collection<int, Order>
     */
    public function dueForTimeout(string $createdBefore, int $limit): Collection
    {
        return $this->newQuery()
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->where('created_at', '<=', $createdBefore)
            ->limit($limit)
            ->get(['id', 'status']);
    }

    /**
     * 标记撤单中（订单状态不变）：只有还在 $from 里、而且不在撤单中的才标，返回是否标上了。
     *
     * @param list<string> $from
     */
    public function markCancelling(int $id, array $from): bool
    {
        return $this->newQuery()->where('id', $id)->whereIn('status', $from)
            ->where(static fn ($q) => $q->whereNull('cancel_status')->orWhere('cancel_status', '!=', Order::CANCEL_CANCELLING))
            ->update(['cancel_status' => Order::CANCEL_CANCELLING, 'cancel_requested_at' => date('Y-m-d H:i:s')]) === 1;
    }

    /**
     * 上游拒绝撤单：撤单中 → 撤单失败（订单已经出结果的不动，结果那边已经了结过）。
     *
     * @param list<string> $unfinished
     */
    public function markCancelRejected(int $id, array $unfinished): bool
    {
        return $this->newQuery()->where('id', $id)->whereIn('status', $unfinished)->where('cancel_status', Order::CANCEL_CANCELLING)
            ->update(['cancel_status' => Order::CANCEL_REJECTED]) === 1;
    }

    /**
     * 待提交 / 处理中、但没有任何处理中的提交、且 $before 之后没动过的订单（提交任务丢了）。
     *
     * @return list<int>
     */
    public function stuckIds(string $before, int $limit): array
    {
        return $this->newQuery()
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->where('updated_at', '<=', $before)
            ->whereNotExists(fn ($q) => $q->select(Db::raw(1))
                ->from('order_attempts as a')
                ->whereColumn('a.order_id', 'orders.id')
                ->where('a.status', OrderAttempt::STATUS_PROCESSING))
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /**
     * 同一手机号、同一面值，在 $since 之后有没有还没出结果的订单。
     *
     * @param list<string> $statuses
     */
    /**
     * 同一号码在这个商品分类下的订单数（所有商户合计，含已删除商品的订单）。按 (mobile, created_at) 索引查。
     *
     * @param null|string $since 只算这之后下的单，null 不限时间
     * @param null|list<string> $statuses 只算这些状态，null 全部
     */
    public function countForMobileInCategory(string $mobile, int $categoryId, ?string $since, ?array $statuses): int
    {
        return $this->newQuery()
            ->where('mobile', $mobile)
            ->when($since !== null, static fn ($q) => $q->where('created_at', '>=', $since))
            ->when($statuses !== null, static fn ($q) => $q->whereIn('status', $statuses))
            ->whereIn('product_id', static fn ($q) => $q->select('id')->from('products')->where('category_id', $categoryId))
            ->count();
    }

    public function hasRecent(string $mobile, int $faceValue, string $since, array $statuses): bool
    {
        return $this->newQuery()
            ->where('mobile', $mobile)
            ->where('created_at', '>=', $since)
            ->where('face_value', $faceValue)
            ->whereIn('status', $statuses)
            ->exists();
    }

    /**
     * hasRecent() 的批量版：这些手机号里，同一面值在 $since 之后有还没出结果的订单的那些。
     *
     * @param list<string> $mobiles
     * @param list<string> $statuses
     * @return list<string>
     */
    public function recentMobiles(array $mobiles, int $faceValue, string $since, array $statuses): array
    {
        if ($mobiles === []) {
            return [];
        }

        return $this->newQuery()
            ->whereIn('mobile', $mobiles)
            ->where('created_at', '>=', $since)
            ->where('face_value', $faceValue)
            ->whereIn('status', $statuses)
            ->distinct()
            ->pluck('mobile')
            ->all();
    }

    /**
     * 这个商户的这些订单（只取需要的列），按 id 作键；别的商户的订单不会查出来。
     *
     * @param list<int> $ids
     * @param list<string> $columns
     * @return array<int, Order>
     */
    public function findManyForMerchant(int $merchantId, array $ids, array $columns = ['*']): array
    {
        return $ids === [] ? [] : $this->newQuery()->where('merchant_id', $merchantId)->whereIn('id', $ids)->get($columns)->keyBy('id')->all();
    }

    public function countWithStatus(string $status): int
    {
        return $this->newQuery()->where('status', $status)->count();
    }

    /**
     * 手动回调：通知轮次加一，记下手动回调时间，重新排队通知商户。
     */
    public function markManuallyNotified(int $id): void
    {
        $this->newQuery()->where('id', $id)->increment('notify_round', 1, [
            'manual_notified_at' => date('Y-m-d H:i:s'),
            'notify_status' => Order::NOTIFY_PENDING,
        ]);
    }

    /**
     * 这些订单现在的状态：id => 状态。
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function statusesByIds(array $ids): array
    {
        return $ids === [] ? [] : $this->newQuery()->whereIn('id', $ids)->pluck('status', 'id')->all();
    }

    /**
     * 订单列表（管理后台、商户后台）一页，新的在前。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @return array{0: Collection<int, Order>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        return $this->paginateQuery($this->filteredQuery($filters)->orderByDesc('id'), $page, $perPage);
    }

    /**
     * @param array<string, mixed> $filters 见 filteredQuery()
     */
    public function countFiltered(array $filters): int
    {
        return $this->filteredQuery($filters)->count();
    }

    /**
     * 筛选出的全部订单，新的在前（管理后台导出，条数由调用方先限制）。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @return list<Order>
     */
    public function allFiltered(array $filters): array
    {
        return $this->filteredQuery($filters)->orderByDesc('id')->get()->all();
    }

    /**
     * 筛选出的订单按 id 从大到小分批处理（商户后台导出）。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @param callable(Collection<int, Order>): mixed $callback
     */
    public function chunkFiltered(array $filters, int $size, callable $callback): void
    {
        $this->filteredQuery($filters)->chunkByIdDesc($size, $callback);
    }

    /**
     * 管理后台订单汇总（按实际状态）：各状态订单数，成功订单的扣款、成本、利润、售后退款合计和平均耗时（秒）。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @return object{order_count: int|string, success_count: int|string, failed_count: int|string, abnormal_count: int|string, timeout_count: int|string, held_count: int|string, amount: string, cost: string, profit: string, after_sale_refund: string, avg_duration: null|float|string}
     */
    public function adminSummary(array $filters): object
    {
        return $this->filteredQuery($filters)->selectRaw(
            "count(*) as order_count,
            coalesce(sum(status = 'success'), 0) as success_count,
            coalesce(sum(status = 'failed'), 0) as failed_count,
            coalesce(sum(status = 'abnormal'), 0) as abnormal_count,
            coalesce(sum(status = 'timeout'), 0) as timeout_count,
            coalesce(sum(status = 'held'), 0) as held_count,
            coalesce(sum(case when status = 'success' then sale_price end), 0) as amount,
            coalesce(sum(case when status = 'success' then cost_price end), 0) as cost,
            coalesce(sum(case when status = 'success' then profit end), 0) as profit,
            coalesce(sum(case when status = 'success' then after_sale_refund end), 0) as after_sale_refund,
            avg(case when status = 'success' and finished_at is not null then timestampdiff(second, created_at, finished_at) end) as avg_duration"
        )->toBase()->first();
    }

    /**
     * 商户后台订单汇总（按商户看到的状态）：订单数、成功数、失败数，成功订单的扣款合计和平均耗时（秒）。
     *
     * @param array<string, mixed> $filters 见 filteredQuery()
     * @return object{order_count: int|string, success_count: int|string, failed_count: int|string, amount: string, avg_duration: null|float|string}
     */
    public function merchantSummary(array $filters): object
    {
        $visible = self::MERCHANT_VISIBLE;

        return $this->filteredQuery($filters)->selectRaw(
            "count(*) as order_count,
            coalesce(sum(status = 'success' and {$visible}), 0) as success_count,
            coalesce(sum(status = 'failed' and {$visible}), 0) as failed_count,
            coalesce(sum(case when status = 'success' and {$visible} then sale_price end), 0) as amount,
            avg(case when status = 'success' and {$visible} and finished_at is not null then timestampdiff(second, created_at, finished_at) end) as avg_duration"
        )->toBase()->first();
    }

    /**
     * 商户后台首页：$since 之后下单的订单数，按商户看到的状态分的处理中、成功、失败数和成功金额。
     *
     * @return array{order_count: int, processing_count: int, success_count: int, failed_count: int, success_amount: string}
     */
    public function merchantTodayStats(int $merchantId, string $since): array
    {
        $base = fn () => $this->newQuery()->where('merchant_id', $merchantId)->where('created_at', '>=', $since);

        return [
            'order_count' => $base()->count(),
            'processing_count' => $this->whereMerchantStatus($base(), 'processing')->count(),
            'success_count' => $this->whereMerchantStatus($base(), 'success')->count(),
            'failed_count' => $this->whereMerchantStatus($base(), 'failed')->count(),
            'success_amount' => bcadd((string) ($this->whereMerchantStatus($base(), 'success')->sum('sale_price') ?? '0'), '0', 2),
        ];
    }

    /**
     * 订单列表的筛选，值由 Service 从请求里解析好（不合法的不带）：
     * merchant_id / supplier_id / product_id / face_value（int）、product_ids（list<int>，按分类筛时）、
     * status（实际状态）/ merchant_status（商户看到的状态，见 MERCHANT_STATUSES）、operator / province / source / batch_no、
     * keyword（平台或商户订单号）+ keyword_order_id（提交单号对应的订单）、cancel_requested（true 只看申请过撤单的）+ cancel_status、
     * mobiles（见 FiltersLists::whereMobiles()）、created_from / created_to（Y-m-d H:i:s）。
     *
     * @param array<string, mixed> $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $builder = $this->newQuery();
        foreach (['merchant_id', 'supplier_id', 'product_id', 'face_value', 'status', 'operator', 'province', 'source', 'batch_no'] as $field) {
            if (isset($filters[$field])) {
                $builder->where($field, $filters[$field]);
            }
        }
        if (isset($filters['product_ids'])) {
            $builder->whereIn('product_id', $filters['product_ids']);
        }
        if (isset($filters['merchant_status'])) {
            $this->whereMerchantStatus($builder, $filters['merchant_status']);
        }
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $attemptOrderId = $filters['keyword_order_id'] ?? null;
            $builder->where(static fn ($q) => $q->where('order_no', $keyword)->orWhere('merchant_order_no', $keyword)
                ->when($attemptOrderId !== null, static fn ($q) => $q->orWhere('id', $attemptOrderId)));
        }
        if (! empty($filters['cancel_requested'])) {
            $builder->whereNotNull('cancel_requested_at');
            if (isset($filters['cancel_status'])) {
                $builder->where('cancel_status', $filters['cancel_status']);
            }
        }
        $this->whereMobiles($builder, $filters['mobiles'] ?? null);
        $this->whereCreatedBetween($builder, $filters);

        return $builder;
    }

    /**
     * 按商户看到的状态筛，和 Order::resultVisibleToMerchant() 一致：人工处理单手动回调之前算处理中。
     */
    private function whereMerchantStatus(Builder $builder, string $status): Builder
    {
        $hidden = static fn ($q) => $q->where('manual_only', true)->whereNull('manual_notified_at');
        if ($status === 'processing') {
            return $builder->where(static fn ($q) => $q->whereIn('status', self::MERCHANT_STATUSES['processing'])
                ->orWhere(static fn ($q) => $hidden($q->whereIn('status', [Order::STATUS_SUCCESS, Order::STATUS_FAILED]))));
        }

        return $builder->whereIn('status', self::MERCHANT_STATUSES[$status])
            ->where(static fn ($q) => $q->where('manual_only', false)->orWhereNotNull('manual_notified_at'));
    }
}
