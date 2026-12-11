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

namespace HyperfTest\Cases\Merchant;

use App\Model\Merchant;
use App\Model\MerchantBalanceLog;
use App\Model\MerchantDailyStatement;
use App\Model\MerchantUser;
use App\Model\Order;
use App\Service\Merchant\MerchantStatementService;
use HyperfTest\Cases\Admin\CreatesAdmins;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\HttpTestCase;

use function Hyperf\Support\make;

/**
 * 商户对账单：按天汇总消耗金额、加款金额、下单 / 成功数量，带加款明细和下单明细；只能看自己的。
 *
 * @internal
 * @coversNothing
 */
class MerchantStatementTest extends HttpTestCase
{
    use CreatesAdmins;
    use CreatesCatalog;

    private const PASSWORD = 'correct-password';

    /** 用很早的日期，不和别的用例的数据混在一起 */
    private const DAY = '2020-01-15';

    protected function tearDown(): void
    {
        MerchantDailyStatement::where('stat_date', self::DAY)->delete();
        $this->cleanUpCatalog();
        $this->cleanUpAdmins();
        parent::tearDown();
    }

    public function testGenerateAndViewStatement()
    {
        $mine = $this->createMerchant();
        $theirs = $this->createMerchant();
        $quiet = $this->createMerchant();
        $this->createOrder($mine, 1001, '移动100', 'cmcc', 100, '99.50', Order::STATUS_SUCCESS, self::DAY . ' 08:00:00');
        $this->createOrder($mine, 1001, '移动100', 'cmcc', 100, '99.50', Order::STATUS_SUCCESS, self::DAY . ' 23:59:59');
        $this->createOrder($mine, 1001, '移动100', 'cmcc', 100, '99.50', Order::STATUS_FAILED, self::DAY . ' 09:00:00');
        $this->createOrder($mine, 1002, '电信50', 'ctcc', 50, '49.80', Order::STATUS_PROCESSING, self::DAY . ' 10:00:00');
        $this->createOrder($mine, 1001, '移动100', 'cmcc', 100, '99.50', Order::STATUS_SUCCESS, '2020-01-16 00:00:00');
        $this->createOrder($theirs, 1001, '移动100', 'cmcc', 100, '99.00', Order::STATUS_SUCCESS, self::DAY . ' 12:00:00');
        $this->recharge($mine, '500.00', self::DAY . ' 07:00:00', '加款申请 #1 审核通过');
        $this->recharge($mine, '300.00', self::DAY . ' 20:00:00', null);
        $this->recharge($mine, '1000.00', '2020-01-16 01:00:00', null);
        MerchantBalanceLog::create(['merchant_id' => $mine->id, 'type' => MerchantBalanceLog::TYPE_DEDUCT, 'amount' => '-10.00', 'balance_after' => '0', 'created_at' => self::DAY . ' 21:00:00']);
        $this->recharge($quiet, '20.00', self::DAY . ' 11:00:00', null);

        $service = make(MerchantStatementService::class);
        $this->assertSame(3, $service->generate(self::DAY), '有下单或有加款的商户各一张');
        $this->assertSame(3, $service->generate(self::DAY), '重算覆盖，不重复');
        $this->assertSame(3, MerchantDailyStatement::where('stat_date', self::DAY)->count());

        $token = $this->merchantLogin($mine);
        $list = $this->jsonRequest('GET', '/merchant/statements?date_from=2020-01-01&date_to=2020-01-31', $token);
        $this->assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        $body = $this->body($list);
        $this->assertSame(1, $body['total'], '只看到自己的');
        $this->assertSame([
            'stat_date' => self::DAY,
            'consumed_amount' => '199.00',
            'order_count' => 4,
            'success_count' => 2,
            'failed_count' => 1,
            'unfinished_count' => 1,
            'recharge_amount' => '800.00',
            'recharge_count' => 2,
            'refund_amount' => '0.00',
            'refund_count' => 0,
        ], array_diff_key($body['data'][0], ['generated_at' => 1]));

        $detail = $this->body($this->jsonRequest('GET', '/merchant/statements/' . self::DAY, $token));
        $this->assertSame(['500.00', '300.00'], array_column($detail['recharges'], 'amount'), '只有当天的加款，人工扣款不算');
        $this->assertSame('加款申请 #1 审核通过', $detail['recharges'][0]['remark']);
        // MySQL 的 JSON 列不保留键顺序
        $this->assertEquals([
            ['product_id' => 1002, 'product_name' => '电信50', 'operator' => 'ctcc', 'face_value' => 50, 'order_count' => 1, 'success_count' => 0, 'failed_count' => 0, 'consumed_amount' => '0.00'],
            ['product_id' => 1001, 'product_name' => '移动100', 'operator' => 'cmcc', 'face_value' => 100, 'order_count' => 3, 'success_count' => 2, 'failed_count' => 1, 'consumed_amount' => '199.00'],
        ], $detail['product_details']);

        $this->assertSame(404, $this->jsonRequest('GET', '/merchant/statements/2020-01-16', $token)->getStatusCode());
        $this->assertSame(422, $this->jsonRequest('GET', '/merchant/statements/2020-02-30', $token)->getStatusCode());
        $this->assertSame(422, $this->jsonRequest('GET', '/merchant/statements?date_from=2020-02-01&date_to=2020-01-01', $token)->getStatusCode());
        $this->assertSame(401, $this->jsonRequest('GET', '/merchant/statements', null)->getStatusCode());

        $quietStatement = $this->body($this->jsonRequest('GET', '/merchant/statements/' . self::DAY, $this->merchantLogin($quiet)));
        $this->assertSame(['0.00', 0, '20.00', []], [$quietStatement['consumed_amount'], $quietStatement['order_count'], $quietStatement['recharge_amount'], $quietStatement['product_details']]);
    }

