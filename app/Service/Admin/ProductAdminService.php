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
use App\Dao\MerchantProductDao;
use App\Dao\MerchantProductPriceDao;
use App\Dao\OrderDao;
use App\Dao\ProductCategoryDao;
use App\Dao\ProductDailyStatDao;
use App\Dao\ProductDao;
use App\Dao\ProductPriceDao;
use App\Dao\ProductRouteDao;
use App\Enum\Operator;
use App\Model\AdminUser;
use App\Model\Product;
use App\Model\ProductRoute;
use App\Service\AbstractService;
use App\Service\Merchant\MerchantPriceService;
use App\Service\Product\ProductRouteService;
use Hyperf\Database\Exception\QueryException;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商品中心 - 平台商品：按面值建，一个商品覆盖多个运营商（规则见 docs/project.md 2.1、2.2）。
 *
 * - 绑定多个同面值的供应商商品，各带优先级；覆盖哪些运营商由绑定的供应商商品决定；
 * - 默认售价按运营商设置，只能给已覆盖的运营商设，只用来在给商户开通商品时带出初始价格；
 * - 商品编码是商户下单时传的，新建时按面值自动生成（HF{面值}-{序号}，如 HF100-001）；面值决定能绑哪些供应商商品，这两项建好后都不能改；
 * - 必须选商品分类（ProductCategoryAdminService），老商品没有分类的显示为未分类，编辑时补上；
 * - 删除是软删除：还有商户开通着（先在商户里关闭）、或者有没出结果的订单时不能删；删除时连同绑定、默认售价、
 *   商户已关闭的开通记录一起清掉，历史订单和统计照常显示名字，商品编码不再复用。
 * - 列表勾选后可以批量上架 / 下架、批量删除（一次最多 MAX_BATCH 个）：逐个按单个操作的规则处理、逐个记操作日志，
 *   删不了的不影响其他的，返回每个删不了的原因。
 */
class ProductAdminService extends AbstractService
{
    use ValidatesAdminInput;

    private const MODULE = 'product';

    private const MAX_PER_PAGE = 100;

    private const DEFAULT_PRIORITY = 10;

    private const MAX_BATCH = 200;

    #[Inject]
    protected ProductDailyStatDao $statDao;

    #[Inject]
    protected ProductDao $productDao;

    #[Inject]
    protected ProductPriceDao $productPriceDao;

    #[Inject]
    protected ProductCategoryDao $categoryDao;

    #[Inject]
    protected ProductCategoryAdminService $categoryAdminService;

    #[Inject]
    protected ProductRouteDao $productRouteDao;

    #[Inject]
    protected SupplierProductAdminService $supplierProductAdminService;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    #[Inject]
    protected ProductRouteService $routeService;

    #[Inject]
    protected MerchantPriceService $priceService;

    #[Inject]
    protected MerchantProductDao $merchantProductDao;

    #[Inject]
    protected MerchantProductPriceDao $merchantPriceDao;

    #[Inject]
    protected OrderDao $orderDao;

