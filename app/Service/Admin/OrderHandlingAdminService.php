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
use App\Dao\MerchantDao;
use App\Dao\OrderAttemptDao;
use App\Dao\OrderDao;
use App\Dao\SupplierDao;
use App\Dao\SupplierProductDao;
use App\Dao\SupplierProductOperatorDao;
use App\Enum\Operator;
use App\Exception\OrderCancelException;
use App\Model\AdminUser;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\OrderCancel;
use App\Service\AbstractService;
use App\Service\Order\OrderCancelService;
use App\Service\Order\OrderDispatcher;
use App\Service\Order\OrderProcessService;
use App\Service\Product\ProductRouteService;
use App\Support\RedisLock;
use Hyperf\Coroutine\Parallel;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Throwable;

/**
 * 订单中心的人工处理（docs/project.md 4.7）。列表、详情、导出见 OrderAdminService。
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
class OrderHandlingAdminService extends AbstractService
{
    use ValidatesAdminInput;

    private const MODULE = 'order';

    private const MAX_BATCH_NOTIFY = 100;

    private const MAX_BATCH_RESUPPLY = 100;

    /** 批量查单一次最多几笔：每笔要实时调上游，最慢 10 秒左右 */
    private const MAX_BATCH_QUERY = 50;

    /** 批量查单同时查几笔，别把上游的查单接口打满 */
    private const BATCH_QUERY_CONCURRENCY = 5;

    /** 可以人工置成功的状态 */
    private const MANUAL_STATUSES = [Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT];

    /** 可以人工置失败、手动补单（等待处理的叫重新提交）的状态 */
    private const RESOLVABLE_STATUSES = [Order::STATUS_ABNORMAL, Order::STATUS_TIMEOUT, Order::STATUS_HELD];

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected OrderAttemptDao $attemptDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected SupplierDao $supplierDao;

    #[Inject]
    protected SupplierProductDao $supplierProductDao;

    #[Inject]
    protected SupplierProductOperatorDao $supplierProductOperatorDao;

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
    protected OrderCancelService $cancelService;

    #[Inject]
    protected OrderAdminService $orderAdminService;

    /**
     * 人工查单：这笔订单的每个提交都立即查一次单，结果和报文记在提交上。还在处理中的按结果更新订单：成功改成功并通知商户，
     * 失败换下一个供应商（异常订单、人工处理单也一样，见 OrderProcessService::queryAttempt()）；已经有结果的只记录，方便核对上游现在的状态。
     * 返回详情和这次每个提交查到的结果，前端据此提示下一步。
     *
     * @return array<string, mixed>
     */
    public function query(AdminUser $operator, int $id, ?string $ip): array
    {
        $order = $this->orderAdminService->findOrFail($id);
        // supplier_id 只给批量查单显示供应商名用，单笔查单的返回保持原样
        $results = array_map(static fn (array $r) => array_diff_key($r, ['supplier_id' => true]), $this->queryOrderAttempts($order));
        $this->operationLogDao->record($operator->id, self::MODULE, 'query_order', 'order', $order->id, null, ['results' => $results], $ip);

        return $this->orderAdminService->detail($order->id) + ['query_results' => $results];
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
        $orders = $this->orderDao->keyedById($ids);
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
        $after = $this->orderDao->statusesByIds($ids);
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
        $order = $this->orderAdminService->findOrFail($id);
        $remark = $this->requiredString($remark, '备注', 200);
        if (! in_array($order->status, self::MANUAL_STATUSES, true)) {
            throw new HttpException(422, '只有异常、超时订单可以人工置成功');
        }
        if (! $this->processService->confirmSuccess($order, $remark)) {
            throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'confirm_order_success', 'order', $order->id, ['status' => $order->status], ['status' => Order::STATUS_SUCCESS, 'remark' => $remark], $ip);

        return $this->orderAdminService->detail($order->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function confirmFailed(AdminUser $operator, int $id, mixed $remark, ?string $ip): array
    {
        $order = $this->orderAdminService->findOrFail($id);
        $remark = $this->requiredString($remark, '备注', 200);
        if (! in_array($order->status, self::RESOLVABLE_STATUSES, true)) {
            throw new HttpException(422, '只有异常、超时、等待处理订单可以人工置失败');
        }
        if (! $this->processService->confirmFailed($order, $remark)) {
            throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'confirm_order_failed', 'order', $order->id, ['status' => $order->status], ['status' => Order::STATUS_FAILED, 'refund' => $this->orderAdminService->findOrFail($order->id)->refundableAmount(), 'remark' => $remark], $ip);

        return $this->orderAdminService->detail($order->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function reverse(AdminUser $operator, int $id, mixed $remark, ?string $ip): array
    {
        $order = $this->orderAdminService->findOrFail($id);
        $this->assertMerchantNotDeleted($order);
        $remark = $this->requiredString($remark, '冲正原因', 200);
        if ($order->status !== Order::STATUS_SUCCESS) {
            throw new HttpException(422, '只有成功的订单可以冲正');
        }
        if (! $this->processService->reverse($order, $remark)) {
            throw new HttpException(422, '订单状态已经变化，请刷新后再操作');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'reverse_order', 'order', $order->id, ['status' => $order->status], ['status' => Order::STATUS_FAILED, 'refund' => $this->orderAdminService->findOrFail($order->id)->refundableAmount(), 'remark' => $remark], $ip);

        return $this->orderAdminService->detail($order->id);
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
        $this->settleAndNotify($operator, $this->orderAdminService->findOrFail($id), $to, $remark, $ip);

        return $this->orderAdminService->detail($id);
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
        $orders = $this->orderDao->keyedById($ids);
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
        $order = $this->orderAdminService->findOrFail($id);
        $remark = $this->optionalRemark($remark);
        try {
            $outcome = $this->cancelService->cancel($order, OrderCancel::SOURCE_ADMIN, $operator->id, $remark, false);
        } catch (OrderCancelException $e) {
            throw new HttpException(422, $e->detail ?? $e->getMessage());
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'cancel_order', 'order', $order->id, ['status' => $order->status, 'cancel_status' => $order->cancel_status], $outcome + ['remark' => $remark], $ip);

        return $outcome + ['order' => $this->orderAdminService->detail($order->id)];
    }

    /**
     * 手动补单可选的供应商商品：这笔订单现在能走的全部候选，标出试过的。
     *
     * @return list<array<string, mixed>>
     */
    public function resupplyOptions(int $id): array
    {
        $order = $this->orderAdminService->findOrFail($id);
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
        $order = $this->orderAdminService->findOrFail($id);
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

        return $this->orderAdminService->detail($order->id);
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
        $orders = $this->orderDao->keyedById($ids);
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
        $this->orderDao->markManuallyNotified($order->id);
        $settled = $this->orderAdminService->findOrFail($order->id);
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
}
