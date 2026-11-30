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

namespace App\Command;

use App\Service\Merchant\MerchantStatementService;
use Hyperf\Command\Annotation\Command;
use Hyperf\Command\Command as HyperfCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * 重新生成商户对账单：`docker exec pb php bin/hyperf.php stats:merchant-statement 2026-11-29 --days=7`。
 *
 * 平时由 MerchantStatementCrontab 每天凌晨生成前一天的；人工处理完异常订单、或者补历史对账单时用它重算，结果覆盖原来的。
 */
#[Command]
class MerchantStatementCommand extends HyperfCommand
{
    public function __construct(private readonly MerchantStatementService $statementService)
    {
        parent::__construct('stats:merchant-statement');
    }

    public function configure(): void
    {
        $this->setDescription('重新生成商户每日对账单，覆盖已有结果');
        $this->addArgument('date', InputArgument::OPTIONAL, '要生成的日期 Y-m-d，默认昨天');
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, '从 date 往前一共生成几天', '1');

        parent::configure();
    }

    public function handle(): int
    {
        $date = (string) ($this->input->getArgument('date') ?? date('Y-m-d', strtotime('-1 day')));
        $days = (int) $this->input->getOption('days');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || strtotime($date) === false || $days < 1 || $days > 366) {
            $this->error('日期格式是 Y-m-d，--days 在 1 到 366 之间');

            return self::FAILURE;
        }
        for ($i = $days - 1; $i >= 0; --$i) {
            $day = date('Y-m-d', strtotime("{$date} -{$i} day"));
            $this->line("{$day}：" . $this->statementService->generate($day) . ' 个商户');
        }

        return self::SUCCESS;
    }
}
