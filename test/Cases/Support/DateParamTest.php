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

namespace HyperfTest\Cases\Support;

use App\Support\DateParam;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
class DateParamTest extends TestCase
{
    public function testAcceptsRealDatesOnly()
    {
        $this->assertSame('2026-12-11', DateParam::parse('2026-12-11'));
        $this->assertSame('2024-02-29', DateParam::parse('2024-02-29'), '闰年');
        foreach (['2026-02-29', '2026-02-30', '2026-13-01', '2026-00-10', '2026-1-1', '2026-12-11 10:00:00', ' 2026-12-11', '', null, 20261211, ['2026-12-11']] as $value) {
            $this->assertNull(DateParam::parse($value), var_export($value, true));
        }
    }
}