    /**
     * @param array<string, mixed> $query keyword / category_id / face_value / status
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 15)));

        $builder = $this->productDao->newQuery();
        $keyword = trim((string) ($query['keyword'] ?? ''));
        if ($keyword !== '') {
            $builder->where(fn ($q) => $q->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
        }
        if (isset($query['category_id']) && is_numeric($query['category_id'])) {
            $builder->where('category_id', (int) $query['category_id']);
        }
        if (isset($query['face_value']) && is_numeric($query['face_value'])) {
            $builder->where('face_value', (int) $query['face_value']);
        }
        if (in_array($query['status'] ?? null, ['active', 'disabled'], true)) {
            $builder->where('status', $query['status']);
        }

        $total = (clone $builder)->count();
        $products = $builder->orderBy('face_value')->orderBy('id')->forPage($page, $perPage)->get();

        return [
            'data' => $this->formatMany($products->all()),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function supplierProductOptions(mixed $faceValue): array
    {
        return $this->supplierProductAdminService->optionsForFaceValue($this->faceValue($faceValue));
    }

    /**
     * @param array<string, mixed> $data category_id / name / face_value / remark / routes / prices（编码自动生成，传了也不用）
     * @return array<string, mixed>
     */
    public function create(AdminUser $operator, array $data, ?string $ip): array
    {
        $categoryId = $this->categoryAdminService->assertExists($data['category_id'] ?? null);
        $faceValue = $this->faceValue($data['face_value'] ?? null);
        $name = $this->requiredString($data['name'] ?? null, '商品名称', 64);
        [$routes, $covered] = $this->validateRoutes($data['routes'] ?? [], $faceValue);
        $prices = $this->validatePrices($data['prices'] ?? [], $covered);

        // 两个人同时建同面值的商品会撞编码（唯一索引），换下一个序号重试
        for ($try = 1;; ++$try) {
            $code = $this->nextCode($faceValue);
            try {
                $result = $this->createWithCode($operator, $code, $categoryId, $name, $faceValue, $routes, $prices, $data, $ip);
                break;
            } catch (QueryException $e) {
                if ($try >= 3 || ! str_contains($e->getMessage(), 'products_code_unique')) {
                    throw $e;
                }
            }
        }
        // 有商户可能在建好之前就用这个编码下过单，缓存了「不存在」
        $this->priceService->flush();
        $this->routeService->flushConfig();

        return $result;
    }

    /**
     * 改了绑定没改默认售价时，已经不覆盖的运营商的默认售价会被去掉。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $product = $this->findOrFail($id);
        if (array_key_exists('code', $data) && $data['code'] !== $product->code) {
            throw new HttpException(422, '商品编码建好后不能修改，商户下单要用');
        }
        if (array_key_exists('face_value', $data) && (int) $data['face_value'] !== $product->face_value) {
            throw new HttpException(422, '面值建好后不能修改，需要的话新建一个商品');
        }

        $result = Db::transaction(function () use ($operator, $product, $data, $ip) {
            $before = $this->formatMany([$product])[0];
            $attrs = [];
            if (array_key_exists('category_id', $data)) {
                $attrs['category_id'] = $this->categoryAdminService->assertExists($data['category_id']);
            }
            if (array_key_exists('name', $data)) {
                $attrs['name'] = $this->requiredString($data['name'], '商品名称', 64);
            }
            if (array_key_exists('remark', $data)) {
                $attrs['remark'] = $this->remark($data['remark']);
            }

            if (array_key_exists('routes', $data)) {
                [$routes, $covered] = $this->validateRoutes($data['routes'], $product->face_value);
                $this->productRouteDao->replaceForProduct($product->id, $routes);
            } else {
                $covered = $before['operators'];
            }
            $prices = array_key_exists('prices', $data)
                ? $this->validatePrices($data['prices'], $covered)
                : array_intersect_key($before['prices'], array_flip($covered));
            $this->productPriceDao->replaceForProduct($product->id, $prices);

            if ($attrs !== []) {
                $this->productDao->update($product->id, $attrs);
            }

            $after = $this->formatMany([$this->findOrFail($product->id)])[0];
            $this->operationLogDao->record($operator->id, self::MODULE, 'update_product', 'product', $product->id, $before, $after, $ip);

            return $after;
        });
        $this->priceService->flush();
        $this->routeService->flushConfig();

        return $result;
    }

    /**
     * 上架 / 下架。
     *
     * @return array<string, mixed>
     */
    public function changeStatus(AdminUser $operator, int $id, mixed $status, ?string $ip): array
    {
        $status = $this->status($status);
        $product = $this->findOrFail($id);
        if ($this->applyStatus($operator, $product, $status, $ip)) {
            $this->priceService->flush();
            $product = $this->findOrFail($product->id);
        }

        return $this->formatMany([$product])[0];
    }

    /**
     * 批量上架 / 下架。已经是这个状态的、已删除的跳过。
     *
     * @return array{changed: int, skipped: int}
     */
    public function batchChangeStatus(AdminUser $operator, mixed $ids, mixed $status, ?string $ip): array
    {
        $status = $this->status($status);
        $ids = $this->batchIds($ids);
        $changed = 0;
        foreach ($this->productDao->findMany($ids) as $product) {
            if ($this->applyStatus($operator, $product, $status, $ip)) {
                ++$changed;
            }
        }
        if ($changed > 0) {
            $this->priceService->flush();
        }

        return ['changed' => $changed, 'skipped' => count($ids) - $changed];
    }

