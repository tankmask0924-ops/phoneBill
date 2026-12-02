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

namespace App\Exception;

use RuntimeException;

/**
 * 撤单没成（见 OrderCancelService）。getMessage() 是给商户看的说法（不带供应商返回的内容），
 * $detail 带着上游的原话，只给管理后台看。
 */
class OrderCancelException extends RuntimeException
{
    /** 这笔订单现在不能撤：商品没开撤单、已出结果、正在人工处理、正在提交 */
    public const NOT_ALLOWED = 'CANCEL_NOT_ALLOWED';

    /** 撤单被拒绝：充值通道不支持撤单，或者上游拒绝 */
    public const REJECTED = 'CANCEL_REJECTED';

    public function __construct(public readonly string $errorCode, string $message, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }
}
