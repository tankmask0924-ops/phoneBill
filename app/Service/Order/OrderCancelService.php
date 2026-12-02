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

namespace App\Service\Order;

use App\Dao\OrderAttemptDao;
use App\Dao\OrderCancelDao;
use App\Dao\OrderDao;
use App\Dao\ProductCategoryDao;
use App\Exception\OrderCancelException;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\OrderCancel;
use App\Service\AbstractService;
use App\Service\Supplier\SupplierGateway;
use App\Supplier\CancelStatus;
use App\Support\RedisLock;
use Hyperf\Di\Annotation\Inject;

/**
 * 撤单（docs/project.md 2.5）：商户（开放接口、商户后台）或管理员撤掉还没出结果的订单。
 *
 * - 商户只能撤分类开了撤单（ProductCategory::$allow_cancel）的商品；管理员不受这个开关限制；
 * - 已出结果的不能撤；异常订单（可能上游已经建单）不能撤，人工处理；
 * - 有在途提交的（处理中、超时）：先把订单标为撤单中，再向上游申请撤单。撤单只是申请，订单状态不变，结果仍以回调 / 查单为准：
 *   上游明确失败就直接失败退款并通知商户（不换下一家、不压单，见 OrderProcessService），成功照常改成功；
 *   充值通道不支持撤单、上游明确拒绝的，撤单失败，订单照常处理；没拿到明确答复的按已申请处理（失败时直接退款）；
 * - 没有在途提交的（等待中、等待处理，或上一家刚失败还没换下一家）：本地直接失败退款并通知商户；
 * - 和提交共用 order:submit:{id} 锁，撤单时不会有新的提交发出去；拿不到锁说明正在提交，让调用方稍后再试；
 * - 同一笔订单撤单中时再撤直接返回撤单中；撤单失败后可以再撤。每次撤单请求记一条 order_cancels。
 */
class OrderCancelService extends AbstractService
{
    /** 还能撤的状态：异常订单不能撤（提交时接口异常，上游可能已经建单，人工处理） */
    private const CANCELLABLE = [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_TIMEOUT, Order::STATUS_HELD];

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected OrderAttemptDao $attemptDao;

    #[Inject]
    protected OrderCancelDao $cancelDao;

    #[Inject]
    protected ProductCategoryDao $categoryDao;

    #[Inject]
    protected OrderProcessService $processService;

    #[Inject]
    protected SupplierGateway $gateway;

    #[Inject]
    protected OrderDispatcher $dispatcher;

    #[Inject]
    protected RedisLock $lock;

    /**
     * @param string $source OrderCancel::SOURCE_*
     * @param bool $checkCategory 商户撤单要看分类开没开撤单，管理员不看
     * @return array{cancel_status: string, message: string} 撤单中（等上游结果）或已撤单（已失败退款）
     * @throws OrderCancelException 不能撤或撤单被拒绝
     */
    public function cancel(Order $order, string $source, ?int $operatorId, ?string $reason, bool $checkCategory): array
    {
        if ($checkCategory && ! $this->categoryDao->allowsCancelForProduct($order->product_id)) {
            throw new OrderCancelException(OrderCancelException::NOT_ALLOWED, '该商品不支持撤单');
        }
        $this->assertCancellable($order);
        if ($order->isCancelling()) {
            return self::outcome(Order::CANCEL_CANCELLING, '已经在撤单中，请等待结果');
        }
        $lockKey = "order:submit:{$order->id}";
        $token = $this->lock->acquire($lockKey, 60);
        if ($token === null) {
            throw new OrderCancelException(OrderCancelException::NOT_ALLOWED, '订单正在提交给供应商，请稍后再试');
        }
        try {
            return $this->cancelLocked($order->id, $source, $operatorId, $reason);
        } finally {
            $this->lock->release($lockKey, $token);
            $this->resumeIfStalled($order->id);
        }
    }

