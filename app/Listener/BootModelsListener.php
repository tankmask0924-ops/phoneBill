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

namespace App\Listener;

use App\Model\Model;
use Hyperf\Event\Annotation\Listener;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\BootApplication;
use ReflectionClass;

/**
 * 应用启动时（还在主进程、没开 worker 和自定义进程之前）把 app/Model 下的模型全部启动一遍。
 *
 * Hyperf 的 Model::bootIfNotBooted() 先把类标成已启动、再去注册软删除这类全局作用域，中间触发 booting 事件写 debug 日志会让出协程。
 * 两个协程同时第一次用同一个模型时，后一个会拿到还没注册作用域的查询，报
 * 「Call to undefined method Hyperf\Database\Query\Builder::withTrashed()」（批量查单在刚重启的 worker 里遇到过）。
 * 在这里提前启动好，worker、队列、定时任务进程 fork 出来时就都是启动好的。
 */
#[Listener]
class BootModelsListener implements ListenerInterface
{
    public function listen(): array
    {
        return [
            BootApplication::class,
        ];
    }

    public function process(object $event): void
    {
        foreach (self::modelClasses() as $class) {
            new $class();
        }
    }

    /**
     * app/Model 下所有可以实例化的模型类。
     *
     * @return list<class-string<Model>>
     */
    public static function modelClasses(): array
    {
        $classes = [];
        foreach (glob(BASE_PATH . '/app/Model/*.php') ?: [] as $file) {
            $class = 'App\Model\\' . basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
