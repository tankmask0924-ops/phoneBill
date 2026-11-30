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

use App\Model\Merchant;
use App\Model\MerchantPriceLog;
use App\Model\MerchantProduct;
use App\Model\MerchantUser;
use App\Service\Merchant\MerchantPricePlanService;
use HyperfTest\HttpTestCase;

use function Hyperf\Support\make;

/**
 * 商户调价记录、定时调价、商户后台的价格走势和待生效价格。
 *
 * @internal
 * @coversNothing
 */
class MerchantPricePlanTest extends HttpTestCase
{
    use CreatesAdmins;
    use CreatesCatalog;

    private const PASSWORD = 'correct-password';

    protected function tearDown(): void
    {
        $this->cleanUpCatalog();
        $this->cleanUpAdmins();
        parent::tearDown();
    }

    public function testManualPriceChangesAreLogged()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view', 'merchant.price']));
        $merchant = $this->createMerchant();
        $product = $this->createProduct([$this->createSupplierProduct($this->createSupplier(), ['cmcc', 'ctcc'])->id => 1]);
        $save = fn (array $prices) => $this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/products/{$product->id}", $token, ['prices' => $prices]);

        $save(['cmcc' => '99.50', 'ctcc' => '99.00']);
        $save(['cmcc' => '99.5', 'ctcc' => '99.10']);
        $save(['cmcc' => '99.60']);

