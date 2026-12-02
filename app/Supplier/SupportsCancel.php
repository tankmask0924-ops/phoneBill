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

namespace App\Supplier;

/**
 * 供应商提供了撤单接口时，驱动额外实现这个接口；没实现的通道撤单一律拒绝（docs/project.md 2.5）。
 *
 * 约定：
 * - 撤单只是申请：上游受理了也不代表撤成功，订单结果仍以回调 / 查单为准（上游可能已经充上）；
 * - 上游明确受理才返回 Accepted，明确拒绝才返回 Rejected，拿不准返回 Unclear 或直接抛异常；
 * - 和充值一样 10 秒内返回。
 */
interface SupportsCancel
{
    /**
     * 申请撤掉这次提交（$request 的提交单号、供应商订单号、提交时间都带着）。
     */
    public function cancel(RechargeRequest $request): CancelResult;
}
