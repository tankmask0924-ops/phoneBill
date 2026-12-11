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

namespace App\Service\OpenApi;

use App\Dao\MerchantDao;
use App\Dao\OrderDao;
use App\Exception\OpenApiException;
use App\Model\Merchant;
use App\Model\Order;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;

/**
 * 开放接口里查单、查余额（OpenApiController 用），出错抛 OpenApiException。
 */
class OpenApiService extends AbstractService
{
    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    /**
     * 按 order_no 或 merchant_order_no 找这个商户的订单。
     *
     * @param array<string, mixed> $params 验过签的参数
     */
    public function findOrder(Merchant $merchant, array $params): Order
    {
        $orderNo = (string) ($params['order_no'] ?? '');
        $merchantOrderNo = (string) ($params['merchant_order_no'] ?? '');
        $order = match (true) {
            $orderNo !== '' => $this->orderDao->findByOrderNo($orderNo),
            $merchantOrderNo !== '' => $this->orderDao->findByMerchantOrderNo($merchant->id, $merchantOrderNo),
            default => throw new OpenApiException(OpenApiException::INVALID_PARAMS, 'order_no 和 merchant_order_no 至少传一个'),
        };
        if ($order === null || $order->merchant_id !== $merchant->id) {
            throw new OpenApiException(OpenApiException::ORDER_NOT_FOUND, '订单不存在');
        }

        return $order;
    }

    /**
     * 最新余额。中间件里的商户来自缓存、不带余额，这里重新查；有授信时 balance 可能是负数，能下多少单看 available_balance。
     *
     * @return array{balance: null|string, credit_limit: null|string, available_balance: null|string}
     */
    public function balance(Merchant $merchant): array
    {
        $fresh = $this->merchantDao->find($merchant->id);

        return [
            'balance' => $fresh?->balance,
            'credit_limit' => $fresh?->credit_limit,
            'available_balance' => $fresh?->availableBalance(),
        ];
    }
}