    /**
     * 软删除。商户开通着（已关闭的不算）或者有没出结果的订单（失败换供应商、手动补单还要用绑定）时不能删。
     */
    public function delete(AdminUser $operator, int $id, ?string $ip): void
    {
        $this->deleteOne($operator, $this->findOrFail($id), $ip);
        $this->priceService->flush();
        $this->routeService->flushConfig();
    }

    /**
     * 批量删除，规则和单个删除一样；删不了的跳过，不影响其他的。
     *
     * @return array{deleted: int, failed: list<array{id: int, name: string, reason: string}>}
     */
    public function batchDelete(AdminUser $operator, mixed $ids, ?string $ip): array
    {
        $ids = $this->batchIds($ids);
        $products = [];
        foreach ($this->productDao->findMany($ids) as $product) {
            $products[$product->id] = $product;
        }
        $deleted = 0;
        $failed = [];
        foreach ($ids as $id) {
            $product = $products[$id] ?? null;
            if ($product === null) {
                $failed[] = ['id' => $id, 'name' => "#{$id}", 'reason' => '平台商品不存在或已删除'];
                continue;
            }
            try {
                $this->deleteOne($operator, $product, $ip);
                ++$deleted;
            } catch (HttpException $e) {
                $failed[] = ['id' => $id, 'name' => $product->name, 'reason' => $e->getMessage()];
            }
        }
        if ($deleted > 0) {
            $this->priceService->flush();
            $this->routeService->flushConfig();
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>> id => 和列表一样的结构
     */
    public function describe(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_column($this->formatMany($this->productDao->newQuery()->whereIn('id', $ids)->get()->all()), null, 'id');
    }

    /**
     * @param list<array{supplier_product_id: int, priority: int}> $routes
     * @param array<string, string> $prices
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function createWithCode(AdminUser $operator, string $code, int $categoryId, string $name, int $faceValue, array $routes, array $prices, array $data, ?string $ip): array
    {
        return Db::transaction(function () use ($operator, $categoryId, $code, $name, $faceValue, $routes, $prices, $data, $ip) {
            $product = $this->productDao->create([
                'category_id' => $categoryId,
                'code' => $code,
                'name' => $name,
                'face_value' => $faceValue,
                'status' => 'active',
                'remark' => $this->remark($data['remark'] ?? null),
            ]);
            $this->productRouteDao->replaceForProduct($product->id, $routes);
            $this->productPriceDao->replaceForProduct($product->id, $prices);
            $after = $this->formatMany([$product])[0];
            $this->operationLogDao->record($operator->id, self::MODULE, 'create_product', 'product', $product->id, null, $after, $ip);

            return $after;
        });
    }

    /**
     * 这个面值的下一个商品编码：HF{面值}-{已有最大序号 + 1}，序号至少 3 位。
     */
    private function nextCode(int $faceValue): string
    {
        $prefix = "HF{$faceValue}-";
        $max = 0;
        // 已删除的商品也占着编码（唯一索引）
        foreach ($this->productDao->codesWithPrefix($prefix) as $code) {
            if (preg_match('/^HF\d+-(\d+)$/', (string) $code, $m) === 1) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * 改状态并记操作日志，状态没变返回 false。调用方负责清缓存。
     */
    private function applyStatus(AdminUser $operator, Product $product, string $status, ?string $ip): bool
    {
        if ($status === $product->status) {
            return false;
        }
        $this->productDao->update($product->id, ['status' => $status]);
        $this->operationLogDao->record(
            $operator->id,
            self::MODULE,
            $status === 'active' ? 'enable_product' : 'disable_product',
            'product',
            $product->id,
            ['status' => $product->status],
            ['status' => $status],
            $ip
        );

        return true;
    }

    /**
     * 检查能不能删、在事务里删掉并记操作日志。调用方负责清缓存。
     */
    private function deleteOne(AdminUser $operator, Product $product, ?string $ip): void
    {
        $opened = $this->merchantProductDao->countActiveForProduct($product->id);
        if ($opened > 0) {
            throw new HttpException(422, "还有 {$opened} 个商户开通着「{$product->name}」，先在商户的商品与价格里关闭再删除");
        }
        if ($this->orderDao->hasUnfinishedForProduct($product->id)) {
            throw new HttpException(422, "「{$product->name}」还有充值中的订单，等出结果后再删除");
        }
        $before = $this->formatMany([$product])[0];
        Db::transaction(function () use ($operator, $product, $before, $ip) {
            $this->merchantPriceDao->deleteFor($this->merchantProductDao->idsForProduct($product->id));
            $this->merchantProductDao->deleteForProduct($product->id);
            $this->productRouteDao->replaceForProduct($product->id, []);
            $this->productPriceDao->replaceForProduct($product->id, []);
            $this->productDao->delete($product->id);
            $this->operationLogDao->record($operator->id, self::MODULE, 'delete_product', 'product', $product->id, $before, null, $ip);
        });
    }

    /**
     * 批量操作的商品 id：去重，至少 1 个、最多 MAX_BATCH 个。
     *
     * @return list<int>
     */
    private function batchIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            throw new HttpException(422, '请选择平台商品');
        }
        $result = [];
        foreach ($ids as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw new HttpException(422, 'ids 只能是商品 ID');
            }
            $result[(int) $id] = (int) $id;
        }
        if ($result === []) {
            throw new HttpException(422, '请选择平台商品');
        }
        if (count($result) > self::MAX_BATCH) {
            throw new HttpException(422, '一次最多操作 ' . self::MAX_BATCH . ' 个商品');
        }

        return array_values($result);
    }

    private function findOrFail(int $id): Product
    {
        $product = $this->productDao->find($id);
        if (! $product) {
            throw new HttpException(404, '平台商品不存在');
        }

        return $product;
    }

    /**
     * @return array{0: list<array{supplier_product_id: int, priority: int}>, 1: list<string>} 绑定、覆盖的运营商
     */
    private function validateRoutes(mixed $routes, int $faceValue): array
    {
        if (! is_array($routes)) {
            throw new HttpException(422, 'routes 必须是数组');
        }
        $result = [];
        foreach ($routes as $route) {
            $id = is_array($route) && is_numeric($route['supplier_product_id'] ?? null) ? (int) $route['supplier_product_id'] : 0;
            $priority = $route['priority'] ?? self::DEFAULT_PRIORITY;
            if (! is_numeric($priority) || (int) $priority != $priority || $priority < 0 || $priority > 9999) {
                throw new HttpException(422, '优先级必须是 0~9999 的整数');
            }
            if (isset($result[$id])) {
                throw new HttpException(422, '同一个供应商商品不能重复绑定');
            }
            $result[$id] = ['supplier_product_id' => $id, 'priority' => (int) $priority];
        }

        $described = $this->supplierProductAdminService->describe(array_keys($result));
        $operators = [];
        foreach (array_keys($result) as $id) {
            if (! isset($described[$id])) {
                throw new HttpException(422, "供应商商品 {$id} 不存在");
            }
            if ($described[$id]['face_value'] !== $faceValue) {
                throw new HttpException(422, "「{$described[$id]['name']}」的面值是 {$described[$id]['face_value']} 元，和商品面值不一致");
            }
            $operators = array_merge($operators, $described[$id]['operators']);
        }

        return [array_values($result), array_values(array_intersect(Operator::values(), $operators))];
    }

    /**
     * 空值表示不设；只能给已覆盖的运营商设。
     *
     * @param list<string> $covered
     * @return array<string, string>
     */
    private function validatePrices(mixed $prices, array $covered): array
    {
        if (! is_array($prices)) {
            throw new HttpException(422, 'prices 必须是 {运营商: 默认售价}');
        }
        $result = [];
        foreach (Operator::cases() as $op) {
            $value = $prices[$op->value] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! in_array($op->value, $covered, true)) {
                throw new HttpException(422, "还没有绑定支持{$op->label()}的供应商商品，不能设置{$op->label()}的默认售价");
            }
            $result[$op->value] = $this->money($value, "{$op->label()}默认售价");
        }

        return $result;
    }

