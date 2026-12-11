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

namespace App\Service\Merchant;

use App\Dao\MerchantBalanceLogDao;
use App\Dao\MerchantDailyStatementDao;
use App\Dao\OrderDao;
use App\Model\Merchant;
use App\Model\MerchantBalanceLog;
use App\Model\MerchantDailyStatement;
use App\Service\AbstractService;
use App\Support\StaleDates;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户每日对账单（docs/project.md 5.1「对账单」）。
 *
 * - 每天凌晨（MerchantStatementCrontab）生成前一天的，那天有下单、加款或售后退款的商户各一张；
 * - 订单按下单时间归属日期（和商品统计、商户消费一致），加款、售后退款按入账时间；
 * - 汇总：消耗金额（成功订单扣款合计，失败的已退款、处理中的不算，和商户消费口径一致）、加款金额（当日加款合计）、
 *   下单数量、成功数量；
 * - 下单明细按「商品 + 运营商 + 面值」汇总存在对账单里（快照），要重算用 stats:merchant-statement；生成时还没出结果的单
 *   后来出了结果（超时单查到结果、人工处理了异常单），每天生成前一天时由 staleDates() 找出最近几天的重新生成（MerchantStatementCrontab）；
 *   成功、失败之间人工改状态不跟着变；
 * - 售后退款（当日售后退款合计）单独一列，消耗金额不减退款；退款明细和加款明细一样查看时实时查；
 * - 加款明细是当天的「加款」资金流水（线下加款审核、支付宝转账、后台加款），流水只写不改，查看时实时查。
 */
class MerchantStatementService extends AbstractService
{
    private const MAX_PER_PAGE = 100;

    /** 不传日期时默认看最近多少天 */
    private const DEFAULT_DAYS = 31;

    /** 一次最多查多少天 */
    private const MAX_DAYS = 366;

    #[Inject]
    protected MerchantDailyStatementDao $statementDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected MerchantBalanceLogDao $balanceLogDao;

    /**
     * 生成一天的对账单，覆盖那天原有的。
     *
     * @return int 生成了几个商户的
     */
    public function generate(string $date): int
    {
        [$from, $to] = $this->dayRange($date);
        $merchants = [];
        foreach ($this->orderDao->merchantProductTotals($from, $to) as $row) {
            $merchantId = $row['merchant_id'];
            unset($row['merchant_id']);
            $m = &$merchants[$merchantId];
            $m ??= self::emptyStatement();
            $m['consumed_amount'] = bcadd($m['consumed_amount'], $row['consumed_amount'], 2);
            $m['order_count'] += $row['order_count'];
            $m['success_count'] += $row['success_count'];
            $m['failed_count'] += $row['failed_count'];
            $m['product_details'][] = $row;
            unset($m);
        }
        foreach ($this->balanceLogDao->rechargeTotals($from, $to) as $merchantId => $recharge) {
            $m = &$merchants[$merchantId];
            $m ??= self::emptyStatement();
            $m['recharge_amount'] = $recharge['amount'];
            $m['recharge_count'] = $recharge['count'];
            unset($m);
        }
        foreach ($this->balanceLogDao->afterSaleRefundTotals($from, $to) as $merchantId => $refund) {
            $m = &$merchants[$merchantId];
            $m ??= self::emptyStatement();
            $m['refund_amount'] = $refund['amount'];
            $m['refund_count'] = $refund['count'];
            unset($m);
        }

        $now = date('Y-m-d H:i:s');
        $rows = [];
        ksort($merchants);
        foreach ($merchants as $merchantId => $m) {
            $rows[] = ['merchant_id' => $merchantId, 'stat_date' => $date, 'generated_at' => $now]
                + array_merge($m, ['product_details' => json_encode($m['product_details'], JSON_UNESCAPED_UNICODE)]);
        }
        $this->statementDao->replaceDay($date, $rows);

        return count($rows);
    }

    /**
     * 对账单过期的日子：生成时有没出结果的订单，现在订单表里没出结果的数量对不上。
     *
     * @return list<string> 要重新生成的日期，从早到晚
     */
    public function staleDates(string $from, string $to): array
    {
        return StaleDates::find($this->statementDao->unfinishedByDate($from, $to), $this->orderDao->unfinishedCountByDate("{$from} 00:00:00", "{$to} 23:59:59"));
    }

