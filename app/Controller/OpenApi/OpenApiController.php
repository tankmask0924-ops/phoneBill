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

namespace App\Controller\OpenApi;

use App\Controller\AbstractController;
use App\Exception\OpenApiException;
use App\Exception\OrderCancelException;
use App\Middleware\OpenApiAuthMiddleware;
use App\Model\Merchant;
use App\Model\Order;
use App\Model\OrderCancel;
use App\Service\Merchant\MerchantCatalogService;
use App\Service\Merchant\MerchantRateLimitService;
use App\Service\OpenApi\OpenApiService;
use App\Service\Order\OrderCancelService;
use App\Service\Order\OrderService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 开放接口（商户系统调用），接入说明见 docs/api.md。成功返回 {code: "OK", message, data}，失败见 OpenApiException。
 */
#[Controller(prefix: '/open/v1')]
#[Middleware(OpenApiAuthMiddleware::class)]
class OpenApiController extends AbstractController
{
    #[Inject]
    protected OrderService $orderService;

    #[Inject]
    protected OpenApiService $openApiService;

    #[Inject]
    protected MerchantCatalogService $catalogService;

    #[Inject]
    protected MerchantRateLimitService $rateLimitService;

    #[Inject]
    protected OrderCancelService $cancelService;

    /**
     * 下单。先过商户的下单限流。
     */
    #[PostMapping(path: 'recharge')]
    public function recharge(): array
    {
        $this->rateLimitService->check($this->merchant());

        return $this->ok($this->orderService->present($this->orderService->create($this->merchant(), $this->params())));
    }

    /**
     * 查单：order_no 或 merchant_order_no 二选一。
     */
    #[GetMapping(path: 'order')]
    public function order(): array
    {
        return $this->ok($this->orderService->present($this->findOrder()));
    }

    /**
     * 撤单：order_no 或 merchant_order_no 二选一。受理后订单仍是 processing，撤成了按 failed 通知（见 docs/api.md 3.5）。
     */
    #[PostMapping(path: 'cancel')]
    public function cancel(): array
    {
        $order = $this->findOrder();
        try {
            $outcome = $this->cancelService->cancel($order, OrderCancel::SOURCE_API, null, null, true);
        } catch (OrderCancelException $e) {
            throw new OpenApiException($e->errorCode === OrderCancelException::REJECTED ? OpenApiException::CANCEL_REJECTED : OpenApiException::CANCEL_NOT_ALLOWED, $e->getMessage());
        }

        return [
            'code' => 'OK',
            'message' => $outcome['message'],
            'data' => [
                'order_no' => $order->order_no,
                'merchant_order_no' => $order->merchant_order_no,
                'cancel_status' => $outcome['cancel_status'],
            ],
        ];
    }

    #[GetMapping(path: 'balance')]
    public function balance(): array
    {
        return $this->ok($this->openApiService->balance($this->merchant()));
    }

    /**
     * 已开通的商品和各运营商价格。
     */
    #[GetMapping(path: 'products')]
    public function products(): array
    {
        return $this->ok($this->catalogService->openedProducts($this->merchant()));
    }

    private function findOrder(): Order
    {
        return $this->openApiService->findOrder($this->merchant(), $this->params());
    }

    private function merchant(): Merchant
    {
        /* @var Merchant */
        return $this->request->getAttribute('merchant');
    }

    /**
     * 验过签的参数（见 OpenApiAuthMiddleware）。
     *
     * @return array<string, mixed>
     */
    private function params(): array
    {
        return (array) $this->request->getAttribute('open_api_params', []);
    }

    /**
     * @return array{code: string, message: string, data: mixed}
     */
    private function ok(mixed $data): array
    {
        return ['code' => 'OK', 'message' => '成功', 'data' => $data];
    }
}
