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

namespace HyperfTest\Cases\Listener;

use App\Listener\BootModelsListener;
use App\Model\Model;
use App\Model\Supplier;
use Hyperf\Database\Model\Booted;
use Hyperf\Database\Model\GlobalScope;
use Hyperf\Database\Model\SoftDeletes;
use Hyperf\Framework\Event\BootApplication;
use PHPUnit\Framework\TestCase;
use Throwable;

use function Hyperf\Coroutine\parallel;
use function Hyperf\Support\class_uses_recursive;

/**
 * @internal
 * @coversNothing
 */
class BootModelsListenerTest extends TestCase
{
    public function testBootsEveryModelBeforeConcurrentFirstUse()
    {
        $classes = BootModelsListener::modelClasses();
        $this->assertContains(Supplier::class, $classes);
        $this->assertNotContains(Model::class, $classes, '抽象基类不实例化');

        // 像刚启动的进程一样，所有模型都还没启动
        foreach ($classes as $class) {
            unset(Booted::$container[$class], GlobalScope::$container[$class]);
        }
        (new BootModelsListener())->process(new BootApplication());

        $softDeleting = array_values(array_filter($classes, static fn (string $c) => in_array(SoftDeletes::class, class_uses_recursive($c), true)));
        $this->assertNotEmpty($softDeleting);
        foreach ($classes as $class) {
            $this->assertTrue(Booted::$container[$class] ?? false, $class);
        }
        // 两个协程同时第一次用软删除模型：都拿得到 withTrashed()
        foreach ($softDeleting as $class) {
            $results = parallel(array_fill(0, 2, static function () use ($class) {
                try {
                    $class::withTrashed()->toSql();

                    return 'ok';
                } catch (Throwable $e) {
                    return $e->getMessage();
                }
            }));
            $this->assertSame(['ok', 'ok'], array_values($results), $class);
        }
    }
}
