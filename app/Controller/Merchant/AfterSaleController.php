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
use App\Model\MerchantUser;
use App\Service\MerchantPortal\MerchantAfterSaleService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 商户后台 - 售后，规则见 MerchantAfterSaleService。
 */
#[Controller(prefix: '/merchant')]
#[Middleware(MerchantAuthMiddleware::class)]
class AfterSaleController extends AbstractController
{
    #[Inject]
    protected MerchantAfterSaleService $afterSaleService;

    #[GetMapping(path: 'after-sale-categories')]
    public function categories(): array
    {
        return $this->afterSaleService->categories();
    }

    #[PostMapping(path: 'after-sale-images')]
    public function uploadImage(): array
    {
        return $this->afterSaleService->uploadImage($this->merchant(), $this->user(), $this->request->file('file'));
    }

    #[GetMapping(path: 'after-sales')]
    public function index(): array
    {
        return $this->afterSaleService->list($this->merchant(), $this->request->all());
    }

    #[GetMapping(path: 'after-sales/unread-count')]
    public function unreadCount(): array
    {
        return $this->afterSaleService->unreadCount($this->merchant());
    }

    #[PostMapping(path: 'after-sales')]
    public function store(): array
    {
        return $this->afterSaleService->open($this->merchant(), $this->user(), $this->request->all());
    }

    #[GetMapping(path: 'after-sales/{id:\d+}')]
    public function show(int $id): array
    {
        return $this->afterSaleService->detail($this->merchant(), $id);
    }

    #[PostMapping(path: 'after-sales/{id:\d+}/messages')]
    public function reply(int $id): array
    {
        return $this->afterSaleService->reply($this->merchant(), $this->user(), $id, $this->request->all());
    }

    #[PostMapping(path: 'after-sales/{id:\d+}/read')]
    public function read(int $id): array
    {
        return $this->afterSaleService->read($this->merchant(), $id, $this->request->input('last_message_id'));
    }

    #[PostMapping(path: 'after-sales/{id:\d+}/close')]
    public function close(int $id): array
    {
        return $this->afterSaleService->close($this->merchant(), $this->user(), $id);
    }

    private function user(): MerchantUser
    {
        /* @var MerchantUser */
        return $this->request->getAttribute('merchant_user');
    }

    private function merchant(): Merchant
    {
        /* @var Merchant */
        return $this->request->getAttribute('merchant');
    }
}
