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

use App\Model\ReceivingAccount;
use Hyperf\Database\Model\Collection;

class ReceivingAccountDao extends AbstractDao
{
    protected string $model = ReceivingAccount::class;

    public function find(int $id): ?ReceivingAccount
    {
        return ReceivingAccount::find($id);
    }

    /**
     * 其中启用着的收款账户，按 id 排。
     *
     * @param list<int> $ids
     * @return Collection<int, ReceivingAccount>
     */
    public function activeByIds(array $ids): Collection
    {
        return $this->newQuery()->whereIn('id', $ids)->where('status', ReceivingAccount::STATUS_ACTIVE)->orderBy('id')->get();
    }

    /**
     * 后台列表：启用的在前，新的在前。
     *
     * @return list<ReceivingAccount>
     */
    public function allForAdmin(): array
    {
        return $this->newQuery()->orderBy('status')->orderByDesc('id')->get()->all();
    }
}
