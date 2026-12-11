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

use App\Dao\MerchantBalanceLogDao;
use App\Dao\MerchantDao;
use App\Dao\OrderAttemptDao;
use App\Dao\OrderCancelDao;
use App\Dao\OrderDao;
use App\Dao\OrderNotifyLogDao;
use App\Dao\ProductDao;
use App\Dao\SupplierDao;
use App\Dao\SupplierProductDao;
use App\Enum\Operator;
use App\Enum\Province;
use App\Model\MerchantBalanceLog;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\OrderCancel;
use App\Model\OrderNotifyLog;
use App\Service\AbstractService;
use App\Service\FiltersByDateRange;
use App\Service\FiltersByMobiles;
use App\Service\Product\ProductStatsService;
use Carbon\CarbonInterface;
use Hyperf\Database\Model\Builder;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 订单中心：列表、汇总、导出、详情（docs/project.md 4.7）。人工处理（查单、置成功 / 失败、冲正、手动回调、撤单、补单）见 OrderHandlingAdminService。
 */
class OrderAdminService extends AbstractService
{
    use FiltersByDateRange;
    use FiltersByMobiles;

    private const MAX_PER_PAGE = 200;

    private const MAX_EXPORT = 10000;

    private const STATUSES = [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT, Order::STATUS_HELD, Order::STATUS_SUCCESS, Order::STATUS_FAILED];

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected OrderAttemptDao $attemptDao;

    #[Inject]
    protected OrderNotifyLogDao $notifyLogDao;

    #[Inject]
    protected MerchantBalanceLogDao $balanceLogDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected SupplierDao $supplierDao;

    #[Inject]
    protected SupplierProductDao $supplierProductDao;

    #[Inject]
    protected ProductDao $productDao;

    #[Inject]
    protected OrderCancelDao $cancelDao;

    /**
     * 筛选下拉框。
     *
     * @return array<string, mixed>
     */
    public function filterOptions(): array
    {
        return [
            // 含已删除的商户（名字带「（已删除）」），还能按商户查历史订单
            'merchants' => $this->merchantDao->optionsWithTrashed(),
            // 含已删除的，方便查历史订单
            'suppliers' => array_map(
                static fn (array $s) => ['id' => $s['id'], 'name' => $s['deleted'] ? $s['name'] . '（已删除）' : $s['name']],
                $this->supplierDao->allWithTrashed()
            ),
            'provinces' => Province::NAMES,
            'face_values' => $this->productDao->distinctFaceValues(),
        ];
    }

