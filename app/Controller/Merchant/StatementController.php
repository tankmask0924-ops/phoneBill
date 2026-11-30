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

namespace App\Controller\Merchant;

use App\Controller\AbstractController;
use App\Middleware\MerchantAuthMiddleware;
use App\Model\Merchant;
use App\Service\Merchant\MerchantStatementService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;

/**
 * 商户后台 - 对账单（只读，规则见 MerchantStatementService）。
 */
#[Controller(prefix: '/merchant/statements')]
#[Middleware(MerchantAuthMiddleware::class)]
class StatementController extends AbstractController
{
    #[Inject]
    protected MerchantStatementService $statementService;

    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->statementService->list($this->merchant(), $this->request->all());
    }

    #[GetMapping(path: '{date}')]
    public function show(string $date): array
    {
        return $this->statementService->detail($this->merchant(), $date);
    }

    private function merchant(): Merchant
    {
        /* @var Merchant */
        return $this->request->getAttribute('merchant');
    }
}
