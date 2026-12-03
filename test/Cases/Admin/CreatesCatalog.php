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

namespace HyperfTest\Cases\Admin;

use App\Model\AfterSale;
use App\Model\AfterSaleMessage;
use App\Model\AnnouncementRead;
use App\Model\ChannelMaintenance;
use App\Model\Merchant;
use App\Model\MerchantBalanceLog;
use App\Model\MerchantDailyStatement;
use App\Model\MerchantPriceLog;
use App\Model\MerchantPricePlan;
use App\Model\MerchantPricePlanItem;
use App\Model\MerchantProduct;
use App\Model\MerchantProductPrice;
use App\Model\MerchantUser;
use App\Model\MobileBlacklist;
use App\Model\MobileSegment;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\OrderCancel;
use App\Model\OrderNotifyLog;
use App\Model\Product;
use App\Model\ProductCategory;
use App\Model\ProductPrice;
use App\Model\ProductRoute;
use App\Model\SecurityLog;
use App\Model\Supplier;
use App\Model\SupplierProduct;
use App\Model\SupplierProductOperator;
use App\Model\SupplierProductProvince;
use App\Model\SupplierProvince;
use App\Security\Encrypter;

use function Hyperf\Support\make;

/**
 * 直接在库里建供应商、供应商商品、平台商品、号段、商户，tearDown 时调用 cleanUpCatalog() 清理。
 * 通过接口建出来的记录用 trackXxx() 登记，一样会被清理。
 */
trait CreatesCatalog
{
    /** createMerchant() 建出来的商户的签名密钥 */
    private const MERCHANT_SECRET = 'test-merchant-secret';

    private array $supplierIds = [];

    private array $supplierProductIds = [];

    /** createSupplier() 传的省份，createSupplierProduct() 没指定省份时用它（省份在供应商商品上） */
    private array $supplierDefaultProvinces = [];

    private array $productIds = [];

    private array $categoryIds = [];

    private array $segmentIds = [];

    private array $merchantIds = [];

    /** 测试里加进黑名单的号码 */
    private array $blacklistMobiles = [];

    private function cleanUpCatalog(): void
    {
        $orderIds = Order::whereIn('merchant_id', $this->merchantIds)->pluck('id')->all();
        OrderAttempt::whereIn('order_id', $orderIds)->delete();
        OrderNotifyLog::whereIn('order_id', $orderIds)->delete();
        OrderCancel::whereIn('order_id', $orderIds)->delete();
        Order::destroy($orderIds);
        AfterSaleMessage::whereIn('after_sale_id', AfterSale::whereIn('merchant_id', $this->merchantIds)->pluck('id')->all())->delete();
        AfterSale::whereIn('merchant_id', $this->merchantIds)->delete();
        $merchantProductIds = MerchantProduct::whereIn('merchant_id', $this->merchantIds)
            ->orWhereIn('product_id', $this->productIds)
            ->pluck('id')->all();
        MerchantProductPrice::whereIn('merchant_product_id', $merchantProductIds)->delete();
        MerchantProduct::destroy($merchantProductIds);
        MerchantBalanceLog::whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantDailyStatement::whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantPriceLog::whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantPricePlanItem::whereIn('plan_id', MerchantPricePlan::whereIn('merchant_id', $this->merchantIds)->pluck('id')->all())->delete();
        MerchantPricePlan::whereIn('merchant_id', $this->merchantIds)->delete();
        AnnouncementRead::whereIn('merchant_id', $this->merchantIds)->delete();
        SecurityLog::where('portal', SecurityLog::PORTAL_MERCHANT)->whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantUser::withTrashed()->whereIn('merchant_id', $this->merchantIds)->forceDelete();
        Merchant::withTrashed()->whereIn('id', $this->merchantIds)->forceDelete();
        ProductRoute::whereIn('product_id', $this->productIds)->delete();
        ProductRoute::whereIn('supplier_product_id', $this->supplierProductIds)->delete();
        ProductPrice::whereIn('product_id', $this->productIds)->delete();
        Product::withTrashed()->whereIn('id', $this->productIds)->forceDelete();
        ProductCategory::destroy($this->categoryIds);
        SupplierProductOperator::whereIn('supplier_product_id', $this->supplierProductIds)->delete();
        SupplierProductProvince::whereIn('supplier_product_id', $this->supplierProductIds)->delete();
        SupplierProduct::withTrashed()->whereIn('id', $this->supplierProductIds)->forceDelete();
        ChannelMaintenance::whereIn('supplier_id', $this->supplierIds)->delete();
        MobileBlacklist::whereIn('mobile', $this->blacklistMobiles)->delete();
        SupplierProvince::whereIn('supplier_id', $this->supplierIds)->delete();
        Supplier::withTrashed()->whereIn('id', $this->supplierIds)->forceDelete();
        MobileSegment::destroy($this->segmentIds);
        $this->supplierIds = $this->supplierProductIds = $this->productIds = $this->segmentIds = $this->merchantIds = $this->blacklistMobiles = [];
    }