    /**
     * 汇总单独一个接口（summary()）：要逐行读金额，数据量大时比查一页慢得多，不能拖住列表。
     *
     * @param array<string, mixed> $query 见 filtered()
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $builder = $this->filtered($query);

        $total = (clone $builder)->count();
        $orders = $builder->orderByDesc('id')->forPage($page, $perPage)->get()->all();

        return ['data' => $this->formatMany($orders), 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 当前筛选条件下全部订单（不只是这一页）的汇总：成功率 = 成功 /（成功 + 失败），成本、利润、扣款合计和平均耗时只算成功的订单。
     *
     * @param array<string, mixed> $query 见 filtered()，和列表用同样的筛选条件
     * @return array{order_count: int, success_count: int, failed_count: int, processing_count: int, abnormal_count: int, timeout_count: int, held_count: int, success_rate: null|string, amount: string, cost: string, profit: string, after_sale_refund: string, avg_duration: null|int}
     */
    public function summary(array $query): array
    {
        $row = $this->filtered($query)->selectRaw(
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
        $orders = (int) $row->order_count;
        $success = (int) $row->success_count;
        $failed = (int) $row->failed_count;

        return [
            'order_count' => $orders,
            'success_count' => $success,
            'failed_count' => $failed,
            // 充值中、等待中、异常、超时、等待处理
            'processing_count' => $orders - $success - $failed,
            'abnormal_count' => (int) $row->abnormal_count,
            'timeout_count' => (int) $row->timeout_count,
            'held_count' => (int) $row->held_count,
            'success_rate' => ProductStatsService::rate($success, $failed),
            'amount' => bcadd((string) $row->amount, '0', 2),
            'cost' => bcadd((string) $row->cost, '0', 2),
            'profit' => bcadd((string) $row->profit, '0', 2),
            'after_sale_refund' => bcadd((string) $row->after_sale_refund, '0', 2),
            'avg_duration' => $row->avg_duration === null ? null : (int) round((float) $row->avg_duration),
        ];
    }

    /**
     * 导出 CSV（Excel 能直接打开），最多 MAX_EXPORT 行。
     *
     * @param array<string, mixed> $query
     */
    public function exportCsv(array $query): string
    {
        $builder = $this->filtered($query);
        if ((clone $builder)->count() > self::MAX_EXPORT) {
            throw new HttpException(422, '一次最多导出 ' . self::MAX_EXPORT . ' 条，请缩小时间范围');
        }
        $rows = $this->formatMany($builder->orderByDesc('id')->get()->all());

        $statusLabels = ['pending' => '充值中', 'processing' => '充值中', 'abnormal' => '异常', 'timeout' => '超时', 'held' => '等待处理', 'success' => '成功', 'failed' => '失败'];
        $lines = [['平台订单号', '商户订单号', '来源', '批次号', '商户', '商品', '手机号', '运营商', '省份', '市', '面值', '扣款金额', '成本', '利润', '售后退款', '供应商', '状态', '失败原因', '下单时间', '完成时间', '耗时（秒）']];
        foreach ($rows as $r) {
            $lines[] = [
                $r['order_no'] . "\t", $r['merchant_order_no'] . "\t", Order::sourceLabel($r['source']), $r['batch_no'] === null ? '' : $r['batch_no'] . "\t", $r['merchant_name'], $r['product_name'], $r['mobile'] . "\t",
                Operator::tryFrom($r['operator'])?->label() ?? $r['operator'], $r['province'], $r['city'] ?? '', $r['face_value'], $r['sale_price'],
                $r['cost_price'] ?? '', $r['profit'] ?? '', bccomp($r['after_sale_refund'], '0', 2) > 0 ? $r['after_sale_refund'] : '', $r['supplier_name'] ?? '', ($statusLabels[$r['status']] ?? $r['status']) . ($r['abnormal'] && $r['status'] !== Order::STATUS_ABNORMAL ? '（异常）' : ''), $r['fail_reason'] ?? '',
                $r['created_at'], $r['finished_at'] ?? '', $r['duration'] ?? '',
            ];
        }
        $out = fopen('php://temp', 'r+');
        foreach ($lines as $line) {
            fputcsv($out, $line, ',', '"', '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        // 带 BOM，Excel 才认得 UTF-8 中文
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $order = $this->findOrFail($id);
        $attempts = $this->attemptDao->forOrder($order->id);
        $suppliers = $this->supplierDao->namesWithTrashed($attempts->pluck('supplier_id')->unique()->values()->all());
        $supplierProducts = $this->supplierProductDao->namesWithTrashed($attempts->pluck('supplier_product_id')->unique()->values()->all());

        return $this->formatMany([$order])[0] + [
            'warnings' => $this->warnings($order, $attempts->all()),
            'attempts' => $attempts->map(static fn (OrderAttempt $a) => [
                'id' => $a->id,
                'attempt_no' => $a->attempt_no,
                'supplier_id' => $a->supplier_id,
                'supplier_name' => $suppliers[$a->supplier_id] ?? null,
                'supplier_product_name' => $supplierProducts[$a->supplier_product_id] ?? null,
                'cost_price' => $a->cost_price,
                'supplier_order_no' => $a->supplier_order_no,
                'status' => $a->status,
                'message' => $a->message,
                'request' => $a->request,
                'response' => $a->response,
                'submitted_at' => $a->submitted_at?->toDateTimeString(),
                'last_queried_at' => $a->last_queried_at?->toDateTimeString(),
                'query_status' => $a->query_status,
                'query_message' => $a->query_message,
                'query_request' => $a->query_request,
                'query_response' => $a->query_response,
                // 最后一次查单时接口通不通：HTTP 状态码，0 = 没拿到响应（连不上、超时），null = 没记录
                'query_http_status' => $a->query_http_status,
                'finished_at' => $a->finished_at?->toDateTimeString(),
                // 提交给供应商到出结果（回调或查单）的秒数
                'duration' => self::seconds($a->submitted_at, $a->finished_at),
            ])->values()->all(),
            'cancels' => $this->cancelDao->forOrder($order->id)->map(static fn (OrderCancel $c) => [
                'id' => $c->id,
                'attempt_no' => $attempts->firstWhere('id', $c->attempt_id)?->attempt_no,
                'source' => $c->source,
                'reason' => $c->reason,
                'status' => $c->status,
                'message' => $c->message,
                'request' => $c->request,
                'response' => $c->response,
                'created_at' => $c->created_at?->toDateTimeString(),
            ])->values()->all(),
            'notify_logs' => $this->notifyLogDao->forOrder($order->id)
                ->map(static fn (OrderNotifyLog $l) => [
                    'attempt_no' => $l->attempt_no,
                    'http_status' => $l->http_status,
                    'response' => $l->response,
                    'success' => $l->success,
                    'created_at' => $l->created_at?->toDateTimeString(),
                ])->values()->all(),
            'balance_logs' => $this->balanceLogDao->forOrder($order->id)
                ->map(static fn (MerchantBalanceLog $l) => [
                    'type' => $l->type,
                    'amount' => $l->amount,
                    'balance_after' => $l->balance_after,
                    'created_at' => $l->created_at?->toDateTimeString(),
                ])->values()->all(),
        ];
    }

    public function findOrFail(int $id): Order
    {
        $order = $this->orderDao->find($id);
        if (! $order) {
            throw new HttpException(404, '订单不存在');
        }

        return $order;
    }

    /**
     * 没传日期、也不是按单号 / 手机号 / 未完成状态查时，默认只查当天（见 FiltersByDateRange）。
     *
     * @param array<string, mixed> $query merchant_id / supplier_id / product_id / face_value / status / operator / province / keyword（平台 / 商户订单号或提交单号）/ batch_no（批次号，精确匹配）/ source（api / batch）/ cancel（1 只看申请过撤单的）/ cancel_status（cancelling / cancelled / rejected，配合 cancel）
     *                                    / mobile（可多个，见 FiltersByMobiles）/ created_from / created_to
     */
    private function filtered(array $query): Builder
    {
        $builder = $this->orderDao->newQuery();
        foreach (['merchant_id', 'supplier_id', 'product_id', 'face_value'] as $field) {
            if (isset($query[$field]) && is_numeric($query[$field])) {
                $builder->where($field, (int) $query[$field]);
            }
        }
        if (in_array($query['status'] ?? null, self::STATUSES, true)) {
            $builder->where('status', $query['status']);
        }
        if (is_string($query['operator'] ?? null) && Operator::tryFrom($query['operator']) !== null) {
            $builder->where('operator', $query['operator']);
        }
        if (is_string($query['province'] ?? null) && Province::isValid($query['province'])) {
            $builder->where('province', $query['province']);
        }
        $keyword = trim((string) ($query['keyword'] ?? ''));
        if ($keyword !== '') {
            // 提交单号 = 平台订单号 + 两位序号，供应商那边看到的是它，也能搜
            $attemptOrderId = $this->attemptDao->orderIdForAttemptNo($keyword);
            $builder->where(fn ($q) => $q->where('order_no', $keyword)->orWhere('merchant_order_no', $keyword)
                ->when($attemptOrderId !== null, fn ($q) => $q->orWhere('id', $attemptOrderId)));
        }
        $batchNo = trim(is_string($query['batch_no'] ?? null) ? $query['batch_no'] : '');
        if ($batchNo !== '') {
            $builder->where('batch_no', $batchNo);
        }
        if (in_array($query['source'] ?? null, Order::SOURCES, true)) {
            $builder->where('source', $query['source']);
        }
        // 撤单订单页：申请过撤单的，可再按撤单状态筛
        $cancelled = in_array($query['cancel'] ?? null, [1, '1', true, 'true'], true);
        if ($cancelled) {
            $builder->whereNotNull('cancel_requested_at');
            if (in_array($query['cancel_status'] ?? null, [Order::CANCEL_CANCELLING, Order::CANCEL_CANCELLED, Order::CANCEL_REJECTED], true)) {
                $builder->where('cancel_status', $query['cancel_status']);
            }
        }
        $byMobile = $this->applyMobileFilter($builder, $query['mobile'] ?? null);
        // 未完成的订单（尤其是异常、等待处理订单）不管多久都要能看到，数量也少，不加默认时间范围
        $unfinished = in_array($query['status'] ?? null, Order::UNFINISHED, true);
        $this->applyDateRange($builder, $query, $keyword !== '' || $batchNo !== '' || $byMobile || $unfinished || $cancelled, 1);

        return $builder;
    }

    /**
     * @param list<Order> $orders
     * @return list<array<string, mixed>>
     */
    private function formatMany(array $orders): array
    {
        $merchants = $this->merchantDao->namesWithTrashed(array_values(array_unique(array_map(static fn (Order $o) => $o->merchant_id, $orders))));
        $suppliers = $this->supplierDao->namesWithTrashed(array_values(array_filter(array_unique(array_map(static fn (Order $o) => $o->supplier_id, $orders)))));
        $supplierProducts = $this->supplierProductDao->namesWithTrashed(array_values(array_filter(array_unique(array_map(static fn (Order $o) => $o->supplier_product_id, $orders)))));
        $unclear = $this->attemptDao->unclearProcessing(array_map(static fn (Order $o) => $o->id, $orders));

        return array_map(static fn (Order $o) => [
            'id' => $o->id,
            'order_no' => $o->order_no,
            'merchant_id' => $o->merchant_id,
            'merchant_name' => $merchants[$o->merchant_id] ?? null,
            'merchant_order_no' => $o->merchant_order_no,
            // 下单来源（api 开放接口 / batch 商户后台批量下单）和批次号
            'source' => $o->source,
            'batch_no' => $o->batch_no,
            'product_id' => $o->product_id,
            'product_code' => $o->product_code,
            'product_name' => $o->product_name,
            'mobile' => $o->mobile,
            'operator' => $o->operator,
            'province' => $o->province,
            // 号码归属的市（统一写法），号段库查不到的为空
            'city' => $o->city,
            'face_value' => $o->face_value,
            'sale_price' => $o->sale_price,
            'cost_price' => $o->cost_price,
            // 利润 = 扣款 - 成本 - 售后退款，成功时写入；失败（含冲正）为空
            'profit' => $o->profit,
            // 累计售后退款
            'after_sale_refund' => $o->after_sale_refund,
            // 改失败（冲正、置失败、手动回调失败）时会退给商户的金额：扣款 - 售后退款
            'refundable_amount' => $o->refundableAmount(),
            'supplier_id' => $o->supplier_id,
            'supplier_name' => $o->supplier_id ? ($suppliers[$o->supplier_id] ?? null) : null,
            'supplier_product_id' => $o->supplier_product_id,
            'supplier_product_name' => $o->supplier_product_id ? ($supplierProducts[$o->supplier_product_id] ?? null) : null,
            'status' => $o->status,
            // 列表标「异常」：已转异常，或还在充值中但上游返回不明确；abnormal_reason 说明原因
            'abnormal' => $o->flaggedAbnormal(isset($unclear[$o->id])),
            'abnormal_reason' => match (true) {
                $o->status === Order::STATUS_ABNORMAL => $o->manual_only ? '提交给供应商时接口异常，转人工处理' : '下单后长时间没有结果，转人工处理',
                $o->flaggedAbnormal(isset($unclear[$o->id])) => '上游返回不明确：' . $unclear[$o->id],
                default => null,
            },
            'fail_reason' => $o->fail_reason,
            // 撤单：cancelling 撤单中 / cancelled 已撤单 / rejected 撤单失败，没申请过为 null
            'cancel_status' => $o->cancel_status,
            'cancel_requested_at' => $o->cancel_requested_at?->toDateTimeString(),
            // 商户回调地址（notify_url）不返回给前端
            'notify_status' => $o->notify_status,
            'notified_at' => $o->notified_at?->toDateTimeString(),
            // 人工处理单：提交时接口异常，查单结果只记录；上游回调明确成功 / 失败时交回正常流程
            'manual_only' => $o->manual_only,
            // 最近一次手动回调；回调过之后上游结果不再推给商户
            'manual_notified_at' => $o->manual_notified_at?->toDateTimeString(),
            'created_at' => $o->created_at?->toDateTimeString(),
            'finished_at' => $o->finished_at?->toDateTimeString(),
            // 下单受理到出结果（成功或失败）的秒数，还没结果时为 null
            'duration' => self::seconds($o->created_at, $o->finished_at),
        ], $orders);
    }

    /**
     * 详情页标红的提醒：上游结果和订单结果矛盾（可能资损），以及人工处理单待办。
     *
     * @param list<OrderAttempt> $attempts
     * @return list<string>
     */
    private function warnings(Order $order, array $attempts): array
    {
        $warnings = [];
        $statuses = array_map(static fn (OrderAttempt $a) => $a->status, $attempts);
        if ($order->status === Order::STATUS_FAILED && in_array(OrderAttempt::STATUS_SUCCESS, $statuses, true)) {
            $warnings[] = '有供应商提交是成功的，但订单是失败（已退款），请核对资金';
        }
        if ($order->status === Order::STATUS_SUCCESS && $attempts !== [] && end($attempts)->status === OrderAttempt::STATUS_FAILED) {
            $warnings[] = '最后一次供应商提交是失败的，但订单是成功，请核对是否到账';
        }
        // 提交已有结果，后来查单查到的是相反的结果：上游可能撤销了或者记错了
        $labels = [OrderAttempt::STATUS_SUCCESS => '成功', OrderAttempt::STATUS_FAILED => '失败'];
        foreach ($attempts as $a) {
            if (isset($labels[$a->status], $labels[$a->query_status ?? '']) && $a->query_status !== $a->status) {
                $warnings[] = "提交 {$a->attempt_no} 是{$labels[$a->status]}，但最后一次查单上游返回{$labels[$a->query_status]}，请到上游核对";
            }
        }
        if ($order->status === Order::STATUS_HELD) {
            $last = $attempts === [] ? null : end($attempts);
            $warnings[] = '等待处理（压单）：供应商明确失败' . ($last?->message ? "（{$last->message}）" : '') . '，按分类设置没有换下一家、没有退款，商户后台显示「等待处理」（开放接口查单、回调仍是处理中）。请「重新提交」给供应商，或「置为失败并退款」';
        }
        if ($order->isCancelling()) {
            $warnings[] = '撤单中：已向上游申请撤单，等上游结果。上游失败会直接失败退款并通知商户（不换下一家、不压单），上游成功照常改成功';
        }
        if ($order->manual_only && $order->manual_notified_at === null) {
            $warnings[] = $order->isFinal()
                ? '人工处理单：结果还没有回调给商户（商户查单看到的是处理中），核实无误后请点「手动回调」'
                : '人工处理单：提交时接口异常，定时查单结果只记录不自动处理；上游回调或点「向供应商查单」拿到明确成功 / 失败时会自动处理。也可以到上游核实后置为成功 / 失败，或确认上游没有充上后手动补单';
        }

        return $warnings;
    }

    private static function seconds(?CarbonInterface $from, ?CarbonInterface $to): ?int
    {
        return $from === null || $to === null ? null : max(0, $to->getTimestamp() - $from->getTimestamp());
    }
}
