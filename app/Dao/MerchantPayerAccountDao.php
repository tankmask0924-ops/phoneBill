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

use App\Model\MerchantPayerAccount;
use Hyperf\Database\Model\Collection;

class MerchantPayerAccountDao extends AbstractDao
{
    protected string $model = MerchantPayerAccount::class;

    public function find(int $id): ?MerchantPayerAccount
    {
        return MerchantPayerAccount::find($id);
    }

    /**
     * 带条件的状态变更（审核时防并发、防审核到商户刚改过的内容），返回是否改成功。
     *
     * @param array<string, mixed> $attrs
     */
    public function transition(int $id, string $from, string $to, array $attrs = []): bool
    {
        return $this->newQuery()->where('id', $id)->where('status', $from)->update(['status' => $to] + $attrs) === 1;
    }

    /**
     * 商户的付款账号，新的在前。
     *
     * @return Collection<int, MerchantPayerAccount>
     */
    public function forMerchant(int $merchantId): Collection
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->orderByDesc('id')->get();
    }

    public function countForMerchant(int $merchantId): int
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->count();
    }

    public function findForMerchant(int $merchantId, int $id): ?MerchantPayerAccount
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)->first();
    }

    public function pendingCount(): int
    {
        return $this->newQuery()->where('status', MerchantPayerAccount::STATUS_PENDING)->count();
    }

    /**
     * 付款账号审核列表一页，新的在前。
     *
     * @param array<string, mixed> $filters status / merchant_id
     * @return array{0: Collection<int, MerchantPayerAccount>, 1: int} 这一页、总条数
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): array
    {
        return $this->paginateQuery($this->whereEach($this->newQuery(), $filters, ['status', 'merchant_id'])->orderByDesc('id'), $page, $perPage);
    }
}
