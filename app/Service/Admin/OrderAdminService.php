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
use App\Dao\MerchantBalanceLogDao;
use App\Dao\MerchantDao;
use App\Dao\OrderAttemptDao;
use App\Dao\OrderCancelDao;
use App\Dao\OrderDao;
use App\Dao\OrderNotifyLogDao;
use App\Dao\ProductDao;
use App\Dao\SupplierDao;
use App\Dao\SupplierProductDao;
use App\Dao\SupplierProductOperatorDao;
use App\Enum\Operator;
use App\Enum\Province;
use App\Exception\OrderCancelException;
use App\Model\AdminUser;
use App\Model\MerchantBalanceLog;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\OrderCancel;
use App\Model\OrderNotifyLog;
use App\Service\AbstractService;
use App\Service\FiltersByDateRange;
use App\Service\FiltersByMobiles;
use App\Service\Order\OrderCancelService;
use App\Service\Order\OrderDispatcher;
use App\Service\Order\OrderProcessService;
use App\Service\Product\ProductRouteService;
use App\Service\Product\ProductStatsService;
use App\Support\RedisLock;
use Carbon\CarbonInterface;
use Hyperf\Coroutine\Parallel;
use Hyperf\Database\Model\Builder;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Throwable;

/**
 * 订单中心：列表、详情、导出，以及人工处理（docs/project.md 4.7）。
 *
 * - 置成功 / 置失败只对异常订单；冲正只对成功订单，要单独权限；三者都必须写备注，都记操作日志；
 * - 置失败、冲正都会退款并通知商户；人工处理单（提交时接口异常）不自动通知，人工手动回调；
 * - 手动回调对所有订单都可以（也能批量）：人工选成功或失败、写备注，订单按选的结果改（失败退款，失败改成功重新扣款，
 *   成功改失败要冲正权限），再开新一轮通知，之前排队的通知作废；回调过之后上游结果只记录、不再改订单和推给商户；
 * - 手动补单只对异常订单：同一笔订单重新提交给指定的供应商商品，不新建订单、不重复扣款；
 *   原来还在处理中的提交记为「人工确认上游未成功」，补单前必须先到上游确认原单没有充上，否则会重复充值；
 * - 等待处理订单（held，分类开了压单，供应商明确失败后押着）：可以重新提交（就是手动补单）、置失败退款，
 *   不能置成功（所有提交都是明确失败）。重新提交可以选全部启用中的供应商商品（不限平台商品绑定的，要支持这个号码的运营商），
 *   批量重新提交时所有订单提交给同一个供应商商品，只能选同一面值的订单。重新提交后再失败又会压单；
 * - 撤单（OrderCancelService）：管理员也能撤，不受商品分类撤单开关限制，备注选填；列表 cancel=1 只看申请过撤单的订单
 *   （撤单订单页，不限日期），详情带每次撤单请求的记录。
 */
class OrderAdminService extends AbstractService
{
    use FiltersByDateRange;
    use FiltersByMobiles;
    use ValidatesAdminInput;

    private const MODULE = 'order';

    private const MAX_PER_PAGE = 200;

    private const MAX_EXPORT = 10000;

    private const MAX_BATCH_NOTIFY = 100;

    private const MAX_BATCH_RESUPPLY = 100;

    /** 批量查单一次最多几笔：每笔要实时调上游，最慢 10 秒左右 */
    private const MAX_BATCH_QUERY = 50;

    /** 批量查单同时查几笔，别把上游的查单接口打满 */
    private const BATCH_QUERY_CONCURRENCY = 5;

    private const STATUSES = [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT, Order::STATUS_HELD, Order::STATUS_SUCCESS, Order::STATUS_FAILED];

    /** 可以人工置成功的状态 */
    private const MANUAL_STATUSES = [Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT];

    /** 可以人工置失败、手动补单（等待处理的叫重新提交）的状态 */
    private const RESOLVABLE_STATUSES = [Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT, Order::STATUS_HELD];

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
    protected SupplierProductOperatorDao $supplierProductOperatorDao;