    public function testFindsDaysWhoseOrdersFinishedAfterGenerating()
    {
        $merchant = $this->createMerchant();
        $this->createOrder($merchant, 1001, '移动100', 'cmcc', 100, '99.50', Order::STATUS_SUCCESS, self::DAY . ' 08:00:00');
        $this->createOrder($merchant, 1001, '移动100', 'cmcc', 100, '99.50', Order::STATUS_TIMEOUT, self::DAY . ' 09:00:00');
        $service = make(MerchantStatementService::class);
        $service->generate(self::DAY);
        $this->assertSame([], $service->staleDates(self::DAY, self::DAY), '还没出结果的和生成时一样，不用重新生成');

        // 超时单后来查到成功
        Order::where('merchant_id', $merchant->id)->where('status', Order::STATUS_TIMEOUT)->update(['status' => Order::STATUS_SUCCESS]);
        $this->assertSame([self::DAY], $service->staleDates(self::DAY, self::DAY));

        $service->generate(self::DAY);
        $this->assertSame([], $service->staleDates(self::DAY, self::DAY), '重新生成后对上了');
        $statement = MerchantDailyStatement::where('merchant_id', $merchant->id)->where('stat_date', self::DAY)->first();
        $this->assertSame([2, '199.00'], [$statement->success_count, $statement->consumed_amount]);
    }

    public function testListWithNoMatches()
    {
        $token = $this->merchantLogin($this->createMerchant());
        $response = $this->jsonRequest('GET', '/merchant/statements', $token);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->body($response)['data']);
    }

    private function createOrder(Merchant $merchant, int $productId, string $productName, string $operator, int $faceValue, string $salePrice, string $status, string $createdAt): void
    {
        $order = Order::create([
            'order_no' => date('YmdHis') . random_int(100000, 999999),
            'merchant_id' => $merchant->id,
            'merchant_order_no' => $this->uniq('M'),
            'product_id' => $productId,
            'product_code' => 'P',
            'product_name' => $productName,
            'mobile' => '1009' . random_int(1000000, 9999999),
            'operator' => $operator,
            'province' => '广东',
            'face_value' => $faceValue,
            'sale_price' => $salePrice,
            'status' => $status,
            'notify_status' => 'none',
        ]);
        Order::where('id', $order->id)->update(['created_at' => $createdAt]);
    }

    private function recharge(Merchant $merchant, string $amount, string $at, ?string $remark): void
    {
        MerchantBalanceLog::create([
            'merchant_id' => $merchant->id, 'type' => MerchantBalanceLog::TYPE_RECHARGE, 'amount' => $amount, 'balance_after' => $amount,
            'remark' => $remark, 'created_at' => $at,
        ]);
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
