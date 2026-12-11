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

namespace App\Dao;

use App\Dao\Concerns\FiltersLists;
use App\Model\MerchantOnlinePayment;
use Hyperf\Database\Model\Collection;

class MerchantOnlinePaymentDao extends AbstractDao
{
    use FiltersLists;

    protected string $model = MerchantOnlinePayment::class;

    public function find(int $id): ?MerchantOnlinePayment
    {
        return MerchantOnlinePayment::find($id);
    }

    public function findForMerchant(int $merchantId, int $id): ?MerchantOnlinePayment
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)->first();
    }

    public function orderNoExists(string $orderNo): bool
    {
        return $this->newQuery()->where('order_no', $orderNo)->exists();
    }

    public function findByAlipayOrderNo(string $alipayOrderNo): ?MerchantOnlinePayment
    {
        return $this->newQuery()->where('alipay_order_no', $alipayOrderNo)->first();
    }

    public function pendingCountForMerchant(int $merchantId): int
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('status', MerchantOnlinePayment::STATUS_PENDING)->count();
    }

    /**
     * 带条件的状态变更，返回是否改成功。
     *
     * @param array<string, mixed> $attrs
     */
    public function transition(int $id, string $from, string $to, array $attrs = []): bool
    {
        return $this->newQuery()->where('id', $id)->where('status', $from)->update(['status' => $to] + $attrs) === 1;
    }

    /**
     * 商户还有没付款、没过期的支付宝转账单，删除商户前检查（付了款要入账到商户余额）。
     */
    public function hasPendingForMerchant(int $merchantId): bool
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('status', MerchantOnlinePayment::STATUS_PENDING)->exists();
    }

    /**
     * 还没到账时记下最近一次查询的时间和结果。
     */
    public function recordCheckWhilePending(int $id, string $message): void
    {
        $this->newQuery()->where('id', $id)->where('status', MerchantOnlinePayment::STATUS_PENDING)
            ->update(['checked_at' => date('Y-m-d H:i:s'), 'check_message' => $message]);
    }

    /**
     * 入账：未到账 / 已过期 / 已取消 → 已到账，返回是否由这次改成了已到账。
     *
     * @param array<string, mixed> $attrs 一起记下的到账信息
     */
    public function markPaid(int $id, array $attrs): bool
    {
        return $this->newQuery()
            ->where('id', $id)
            ->whereIn('status', [MerchantOnlinePayment::STATUS_PENDING, MerchantOnlinePayment::STATUS_EXPIRED, MerchantOnlinePayment::STATUS_CANCELLED])
            ->update(['status' => MerchantOnlinePayment::STATUS_PAID] + $attrs) === 1;
    }

    /**
     * 这些账务流水里已经入过账的（流水号 => true）。
     *
     * @param list<string> $accountLogIds
     * @return array<string, true>
     */
    public function usedAccountLogIds(array $accountLogIds): array
    {
        if ($accountLogIds === []) {
            return [];
        }

        return array_fill_keys($this->newQuery()->whereIn('account_log_id', $accountLogIds)->pluck('account_log_id')->all(), true);
    }

    /**
     * 支付宝转账加款列表（管理后台、商户后台）一页，新的在前。
     *
     * @param array<string, mixed> $filters status / merchant_id / alipay_account_id、keyword（支付单号或支付宝订单号）、created_from / created_to
     * @return array{0: Collection<int, MerchantOnlinePayment>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        $builder = $this->whereEach($this->newQuery(), $filters, ['status', 'merchant_id', 'alipay_account_id']);
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $builder->where(static fn ($q) => $q->where('order_no', $keyword)->orWhere('alipay_order_no', $keyword));
        }
        $this->whereCreatedBetween($builder, $filters);

        return $this->paginateQuery($builder->orderByDesc('id'), $page, $perPage);
    }
}
