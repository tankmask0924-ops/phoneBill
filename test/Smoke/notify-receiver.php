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
/*
 * 冒烟测试用的商户通知接收端（php -S 起的），把收到的通知一行一条记到 SMOKE_NOTIFY_LOG，回 success。
 * 由 open-api-smoke.php 启动、停止，不要单独用。
 */
file_put_contents((string) getenv('SMOKE_NOTIFY_LOG'), file_get_contents('php://input') . "\n", FILE_APPEND);
echo 'success';
