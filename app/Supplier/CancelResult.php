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
 * 上游对一次撤单申请的答复（见 SupportsCancel）。
 */
final class CancelResult
{
    public function __construct(
        public readonly CancelStatus $status,
        public readonly ?string $message = null,
        /** 实际发给上游的请求（不含密钥、签名） */
        public readonly ?string $request = null,
        public readonly ?string $response = null,
    ) {
    }

    public static function accepted(?string $message = null, ?string $request = null, ?string $response = null): self
    {
        return new self(CancelStatus::Accepted, $message, $request, $response);
    }

    public static function rejected(?string $message = null, ?string $request = null, ?string $response = null): self
    {
        return new self(CancelStatus::Rejected, $message, $request, $response);
    }

    public static function unclear(?string $message = null, ?string $request = null, ?string $response = null): self
    {
        return new self(CancelStatus::Unclear, $message, $request, $response);
    }
}
