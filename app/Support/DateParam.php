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

namespace App\Support;

/**
 * 接口、命令行传进来的日期参数（Y-m-d）。格式对、而且是真实存在的日期才算（2026-02-30、2026-13-01 不算）。
 */
final class DateParam
{
    /**
     * 合法时原样返回，否则 null。
     */
    public static function parse(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
