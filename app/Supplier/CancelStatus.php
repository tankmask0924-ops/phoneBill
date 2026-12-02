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
 * 上游对撤单申请的答复。受理不代表撤成功，订单结果仍以回调 / 查单为准。
 */
enum CancelStatus: string
{
    /** 上游受理了撤单申请 */
    case Accepted = 'accepted';

    /** 上游明确拒绝撤单（比如已经充上了） */
    case Rejected = 'rejected';

    /** 没拿到明确答复（连不上、超时、返回看不懂） */
    case Unclear = 'unclear';
}
