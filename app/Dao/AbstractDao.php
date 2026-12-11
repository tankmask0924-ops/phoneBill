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

use App\Model\Model;
use Hyperf\Database\Model\Builder;

abstract class AbstractDao
{
    /**
     * @var class-string<Model>
     */
    protected string $model;

    public function newQuery(): Builder
    {
        return $this->model::query();
    }

    public function find(int $id): ?Model
    {
        return $this->model::find($id);
    }

    public function findOrFail(int $id): Model
    {
        return $this->model::findOrFail($id);
    }

    public function create(array $attributes): Model
    {
        return $this->model::create($attributes);
    }

    public function update(int $id, array $attributes): bool
    {
        return (bool) $this->findOrFail($id)->fill($attributes)->save();
    }

    public function delete(int $id): bool
    {
        return (bool) $this->model::destroy($id);
    }

    /**
     * 按 id 直接改几列：一条 UPDATE，不查模型、不触发模型事件（和 update() 不同）。返回影响的行数。
     *
     * @param array<string, mixed> $values
     */
    public function updateColumns(int $id, array $values): int
    {
        return $this->newQuery()->where('id', $id)->update($values);
    }

    /**
     * 一批 id 对应的模型，按 id 作键；没有 id 时不查库。
     *
     * @param list<int> $ids
     * @param list<string> $columns
     * @return array<int, Model>
     */
    public function findManyById(array $ids, array $columns = ['*']): array
    {
        return $ids === [] ? [] : $this->newQuery()->whereIn('id', $ids)->get($columns)->keyBy('id')->all();
    }

    public function count(): int
    {
        return $this->newQuery()->count();
    }
}
