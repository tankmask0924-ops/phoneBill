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

namespace HyperfTest\Cases\AfterSale;

use App\Model\AdminOperationLog;
use App\Model\AfterSaleCategory;
use HyperfTest\HttpTestCase;

/**
 * 售后分类：增删改、重名、软删除后能重建同名、停用和删除不影响已有售后单；售后期限设置。
 *
 * @internal
 * @coversNothing
 */
class AfterSaleCategoryTest extends HttpTestCase
{
    use AfterSaleScenarios;

    private const PASSWORD = 'correct-password';

    public function testCrud()
    {
        $admin = $this->adminToken();
        $name = $this->uniq('未到账');
        $created = $this->ok('POST', '/admin/after-sale-categories', $admin, ['name' => $name, 'tip' => '请上传截图', 'sort' => 3]);
        $this->afterSaleCategoryIds[] = $created['id'];
        $this->assertSame([$name, '请上传截图', 3, 'active'], [$created['name'], $created['tip'], $created['sort'], $created['status']]);
        $this->rejected(422, 'POST', '/admin/after-sale-categories', $admin, ['name' => $name], '重名');
        $this->rejected(422, 'POST', '/admin/after-sale-categories', $admin, ['name' => ''], '没填名称');
        $this->rejected(422, 'POST', '/admin/after-sale-categories', $admin, ['name' => $this->uniq('x'), 'status' => 'bad'], '状态不对');
        $this->rejected(422, 'PUT', "/admin/after-sale-categories/{$created['id']}", $admin, ['sort' => -1], '排序不对');
        $this->rejected(404, 'PUT', '/admin/after-sale-categories/999999999', $admin, ['sort' => 1]);

        $merchant = $this->createMerchant();
        $token = $this->merchantToken($merchant);
        $s = $this->openAfterSale($token, $this->createOrder($merchant), AfterSaleCategory::find($created['id']));
        $names = fn () => array_column($this->ok('GET', '/merchant/after-sale-categories', $token), 'name');
        $this->assertContains($name, $names());

        // 停用后商户选不到，已有售后单照常
        $this->assertSame('disabled', $this->ok('PUT', "/admin/after-sale-categories/{$created['id']}", $admin, ['status' => 'disabled'])['status']);
        $this->assertNotContains($name, $names());
        $this->assertSame('pending', $this->ok('POST', "/merchant/after-sales/{$s['id']}/messages", $token, ['content' => '还能说话'])['status']);

        // 软删除后可以建同名的，已有售后单还显示原来的分类名
        $this->ok('DELETE', "/admin/after-sale-categories/{$created['id']}", $admin);
        $this->assertNotNull(AfterSaleCategory::withTrashed()->find($created['id'])->deleted_at);
        $this->assertNotContains($created['id'], array_column($this->ok('GET', '/admin/after-sale-categories', $admin), 'id'));
        $again = $this->ok('POST', '/admin/after-sale-categories', $admin, ['name' => $name]);
        $this->afterSaleCategoryIds[] = $again['id'];
        $this->assertNotSame($created['id'], $again['id']);
        $this->assertSame($name, $this->ok('GET', "/merchant/after-sales/{$s['id']}", $token)['category_name']);

        foreach (['create', 'update', 'delete'] as $action) {
            $this->assertSame(1, AdminOperationLog::where('action', "{$action}_after_sale_category")->where('target_id', $created['id'])->count());
        }
    }
}