        $logs = $this->body($this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-logs", $token));
        $this->assertSame(5, $logs['total'], '开通 2 条、改电信 1 条（移动没变不记）、改移动 + 清掉电信 2 条');
        $this->assertSame(
            [['ctcc', '99.10', null], ['cmcc', '99.50', '99.60'], ['ctcc', '99.00', '99.10'], ['ctcc', null, '99.00'], ['cmcc', null, '99.50']],
            array_map(static fn ($l) => [$l['operator'], $l['old_price'], $l['new_price']], $logs['data'])
        );
        $this->assertSame(['manual'], array_values(array_unique(array_column($logs['data'], 'source'))));
        $this->assertSame($product->name, $logs['data'][0]['product_name'], '新的在前，同一次改价按运营商倒序');
        $this->assertNotNull($logs['data'][0]['admin_name']);
        $this->assertSame(2, $this->body($this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-logs?operator=cmcc", $token))['total']);
        $this->assertSame([], $this->body($this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-logs?product_id=999999999", $token))['data']);
    }

    public function testScheduledPlanLifecycle()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view', 'merchant.price']));
        $merchant = $this->createMerchant();
        $supplier = $this->createSupplier();
        $product = $this->createProduct([$this->createSupplierProduct($supplier, ['cmcc', 'ctcc'])->id => 1]);
        $other = $this->createProduct([$this->createSupplierProduct($supplier, ['cmcc'], 50)->id => 1], 50);
        $this->openProduct($merchant, $product, ['cmcc' => '99.50', 'ctcc' => '99.00']);
        $this->openProduct($merchant, $other, ['cmcc' => '49.80']);
        $notOpened = $this->createProduct([$this->createSupplierProduct($supplier, ['cmcc'])->id => 1]);
        $at = date('Y-m-d H:i', strtotime('+1 day'));
        $create = fn (array $data) => $this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/price-plans", $token, $data + ['effective_at' => $at]);

        foreach ([
            ['effective_at' => date('Y-m-d H:i', strtotime('-1 minute')), 'items' => [['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '99.60']]],
            ['effective_at' => '2026-13-01 00:00', 'items' => [['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '99.60']]],
            ['effective_at' => date('Y-m-d H:i', strtotime('+2 years')), 'items' => [['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '99.60']]],
            ['items' => []],
            ['items' => [['product_id' => $notOpened->id, 'operator' => 'cmcc', 'price' => '99.60']]],
            ['items' => [['product_id' => $product->id, 'operator' => 'cucc', 'price' => '99.60']]],
            ['items' => [['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '0']]],
            ['items' => [['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '99.60'], ['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '99.70']]],
        ] as $invalid) {
            $this->assertSame(422, $create($invalid)->getStatusCode(), json_encode($invalid));
        }

        $cancelled = $this->body($create(['items' => [['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '90.00']]]));
        $created = $create([
            'remark' => '12 月调价',
            'items' => [
                ['product_id' => $product->id, 'operator' => 'cmcc', 'price' => '99.6'],
                ['product_id' => $product->id, 'operator' => 'ctcc', 'price' => '99.00'],
                ['product_id' => $other->id, 'operator' => 'cmcc', 'price' => '49.90'],
            ],
        ]);
        $this->assertSame(200, $created->getStatusCode(), (string) $created->getBody());
        $plan = $this->body($created);
        $this->assertSame(['pending', $at, '12 月调价'], [$plan['status'], $plan['effective_at'], $plan['remark']]);
        $this->assertSame(['99.60', '99.00', '49.90'], array_column($plan['items'], 'price'));
        $this->assertSame('99.50', $plan['items'][0]['current_price']);

        $this->assertSame('cancelled', $this->body($this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/price-plans/{$cancelled['id']}/cancel", $token))['status']);
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/price-plans/{$cancelled['id']}/cancel", $token)->getStatusCode(), '不能重复取消');

        // 商户后台看到待生效的价格（取消的不算）
        $merchantToken = $this->merchantLogin($merchant);
        $catalog = $this->body($this->jsonRequest('GET', '/merchant/products', $merchantToken))['products'];
        $byCode = array_column($catalog, null, 'product_code');
        $this->assertSame(['price' => '99.60', 'effective_at' => $at . ':00'], array_column($byCode[$product->code]['operators'], 'upcoming', 'operator')['cmcc']);

        // 到点前不执行；商户关掉了 other 之后照样调；删掉开通记录的跳过
        $service = make(MerchantPricePlanService::class);
        $this->assertSame(0, $service->applyDue(date('Y-m-d H:i:s')));
        MerchantProduct::where('merchant_id', $merchant->id)->where('product_id', $other->id)->delete();
        $this->assertSame(1, $service->applyDue(date('Y-m-d H:i:s', strtotime('+2 days'))));
        $this->assertFalse($service->apply($plan['id']), '已生效的不再执行');

        $applied = $this->body($this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-plans?status=applied", $token))['data'][0];
        $this->assertSame('applied', $applied['status']);
        $this->assertSame([['applied', '99.50', null], ['applied', '99.00', null], ['skipped', null, '商户没有开通这个商品']], array_map(
            static fn ($i) => [$i['result'], $i['old_price'], $i['result_message']],
            $applied['items']
        ));
        $products = $this->body($this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/products", $token));
        $this->assertSame(['cmcc' => '99.60', 'ctcc' => '99.00'], $products[0]['prices']);
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/price-plans/{$plan['id']}/cancel", $token)->getStatusCode(), '已生效的不能取消');

        $logs = MerchantPriceLog::where('merchant_id', $merchant->id)->get();
        $this->assertCount(1, $logs, '电信价格没变不记，跳过的不记');
        $this->assertSame(['schedule', $plan['id'], '99.50', '99.60'], [$logs[0]->source, $logs[0]->plan_id, $logs[0]->old_price, $logs[0]->new_price]);

        // 商户后台的价格走势
        $trend = $this->body($this->jsonRequest('GET', "/merchant/products/price-trend?product_id={$product->id}&operator=cmcc", $merchantToken));
        $this->assertSame(['99.60'], array_column($trend['points'], 'price'));
        $this->assertNull($trend['upcoming']);
        $this->assertSame(404, $this->jsonRequest('GET', "/merchant/products/price-trend?product_id={$notOpened->id}&operator=cmcc", $merchantToken)->getStatusCode());
        $this->assertSame(422, $this->jsonRequest('GET', "/merchant/products/price-trend?product_id={$product->id}&operator=x", $merchantToken)->getStatusCode());

        $readOnly = $this->loginAs($this->createAdminWithPermissions(['merchant.view']));
        $this->assertSame(403, $this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/price-plans", $readOnly, ['effective_at' => $at, 'items' => []])->getStatusCode());
        $this->assertSame(200, $this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-plans", $readOnly)->getStatusCode());
    }

    public function testPlanListWithNoMatches()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view']));
        $merchant = $this->createMerchant();

        $response = $this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-plans", $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->body($response)['data']);
        $this->assertSame([], $this->body($this->jsonRequest('GET', "/admin/merchants/{$merchant->id}/price-logs", $token))['data']);
    }

    private function merchantLogin(Merchant $merchant): ?string
    {
        $user = MerchantUser::create([
            'merchant_id' => $merchant->id,
            'username' => $this->uniq('mu_'),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ]);
        $response = $this->client->request('POST', '/merchant/auth/login', [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => ['username' => $user->username, 'password' => self::PASSWORD],
        ]);

        return $this->body($response)['token'] ?? null;
    }
}