    #[Inject]
    protected ProductDao $productDao;

    #[Inject]
    protected OrderProcessService $processService;

    #[Inject]
    protected OrderDispatcher $dispatcher;

    #[Inject]
    protected ProductRouteService $routeService;

    #[Inject]
    protected RedisLock $lock;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    #[Inject]
    protected AdminRolePermissionDao $rolePermissionDao;

    #[Inject]
    protected OrderCancelDao $cancelDao;

    #[Inject]
    protected OrderCancelService $cancelService;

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
            'notify_logs' => $this->notifyLogDao->newQuery()->where('order_id', $order->id)->orderBy('id')->get()
                ->map(static fn (OrderNotifyLog $l) => [
                    'attempt_no' => $l->attempt_no,
                    'http_status' => $l->http_status,
                    'response' => $l->response,
                    'success' => $l->success,
                    'created_at' => $l->created_at?->toDateTimeString(),
                ])->values()->all(),
            'balance_logs' => $this->balanceLogDao->newQuery()->where('order_id', $order->id)->orderBy('id')->get()
                ->map(static fn (MerchantBalanceLog $l) => [
                    'type' => $l->type,
                    'amount' => $l->amount,
                    'balance_after' => $l->balance_after,
                    'created_at' => $l->created_at?->toDateTimeString(),
                ])->values()->all(),
        ];
    }

    /**
     * 人工查单：这笔订单的每个提交都立即查一次单，结果和报文记在提交上。还在处理中的按结果更新订单：成功改成功并通知商户，
     * 失败换下一个供应商（异常订单、人工处理单也一样，见 OrderProcessService::queryAttempt()）；已经有结果的只记录，方便核对上游现在的状态。
     * 返回详情和这次每个提交查到的结果，前端据此提示下一步。
     *
     * @return array<string, mixed>
     */
    public function query(AdminUser $operator, int $id, ?string $ip): array
    {
        $order = $this->findOrFail($id);
        // supplier_id 只给批量查单显示供应商名用，单笔查单的返回保持原样
        $results = array_map(static fn (array $r) => array_diff_key($r, ['supplier_id' => true]), $this->queryOrderAttempts($order));
        $this->operationLogDao->record($operator->id, self::MODULE, 'query_order', 'order', $order->id, null, ['results' => $results], $ip);

        return $this->detail($order->id) + ['query_results' => $results];
    }

    /**
     * 批量向供应商查单：每笔按人工查单（query()）同样的规则，把它的每个提交都查一次，还在处理中的按结果处理
     * （成功改成功并通知商户、失败换下一个供应商、异常订单上游查不到的置失败退款）。
     * 同时最多查 BATCH_QUERY_CONCURRENCY 笔，一次最多 MAX_BATCH_QUERY 笔；没提交过的跳过，单笔出错不影响其他的。
     * 每笔查了的记一条操作日志。
     *
     * @return array{total: int, queried: int, changed: int, items: list<array<string, mixed>>}
     */
    public function batchQuery(AdminUser $operator, mixed $ids, ?string $ip): array
    {
        $ids = is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
        if ($ids === [] || count($ids) > self::MAX_BATCH_QUERY) {
            throw new HttpException(422, '请选择订单，一次最多 ' . self::MAX_BATCH_QUERY . ' 笔');
        }
        $orders = $this->orderDao->newQuery()->whereIn('id', $ids)->get()->keyBy('id');
        $parallel = new Parallel(self::BATCH_QUERY_CONCURRENCY);
        foreach ($ids as $id) {
            $order = $orders->get($id);
            if ($order !== null) {
                $parallel->add(function () use ($order) {
                    try {
                        return ['results' => $this->queryOrderAttempts($order), 'error' => null];
                    } catch (HttpException $e) {
                        return ['results' => [], 'error' => $e->getMessage(), 'skipped' => true];
                    } catch (Throwable $e) {
                        return ['results' => [], 'error' => '查单出错：' . $e->getMessage()];
                    }
                }, $id);
            }
        }
        $outcomes = $parallel->wait(false);
        $after = $this->orderDao->newQuery()->whereIn('id', $ids)->pluck('status', 'id')->all();
        $supplierIds = [];
        foreach ($outcomes as $outcome) {
            foreach ($outcome['results'] ?? [] as $r) {
                $supplierIds[$r['supplier_id']] = $r['supplier_id'];
            }
        }
        $suppliers = $this->supplierDao->namesWithTrashed(array_values($supplierIds));

        $items = [];
        $queried = $changed = 0;
        foreach ($ids as $id) {
            $order = $orders->get($id);
            $outcome = $outcomes[$id] ?? null;
            $results = array_map(static fn (array $r) => $r + ['supplier_name' => $suppliers[$r['supplier_id']] ?? null], $outcome['results'] ?? []);
            $statusAfter = $after[$id] ?? null;
            if ($order !== null && $results !== []) {
                ++$queried;
                $this->operationLogDao->record($operator->id, self::MODULE, 'query_order', 'order', $order->id, null, ['results' => $results, 'batch' => true], $ip);
                if ($statusAfter !== $order->status) {
                    ++$changed;
                }
            }
            $items[] = [
                'id' => $id,
                'order_no' => $order?->order_no,
                'mobile' => $order?->mobile,
                'status_before' => $order?->status,
                'status_after' => $statusAfter,
                'results' => $results,
                'error' => $order === null ? '订单不存在' : ($outcome === null ? '查单出错' : $outcome['error']),
                'skipped' => $order === null || ($outcome['skipped'] ?? false),
            ];
        }

        return ['total' => count($ids), 'queried' => $queried, 'changed' => $changed, 'items' => $items];
    }

    /**
     * @return array<string, mixed>
     */
    public function confirmSuccess(AdminUser $operator, int $id, mixed $remark, ?string $ip): array
    {
        $order = $this->findOrFail($id);
        $remark = $this->requiredString($remark, '备注', 200);
        if (! in_array($order->status, self::MANUAL_STATUSES, true)) {
            throw new HttpException(422, '只有异常、超时订单可以人工置成功');
        }
        if (! $this->processService->confirmSuccess($order, $remark)) {
            throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'confirm_order_success', 'order', $order->id, ['status' => $order->status], ['status' => Order::STATUS_SUCCESS, 'remark' => $remark], $ip);

        return $this->detail($order->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function confirmFailed(AdminUser $operator, int $id, mixed $remark, ?string $ip): array
    {
        $order = $this->findOrFail($id);
        $remark = $this->requiredString($remark, '备注', 200);
        if (! in_array($order->status, self::RESOLVABLE_STATUSES, true)) {
            throw new HttpException(422, '只有异常、超时、等待处理订单可以人工置失败');
        }
        if (! $this->processService->confirmFailed($order, $remark)) {
            throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'confirm_order_failed', 'order', $order->id, ['status' => $order->status], ['status' => Order::STATUS_FAILED, 'refund' => $this->findOrFail($order->id)->refundableAmount(), 'remark' => $remark], $ip);

        return $this->detail($order->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function reverse(AdminUser $operator, int $id, mixed $remark, ?string $ip): array
    {
        $order = $this->findOrFail($id);
        $this->assertMerchantNotDeleted($order);
        $remark = $this->requiredString($remark, '冲正原因', 200);
        if ($order->status !== Order::STATUS_SUCCESS) {
            throw new HttpException(422, '只有成功的订单可以冲正');
        }
        if (! $this->processService->reverse($order, $remark)) {
            throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'reverse_order', 'order', $order->id, ['status' => $order->status], ['status' => Order::STATUS_FAILED, 'refund' => $this->findOrFail($order->id)->refundableAmount(), 'remark' => $remark], $ip);

        return $this->detail($order->id);
    }

    /**
     * 手动回调：人工选成功或失败，订单按选的结果改（任何状态都可以，见 OrderProcessService::settleManually()），再推给商户。
     *
     * @return array<string, mixed>
     */
    public function manualNotify(AdminUser $operator, int $id, mixed $result, mixed $remark, ?string $ip): array
    {
        $to = $this->notifyResult($result);
        $remark = $this->requiredString($remark, '备注', 200);
        $this->settleAndNotify($operator, $this->findOrFail($id), $to, $remark, $ip);

        return $this->detail($id);
    }

    /**
     * 批量手动回调：同一个结果、同一条备注，逐笔处理，单笔失败不影响其他的。
     *
     * @return array{total: int, succeeded: int, failures: list<array{id: int, order_no: null|string, message: string}>}
     */
    public function batchManualNotify(AdminUser $operator, mixed $ids, mixed $result, mixed $remark, ?string $ip): array
    {
        $to = $this->notifyResult($result);
        $remark = $this->requiredString($remark, '备注', 200);
        $ids = is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
        if ($ids === [] || count($ids) > self::MAX_BATCH_NOTIFY) {
            throw new HttpException(422, '请选择订单，一次最多 ' . self::MAX_BATCH_NOTIFY . ' 笔');
        }
        $orders = $this->orderDao->newQuery()->whereIn('id', $ids)->get()->keyBy('id');
        $failures = [];
        foreach ($ids as $id) {
            $order = $orders->get($id);
            try {
                if ($order === null) {
                    throw new HttpException(404, '订单不存在');
                }
                $this->settleAndNotify($operator, $order, $to, $remark, $ip);
            } catch (HttpException $e) {
                $failures[] = ['id' => $id, 'order_no' => $order?->order_no, 'message' => $e->getMessage()];
            }
        }

        return ['total' => count($ids), 'succeeded' => count($ids) - count($failures), 'failures' => $failures];
    }

    /**
     * 撤单：规则见 OrderCancelService，管理员不受商品分类的撤单开关限制。撤不了的 422，带上游的原话。
     *
     * @return array<string, mixed> cancel_status / message / 最新的订单详情 order
     */
    public function cancel(AdminUser $operator, int $id, mixed $remark, ?string $ip): array
    {
        $order = $this->findOrFail($id);
        $remark = $this->optionalRemark($remark);
        try {
            $outcome = $this->cancelService->cancel($order, OrderCancel::SOURCE_ADMIN, $operator->id, $remark, false);
        } catch (OrderCancelException $e) {
            throw new HttpException(422, $e->detail ?? $e->getMessage());
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'cancel_order', 'order', $order->id, ['status' => $order->status, 'cancel_status' => $order->cancel_status], $outcome + ['remark' => $remark], $ip);

        return $outcome + ['order' => $this->detail($order->id)];
    }

    /**
     * 手动补单可选的供应商商品：这笔订单现在能走的全部候选，标出试过的。
     *
     * @return list<array<string, mixed>>
     */
    public function resupplyOptions(int $id): array
    {
        $order = $this->findOrFail($id);
        $tried = $this->attemptDao->forOrder($order->id)->pluck('supplier_product_id')->map(static fn ($v) => (int) $v)->all();
        $candidates = $this->routeService->candidates([$order->product_id], $order->operator, $order->province)[$order->product_id] ?? [];

        return array_map(static fn (array $c) => [
            'supplier_product_id' => $c['supplier_product_id'],
            'supplier_product_name' => $c['supplier_product_name'],
            'supplier_name' => $c['supplier_name'],
            'cost_price' => $c['cost_price'],
            'priority' => $c['priority'],
            'tried' => in_array($c['supplier_product_id'], $tried, true),
        ], $candidates);
    }

    /**
     * 手动补单：异常、超时、等待处理订单重新提交给指定的供应商商品（同一笔订单，不重复扣款），提交在队列里异步进行。
     * 异常、超时订单只能选这笔订单现在能走的候选；等待处理订单可以选全部启用中的供应商商品（见 assertResubmittable()），
     * 它的提交都已明确失败，没有要关掉的提交，备注选填，再失败又会压单。
     *
     * @return array<string, mixed>
     */
    public function resupply(AdminUser $operator, int $id, mixed $supplierProductId, mixed $remark, ?string $ip): array
    {
        $order = $this->findOrFail($id);
        if (! in_array($order->status, self::RESOLVABLE_STATUSES, true)) {
            throw new HttpException(422, '只有异常、超时、等待处理订单可以手动补单');
        }
        // 等待处理订单的提交都已明确失败，重新提交不用写备注；异常、超时的补单要写清楚上游核实的结果
        $remark = $order->status === Order::STATUS_HELD ? $this->optionalRemark($remark) : $this->requiredString($remark, '备注', 200);
        $spId = is_numeric($supplierProductId) ? (int) $supplierProductId : 0;
        if ($order->status === Order::STATUS_HELD) {
            $this->assertResubmittable($order, $spId);
        } elseif (! in_array($spId, array_column($this->resupplyOptions($order->id), 'supplier_product_id'), true)) {
            throw new HttpException(422, '请选择这笔订单现在能走的供应商商品');
        }
        // 和提交任务用同一把锁，防止补单时正好有提交在进行
        $token = $this->lock->acquire("order:submit:{$order->id}", 60);
        if ($token === null) {
            throw new HttpException(422, '订单正在提交中，请稍后再试');
        }
        try {
            $previous = [];
            foreach ($this->attemptDao->forOrder($order->id) as $attempt) {
                if ($this->attemptDao->transition($attempt->id, OrderAttempt::STATUS_PROCESSING, OrderAttempt::STATUS_FAILED, [
                    'message' => mb_substr("人工确认上游未成功（补单）：{$remark}", 0, 255),
                    'finished_at' => date('Y-m-d H:i:s'),
                ])) {
                    $previous[] = $attempt->attempt_no;
                }
            }
            // 补单后按正常流程自动处理；补单时再出接口异常会重新标为人工处理单
            if (! $this->orderDao->transition($order->id, self::RESOLVABLE_STATUSES, Order::STATUS_PROCESSING, ['manual_only' => false])) {
                throw new HttpException(422, '订单状态已经变了，请刷新');
            }
        } finally {
            $this->lock->release("order:submit:{$order->id}", $token);
        }
        $this->dispatcher->submit($order->id, 0, $spId);
        $this->operationLogDao->record($operator->id, self::MODULE, 'resupply_order', 'order', $order->id, ['status' => $order->status, 'closed_attempts' => $previous], [
            'status' => Order::STATUS_PROCESSING,
            'supplier_product_id' => $spId,
            'remark' => $remark,
        ], $ip);

        return $this->detail($order->id);
    }

    /**
     * 等待处理订单重新提交可选的供应商商品：全部启用中的（供应商也启用），按供应商分组，带面值、成本和支持的运营商。
     * 前端先选供应商、再选运营商、再选商品。
     *
     * @return list<array{supplier_id: int, supplier_name: string, products: list<array{supplier_product_id: int, name: string, face_value: int, cost_price: string, operators: list<string>}>}>
     */
    public function resubmitOptions(): array
    {
        $rows = $this->supplierProductDao->activeWithSupplier();
        $operators = $this->supplierProductOperatorDao->operatorsFor(array_map(static fn ($r) => (int) $r->supplier_product_id, $rows));
        $suppliers = [];
        foreach ($rows as $r) {
            $suppliers[$r->supplier_id] ??= ['supplier_id' => (int) $r->supplier_id, 'supplier_name' => $r->supplier_name, 'products' => []];
            $suppliers[$r->supplier_id]['products'][] = [
                'supplier_product_id' => (int) $r->supplier_product_id,
                'name' => $r->supplier_product_name,
                'face_value' => (int) $r->face_value,
                'cost_price' => $r->cost_price,
                'operators' => $operators[$r->supplier_product_id] ?? [],
            ];
        }

        return array_values($suppliers);
    }

    /**
     * 批量重新提交等待处理订单：同一个供应商商品、同一条备注（选填），逐笔处理，单笔失败（不是等待处理了、运营商不支持等）不影响其他的。
     * 选中的订单面值必须相同（同一个供应商商品给不同面值充值会充错金额）。
     *
     * @return array{total: int, succeeded: int, failures: list<array{id: int, order_no: null|string, message: string}>}
     */
    public function batchResupply(AdminUser $operator, mixed $ids, mixed $supplierProductId, mixed $remark, ?string $ip): array
    {
        $remark = $this->optionalRemark($remark);
        $ids = is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
        if ($ids === [] || count($ids) > self::MAX_BATCH_RESUPPLY) {
            throw new HttpException(422, '请选择订单，一次最多 ' . self::MAX_BATCH_RESUPPLY . ' 笔');
        }
        $spId = is_numeric($supplierProductId) ? (int) $supplierProductId : 0;
        if ($this->routeService->manualCandidate($spId) === null) {
            throw new HttpException(422, '请选择启用中的供应商商品');
        }
        $orders = $this->orderDao->newQuery()->whereIn('id', $ids)->get()->keyBy('id');
        $faceValues = $orders->pluck('face_value')->unique()->sort()->values()->all();
        if (count($faceValues) > 1) {
            throw new HttpException(422, '只能批量重新提交同一面值的订单，选中的订单有 ' . implode('、', $faceValues) . ' 元几种面值');
        }
        $failures = [];
        foreach ($ids as $id) {
            $order = $orders->get($id);
            try {
                if ($order === null) {
                    throw new HttpException(404, '订单不存在');
                }
                if ($order->status !== Order::STATUS_HELD) {
                    throw new HttpException(422, '不是等待处理订单');
                }
                $this->resupply($operator, $order->id, $spId, $remark, $ip);
            } catch (HttpException $e) {
                $failures[] = ['id' => $id, 'order_no' => $order?->order_no, 'message' => $e->getMessage()];
            }
        }

        return ['total' => count($ids), 'succeeded' => count($ids) - count($failures), 'failures' => $failures];
    }

    /**
     * 这笔订单的每个提交都立即查一次单（人工查单、批量查单共用）。
     *
     * @return list<array<string, mixed>>
     */
    private function queryOrderAttempts(Order $order): array
    {
        $attempts = $this->attemptDao->forOrder($order->id);
        if ($attempts->isEmpty()) {
            throw new HttpException(422, '这个订单还没有提交给供应商，没法查单');
        }
        $results = [];
        foreach ($attempts as $attempt) {
            $before = $this->orderDao->find($order->id)?->status;
            $result = $this->processService->queryAttempt($attempt, true);
            // 异常订单上游查不到订单被置为失败：提交可能早已被定时查单记成失败，也算这次处理了
            $failedNotFound = $result->notFound && $before === Order::STATUS_ABNORMAL && $this->orderDao->find($order->id)?->status === Order::STATUS_FAILED;
            $results[] = [
                'attempt_no' => $attempt->attempt_no,
                'supplier_id' => $attempt->supplier_id,
                'status' => $result->status->value,
                'message' => $result->message,
                // 接口通不通：HTTP 状态码，0 = 没拿到响应（连不上、超时）
                'http_status' => $result->httpStatus,
                // 上游明确回复查不到这笔订单（异常订单人工查单时据此置失败并通知商户）
                'not_found' => $result->notFound,
                // 提交本来还在处理中、这次按查单结果处理了；已有结果的只记录
                'applied' => $attempt->status === OrderAttempt::STATUS_PROCESSING || $failedNotFound,
            ];
        }

        return $results;
    }

    private function notifyResult(mixed $result): string
    {
        if (! in_array($result, [Order::STATUS_SUCCESS, Order::STATUS_FAILED], true)) {
            throw new HttpException(422, '请选择回调成功还是失败');
        }

        return $result;
    }

    /**
     * 按选的结果改订单，再开新一轮通知（从第 1 次开始，失败按间隔重试），之前排队的通知作废。
     * 成功改失败相当于冲正，要有冲正权限。和提交任务用同一把锁，防止正好有提交在进行。
     */
    private function settleAndNotify(AdminUser $operator, Order $order, string $to, string $remark, ?string $ip): void
    {
        $this->assertMerchantNotDeleted($order);
        if ($order->status === Order::STATUS_SUCCESS && $to === Order::STATUS_FAILED && ! $this->rolePermissionDao->roleHasPermission($operator->role_id, 'order.reverse')) {
            throw new HttpException(403, '成功的订单回调失败（冲正）需要订单冲正权限');
        }
        $token = $this->lock->acquire("order:submit:{$order->id}", 60);
        if ($token === null) {
            throw new HttpException(422, '订单正在提交给供应商，请稍后再试');
        }
        try {
            if (! $this->processService->settleManually($order, $to, $remark)) {
                throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
            }
        } finally {
            $this->lock->release("order:submit:{$order->id}", $token);
        }
        $this->orderDao->newQuery()->where('id', $order->id)->increment('notify_round', 1, [
            'manual_notified_at' => date('Y-m-d H:i:s'),
            'notify_status' => Order::NOTIFY_PENDING,
        ]);
        $settled = $this->findOrFail($order->id);
        $round = (int) $settled->notify_round;
        $this->dispatcher->notify($order->id, 1, 0, $round);

        $money = match (true) {
            $order->status === $to => [],
            $to === Order::STATUS_FAILED => ['refund' => $settled->refundableAmount()],
            $order->status === Order::STATUS_FAILED => ['charge' => $settled->refundableAmount()],
            default => [],
        };
        $this->operationLogDao->record($operator->id, self::MODULE, 'manual_notify_order', 'order', $order->id, ['status' => $order->status], [
            'status' => $to,
            'round' => $round,
            'remark' => $remark,
        ] + $money, $ip);
    }

    /**
     * 选填的备注：没填为 null，填了最多 200 字。
     */
    private function optionalRemark(mixed $remark): ?string
    {
        $remark = trim(is_string($remark) || is_numeric($remark) ? (string) $remark : '');
        if (mb_strlen($remark) > 200) {
            throw new HttpException(422, '备注最多 200 个字');
        }

        return $remark === '' ? null : $remark;
    }

    /**
     * 等待处理订单重新提交选的供应商商品：启用中（供应商也启用），并且支持这个号码的运营商；不要求绑在平台商品上。
     */
    private function assertResubmittable(Order $order, int $supplierProductId): void
    {
        if ($this->routeService->manualCandidate($supplierProductId) === null) {
            throw new HttpException(422, '请选择启用中的供应商商品');
        }
        $operators = $this->supplierProductOperatorDao->operatorsFor([$supplierProductId])[$supplierProductId] ?? [];
        if (! in_array($order->operator, $operators, true)) {
            $label = Operator::tryFrom($order->operator)?->label() ?? $order->operator;
            throw new HttpException(422, "这个供应商商品不支持这个号码的运营商（{$label}）");
        }
    }

    /**
     * 商户删除后它的订单只能看，不能再冲正、手动回调（会动已删除商户的余额）。
     */
    private function assertMerchantNotDeleted(Order $order): void
    {
        if ($this->merchantDao->find($order->merchant_id) === null) {
            throw new HttpException(422, '这笔订单的商户已删除，不能再操作');
        }
    }

    private function findOrFail(int $id): Order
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
