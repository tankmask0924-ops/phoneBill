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
use Hyperf\Database\Model\Collection;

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
        return $this->keyedById($ids, $columns)->all();
    }

    /**
     * 和 findManyById() 一样，返回 Collection。
     *
     * @param list<int> $ids
     * @param list<string> $columns
     * @return Collection<int, Model>
     */
    public function keyedById(array $ids, array $columns = ['*']): Collection
    {
        return $ids === [] ? new Collection() : $this->newQuery()->whereIn('id', $ids)->get($columns)->keyBy('id');
    }

    public function count(): int
    {
        return $this->newQuery()->count();
    }

    /**
     * 全部记录（只取需要的列），按 id 排。
     *
     * @param list<string> $columns
     * @return Collection<int, Model>
     */
    public function allById(array $columns = ['*']): Collection
    {
        return $this->newQuery()->orderBy('id')->get($columns);
    }

    /**
     * 这些 id 里有几个存在（用来检查传进来的 id 是不是都有效）。
     *
     * @param list<int> $ids
     */
    public function countExisting(array $ids): int
    {
        return $ids === [] ? 0 : $this->newQuery()->whereIn('id', $ids)->count();
    }

    /**
     * 列表分页：先数总条数，再取这一页（排序由 $builder 带好）。
     *
     * @return array{0: Collection<int, Model>, 1: int} 这一页、总条数
     */
    protected function paginateQuery(Builder $builder, int $page, int $perPage): array
    {
        $total = (clone $builder)->count();

        return [$builder->forPage($page, $perPage)->get(), $total];
    }

    /**
     * 列表筛选里「字段等于某值」的条件：$fields 里在 $filters 中有值的都加上。
     *
     * @param array<string, mixed> $filters
     * @param list<string> $fields
     */
    protected function whereEach(Builder $builder, array $filters, array $fields): Builder
    {
        foreach ($fields as $field) {
            if (isset($filters[$field])) {
                $builder->where($field, $filters[$field]);
            }
        }

        return $builder;
    }
}