    /**
     * 商户后台对账单列表。
     *
     * @param array<string, mixed> $query date_from / date_to（Y-m-d）/ page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(Merchant $merchant, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 31)));
        $to = $this->dateParam($query['date_to'] ?? null) ?? date('Y-m-d', strtotime('-1 day'));
        $from = $this->dateParam($query['date_from'] ?? null) ?? date('Y-m-d', strtotime("{$to} -" . (self::DEFAULT_DAYS - 1) . ' days'));
        if ($from > $to) {
            throw new HttpException(422, '开始日期不能晚于结束日期');
        }
        if ((strtotime($to) - strtotime($from)) / 86400 >= self::MAX_DAYS) {
            throw new HttpException(422, '一次最多查 ' . self::MAX_DAYS . ' 天');
        }
        $result = $this->statementDao->pageForMerchant($merchant->id, $from, $to, $page, $perPage);

        return [
            'data' => array_map(fn (MerchantDailyStatement $s) => $this->present($s), $result['data']),
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 一天的对账单和两个明细：当日加款明细、当日下单数量明细。
     *
     * @return array<string, mixed>
     */
    public function detail(Merchant $merchant, string $date): array
    {
        $date = $this->dateParam($date) ?? throw new HttpException(422, '日期格式是 Y-m-d');
        $statement = $this->statementDao->findForMerchant($merchant->id, $date);
        if ($statement === null) {
            throw new HttpException(404, '这天没有对账单');
        }
        [$from, $to] = $this->dayRange($date);

        return $this->present($statement) + [
            'product_details' => $statement->product_details,
            'recharges' => array_map(static fn (MerchantBalanceLog $l) => [
                'id' => $l->id,
                'amount' => $l->amount,
                'balance_after' => $l->balance_after,
                'remark' => $l->remark,
                'created_at' => $l->created_at?->toDateTimeString(),
            ], $this->balanceLogDao->rechargesForMerchant($merchant->id, $from, $to)),
            'refunds' => $this->refunds($merchant, $from, $to),
        ];
    }

    /**
     * 当日售后退款明细，带订单号和手机号。
     *
     * @return list<array<string, mixed>>
     */
    private function refunds(Merchant $merchant, string $from, string $to): array
    {
        $logs = $this->balanceLogDao->afterSaleRefundsForMerchant($merchant->id, $from, $to);
        $orderIds = array_values(array_unique(array_filter(array_map(static fn (MerchantBalanceLog $l) => $l->order_id, $logs))));
        $orders = $orderIds === [] ? [] : $this->orderDao->newQuery()->whereIn('id', $orderIds)->get(['id', 'order_no', 'merchant_order_no', 'mobile'])->keyBy('id')->all();

        return array_map(static fn (MerchantBalanceLog $l) => [
            'id' => $l->id,
            'amount' => $l->amount,
            'balance_after' => $l->balance_after,
            'order_no' => ($orders[$l->order_id] ?? null)?->order_no,
            'merchant_order_no' => ($orders[$l->order_id] ?? null)?->merchant_order_no,
            'mobile' => ($orders[$l->order_id] ?? null)?->mobile,
            'remark' => $l->remark,
            'created_at' => $l->created_at?->toDateTimeString(),
        ], $logs);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(MerchantDailyStatement $s): array
    {
        return [
            'stat_date' => (string) $s->stat_date,
            'consumed_amount' => $s->consumed_amount,
            'order_count' => $s->order_count,
            'success_count' => $s->success_count,
            'failed_count' => $s->failed_count,
            'unfinished_count' => max(0, $s->order_count - $s->success_count - $s->failed_count),
            'recharge_amount' => $s->recharge_amount,
            'recharge_count' => $s->recharge_count,
            'refund_amount' => $s->refund_amount,
            'refund_count' => $s->refund_count,
            'generated_at' => (string) $s->generated_at,
        ];
    }

    /**
     * @return array{consumed_amount: string, order_count: int, success_count: int, failed_count: int, recharge_amount: string, recharge_count: int, refund_amount: string, refund_count: int, product_details: list<array<string, mixed>>}
     */
    private static function emptyStatement(): array
    {
        return [
            'consumed_amount' => '0.00',
            'order_count' => 0,
            'success_count' => 0,
            'failed_count' => 0,
            'recharge_amount' => '0.00',
            'recharge_count' => 0,
            'refund_amount' => '0.00',
            'refund_count' => 0,
            'product_details' => [],
        ];
    }

    /**
     * @return array{0: string, 1: string} [当天 0 点, 次日 0 点)
     */
    private function dayRange(string $date): array
    {
        return [$date . ' 00:00:00', date('Y-m-d', strtotime("{$date} +1 day")) . ' 00:00:00'];
    }

    private function dateParam(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }
}