    private function uniq(string $prefix): string
    {
        return $prefix . substr(str_replace('.', '', uniqid('', true)), -12);
    }

    /**
     * @param list<string> $provinces
     */
    private function createSupplier(array $provinces = ['*'], string $status = 'active', string $mockResult = 'success'): Supplier
    {
        $supplier = Supplier::create([
            'name' => $this->uniq('供应商'),
            'code' => $this->uniq('s_'),
            'driver' => 'mock',
            'config' => make(Encrypter::class)->encrypt(json_encode(['result' => $mockResult])),
            'status' => $status,
        ]);
        $this->supplierIds[] = $supplier->id;
        $this->supplierDefaultProvinces[$supplier->id] = $provinces;

        return $supplier;
    }

    /**
     * 改模拟供应商的返回结果：success / failed / processing / timeout。
     */
    private function setMockResult(Supplier $supplier, string $result): void
    {
        $supplier->update(['config' => make(Encrypter::class)->encrypt(json_encode(['result' => $result]))]);
    }

    /**
     * @param list<string> $operators
     * @param null|list<string> $provinces 不传就用 createSupplier() 时给供应商的省份
     */
    private function createSupplierProduct(Supplier $supplier, array $operators, int $faceValue = 100, string $cost = '98.00', string $status = 'active', ?array $provinces = null): SupplierProduct
    {
        $product = SupplierProduct::create([
            'supplier_id' => $supplier->id,
            'name' => $this->uniq('sp'),
            'face_value' => $faceValue,
            'cost_price' => $cost,
            'external_code' => 'ext',
            'status' => $status,
        ]);
        $this->supplierProductIds[] = $product->id;
        foreach ($operators as $operator) {
            SupplierProductOperator::create(['supplier_product_id' => $product->id, 'operator' => $operator]);
        }
        foreach ($provinces ?? $this->supplierDefaultProvinces[$supplier->id] ?? ['*'] as $province) {
            SupplierProductProvince::create(['supplier_product_id' => $product->id, 'province' => $province]);
        }

        return $product;
    }

    /**
     * @param array<int, int> $routes supplier_product_id => priority
     */
    private function createProduct(array $routes, int $faceValue = 100, string $status = 'active'): Product
    {
        $product = Product::create(['code' => $this->uniq('P'), 'name' => '新话费' . $faceValue, 'face_value' => $faceValue, 'status' => $status]);
        $this->productIds[] = $product->id;
        foreach ($routes as $supplierProductId => $priority) {
            ProductRoute::create(['product_id' => $product->id, 'supplier_product_id' => $supplierProductId, 'priority' => $priority]);
        }

        return $product;
    }

    private function createCategory(string $name = '', int $sort = 0): ProductCategory
    {
        $category = ProductCategory::create(['name' => $name === '' ? $this->uniq('分类') : $name, 'sort' => $sort]);
        $this->categoryIds[] = $category->id;

        return $category;
    }

    private function createMerchant(string $balance = '0.00', string $status = 'active', ?string $ipWhitelist = null): Merchant
    {
        $merchant = Merchant::create([
            'name' => $this->uniq('商户'),
            'app_key' => bin2hex(random_bytes(16)),
            'app_secret' => make(Encrypter::class)->encrypt(self::MERCHANT_SECRET),
            'balance' => $balance,
            'notify_url' => 'https://merchant.example.test/notify',
            'ip_whitelist' => $ipWhitelist,
            'status' => $status,
        ]);
        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    /**
     * @param array<string, string> $prices 运营商 => 价格
     */
    private function openProduct(Merchant $merchant, Product $product, array $prices, string $status = 'active'): MerchantProduct
    {
        $row = MerchantProduct::create(['merchant_id' => $merchant->id, 'product_id' => $product->id, 'status' => $status]);
        foreach ($prices as $operator => $price) {
            MerchantProductPrice::create(['merchant_product_id' => $row->id, 'operator' => $operator, 'price' => $price]);
        }

        return $row;
    }

    /**
     * 号段用 100 开头（真实号段里没有），避免和导入的号段库撞上。
     *
     * @return string 这个号段下的一个手机号
     */
    private function createSegment(string $operator, string $province, bool $virtual = false, ?string $city = null): string
    {
        do {
            $segment = '100' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (MobileSegment::where('segment', $segment)->exists());
        $row = MobileSegment::create(['segment' => $segment, 'operator' => $operator, 'province' => $province, 'city' => $city, 'is_virtual' => $virtual]);
        $this->segmentIds[] = $row->id;

        return $segment . '1234';
    }
}