    /**
     * @param list<Product> $products
     * @return list<array<string, mixed>>
     */
    private function formatMany(array $products): array
    {
        $ids = array_map(static fn (Product $p) => $p->id, $products);
        $routesByProduct = $this->productRouteDao->routesFor($ids);
        $pricesByProduct = $this->productPriceDao->pricesFor($ids);
        $supplierProductIds = [];
        foreach ($routesByProduct as $routes) {
            foreach ($routes as $route) {
                $supplierProductIds[] = $route->supplier_product_id;
            }
        }
        $described = $this->supplierProductAdminService->describe(array_values(array_unique($supplierProductIds)));
        $yesterday = $this->statDao->dayTotals($ids, date('Y-m-d', strtotime('-1 day')));
        $categoryNames = $this->categoryDao->namesFor(array_values(array_unique(array_filter(array_map(static fn (Product $p) => $p->category_id, $products)))));

        return array_map(function (Product $p) use ($routesByProduct, $pricesByProduct, $described, $yesterday, $categoryNames) {
            $routes = array_map(static fn (ProductRoute $r) => [
                'supplier_product_id' => $r->supplier_product_id,
                'priority' => $r->priority,
                'supplier_product' => $described[$r->supplier_product_id] ?? null,
            ], $routesByProduct[$p->id] ?? []);
            $operators = [];
            foreach ($routes as $route) {
                $operators = array_merge($operators, $route['supplier_product']['operators'] ?? []);
            }
            $prices = $pricesByProduct[$p->id] ?? [];

            return [
                'id' => $p->id,
                'category_id' => $p->category_id,
                'category_name' => $p->category_id === null ? null : ($categoryNames[$p->category_id] ?? null),
                'code' => $p->code,
                'name' => $p->name,
                'face_value' => $p->face_value,
                'status' => $p->status,
                'remark' => $p->remark,
                'operators' => array_values(array_intersect(Operator::values(), $operators)),
                'prices' => $prices,
                'routes' => $routes,
                'warnings' => $this->warnings($routes, $prices),
                // 昨天各运营商合起来的成功率、平均耗时，没有订单时为 null，明细看商品统计
                'yesterday_stats' => isset($yesterday[$p->id])
                    ? ProductStatsAdminService::summarize($yesterday[$p->id]['order_count'], $yesterday[$p->id]['success_count'], $yesterday[$p->id]['failed_count'], $yesterday[$p->id]['total_duration'])
                    : null,
                'created_at' => $p->created_at?->toDateTimeString(),
                'updated_at' => $p->updated_at?->toDateTimeString(),
            ];
        }, $products);
    }

    /**
     * 配置上的提醒，不拦截保存。
     *
     * @param list<array<string, mixed>> $routes
     * @param array<string, string> $prices
     * @return list<string>
     */
    private function warnings(array $routes, array $prices): array
    {
        if ($routes === []) {
            return ['还没有绑定供应商商品，商户下单会被拒绝'];
        }
        $warnings = [];
        foreach ($routes as $route) {
            $sp = $route['supplier_product'];
            if ($sp === null) {
                continue;
            }
            $label = "「{$sp['supplier_name']} · {$sp['name']}」";
            if ($sp['supplier_status'] !== 'active') {
                $warnings[] = "{$label}的供应商已停用，不会参与选路";
            } elseif ($sp['status'] !== 'active') {
                $warnings[] = "{$label}已下架，不会参与选路";
            }
            foreach ($sp['operators'] as $operator) {
                $price = $prices[$operator] ?? null;
                if ($price !== null && bccomp($price, $sp['cost_price'], 2) < 0) {
                    $opLabel = Operator::from($operator)->label();
                    $warnings[] = "{$opLabel}默认售价 {$price} 低于{$label}的成本价 {$sp['cost_price']}";
                }
            }
        }

        return $warnings;
    }
}