    /**
     * @return array{cancel_status: string, message: string}
     */
    private function cancelLocked(int $orderId, string $source, ?int $operatorId, ?string $reason): array
    {
        $order = $this->orderDao->find($orderId);
        $this->assertCancellable($order);
        if ($order->isCancelling()) {
            return self::outcome(Order::CANCEL_CANCELLING, '已经在撤单中，请等待结果');
        }
        $attempt = $this->attemptDao->forOrder($order->id)->last(static fn (OrderAttempt $a) => $a->status === OrderAttempt::STATUS_PROCESSING);
        $record = fn (string $status, ?string $message, ?string $request = null, ?string $response = null) => $this->cancelDao->create([
            'order_id' => $order->id,
            'attempt_id' => $attempt?->id,
            'source' => $source,
            'operator_id' => $operatorId,
            'reason' => $reason,
            'status' => $status,
            'message' => $message === null ? null : mb_substr($message, 0, 255),
            'request' => $request,
            'response' => $response,
        ]);

        if ($attempt !== null && ! $this->gateway->supportsCancel($attempt)) {
            $this->orderDao->markCancelling($order->id, self::CANCELLABLE);
            $this->orderDao->markCancelRejected($order->id, Order::UNFINISHED);
            $record(OrderCancel::STATUS_REJECTED, '充值通道不支持撤单');

            throw new OrderCancelException(OrderCancelException::REJECTED, '当前充值通道不支持撤单', '当前充值通道不支持撤单（供应商驱动没有撤单接口）');
        }
        if (! $this->orderDao->markCancelling($order->id, self::CANCELLABLE)) {
            throw new OrderCancelException(OrderCancelException::NOT_ALLOWED, '订单状态已变化，请刷新后再试');
        }

        if ($attempt === null) {
            // 没有在途的提交：还没提交出去、等待处理（压单），或者上一家刚失败还没换下一家，本地直接失败退款
            $note = $order->status === Order::STATUS_HELD ? '等待处理的订单撤单，直接失败退款' : '没有在途的供应商提交，直接失败退款';
            if ($this->processService->fail($order, [$order->status], Order::CANCEL_FAIL_PREFIX . $note)) {
                $record(OrderCancel::STATUS_LOCAL, $note);

                return self::outcome(Order::CANCEL_CANCELLED, '已撤单，订单已失败退款');
            }
            $this->orderDao->markCancelRejected($order->id, Order::UNFINISHED);

            throw new OrderCancelException(OrderCancelException::NOT_ALLOWED, '订单状态已变化，请刷新后再试');
        }

        $result = $this->gateway->cancel($order, $attempt);
        $message = $result->message ?? match ($result->status) {
            CancelStatus::Accepted => '上游已受理撤单',
            CancelStatus::Rejected => '上游拒绝撤单',
            CancelStatus::Unclear => '撤单没拿到上游明确答复',
        };
        $record($result->status->value, $message, $result->request, $result->response);
        if ($result->status !== CancelStatus::Rejected) {
            // 受理了、或者没拿到明确答复（上游可能受理了）：都按撤单中等结果，上游失败就直接退款
            return self::outcome(Order::CANCEL_CANCELLING, '已提交撤单，请等待结果');
        }

        $this->orderDao->markCancelRejected($order->id, Order::UNFINISHED);
        // 申请撤单的这会儿上游刚好失败了：订单已经按撤单失败退款
        $current = $this->orderDao->find($order->id);
        if ($current?->status === Order::STATUS_FAILED && $current->cancel_status === Order::CANCEL_CANCELLED) {
            return self::outcome(Order::CANCEL_CANCELLED, '已撤单，订单已失败退款');
        }

        throw new OrderCancelException(OrderCancelException::REJECTED, '撤单失败，订单可能已在充值，请等待结果', '上游拒绝撤单：' . $message);
    }

    private function assertCancellable(?Order $order): void
    {
        if ($order === null || $order->isFinal()) {
            throw new OrderCancelException(OrderCancelException::NOT_ALLOWED, '订单已出结果，不能撤单');
        }
        if (! in_array($order->status, self::CANCELLABLE, true)) {
            throw new OrderCancelException(OrderCancelException::NOT_ALLOWED, '订单正在人工处理，不能撤单');
        }
    }

    /**
     * 撤单拿着提交锁的时候，上一家刚失败、换下一家的提交任务拿不到锁会直接跳过：没有在途提交的单重新推一次提交
     * （撤单中的单在 submit() 里直接失败退款，撤单失败的照常换下一家）。
     */
    private function resumeIfStalled(int $orderId): void
    {
        $order = $this->orderDao->find($orderId);
        if ($order !== null && in_array($order->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true) && ! $this->attemptDao->hasProcessingForOrder($order->id)) {
            $this->dispatcher->submit($order->id);
        }
    }

    /**
     * @return array{cancel_status: string, message: string}
     */
    private static function outcome(string $status, string $message): array
    {
        return ['cancel_status' => $status, 'message' => $message];
    }
}
