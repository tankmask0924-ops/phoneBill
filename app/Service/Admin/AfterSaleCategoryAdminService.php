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

namespace App\Service\Admin;

use App\Dao\AdminOperationLogDao;
use App\Dao\AfterSaleCategoryDao;
use App\Model\AdminUser;
use App\Model\AfterSaleCategory;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 售后中心 - 售后分类（docs/project.md 4.8）：商户发起售后时选，只能选启用中的。
 *
 * - 分类不多，列表不分页，按排序值、id 排；没删除的里面不能重名；
 * - 停用、删除（软删除）不影响已有的售后单（存了分类名快照）。
 */
class AfterSaleCategoryAdminService extends AbstractService
{
    use ValidatesAdminInput;

    private const MODULE = 'after_sale';

    #[Inject]
    protected AfterSaleCategoryDao $categoryDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return array_map(fn (AfterSaleCategory $c) => $this->format($c), $this->categoryDao->ordered());
    }

    /**
     * @param array<string, mixed> $data name / tip / sort / status
     * @return array<string, mixed>
     */
    public function create(AdminUser $operator, array $data, ?string $ip): array
    {
        $category = $this->categoryDao->create([
            'name' => $this->uniqueName($data['name'] ?? null, null),
            'tip' => $this->remark($data['tip'] ?? null),
            'sort' => $this->sort($data['sort'] ?? 0),
            'status' => $this->status($data['status'] ?? AfterSaleCategory::STATUS_ACTIVE),
        ]);
        $after = $this->format($category);
        $this->operationLogDao->record($operator->id, self::MODULE, 'create_after_sale_category', 'after_sale_category', $category->id, null, $after, $ip);

        return $after;
    }

    /**
     * 只改传了的项。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $category = $this->findOrFail($id);
        $before = $this->format($category);
        $attrs = [];
        if (array_key_exists('name', $data)) {
            $attrs['name'] = $this->uniqueName($data['name'], $category->id);
        }
        if (array_key_exists('tip', $data)) {
            $attrs['tip'] = $this->remark($data['tip']);
        }
        if (array_key_exists('sort', $data)) {
            $attrs['sort'] = $this->sort($data['sort']);
        }
        if (array_key_exists('status', $data)) {
            $attrs['status'] = $this->status($data['status']);
        }
        if ($attrs !== []) {
            $this->categoryDao->update($category->id, $attrs);
        }
        $after = $this->format($this->findOrFail($category->id));
        $this->operationLogDao->record($operator->id, self::MODULE, 'update_after_sale_category', 'after_sale_category', $category->id, $before, $after, $ip);

        return $after;
    }

    public function delete(AdminUser $operator, int $id, ?string $ip): void
    {
        $category = $this->findOrFail($id);
        $this->categoryDao->delete($category->id);
        $this->operationLogDao->record($operator->id, self::MODULE, 'delete_after_sale_category', 'after_sale_category', $category->id, $this->format($category), null, $ip);
    }

    private function findOrFail(int $id): AfterSaleCategory
    {
        $category = $this->categoryDao->find($id);
        if ($category === null) {
            throw new HttpException(404, '售后分类不存在');
        }

        return $category;
    }

    private function uniqueName(mixed $value, ?int $exceptId): string
    {
        $name = $this->requiredString($value, '分类名称', 32);
        if ($this->categoryDao->nameExists($name, $exceptId)) {
            throw new HttpException(422, "售后分类「{$name}」已存在");
        }

        return $name;
    }

    private function sort(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (! is_numeric($value) || (int) $value != $value || $value < 0 || $value > 9999) {
            throw new HttpException(422, '排序必须是 0~9999 的整数');
        }

        return (int) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function format(AfterSaleCategory $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'tip' => $c->tip,
            'sort' => $c->sort,
            'status' => $c->status,
            'created_at' => $c->created_at?->toDateTimeString(),
            'updated_at' => $c->updated_at?->toDateTimeString(),
        ];
    }
}
