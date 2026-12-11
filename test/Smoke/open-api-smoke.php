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
use App\Service\Merchant\MerchantLookupService;
use App\Service\Merchant\MerchantPriceService;
use App\Service\Product\ProductRouteService;
use Hyperf\Context\ApplicationContext;
use Hyperf\DbConnection\Db;

/*
 * 开放接口下单冒烟测试：对着正在运行的服务走一遍真实的 HTTP 请求，改完订单、资金、列表相关的代码后跑一下。
 *
 *   docker exec pb composer smoke -- --password=本机管理员密码
 *
 * 选项：--username（默认 admin）、--base（默认 http://127.0.0.1:9501，容器里的端口）、--keep（不清理，留着看数据）。
 *
 * 1. 用管理后台接口建 3 个模拟供应商（成功 / 失败 / 处理中等回调）、4 个平台商品、1 个可撤单分类、1 个商户，开通并加款 1000 元；
 * 2. 按 docs/api.md 自己签名调开放接口：商品、余额、参数和签名错误、成功、换供应商、全部失败退款、供应商回调、撤单、余额不足；
 * 3. 起一个本地通知接收端，核对每笔订单都收到最终结果的通知、签名正确；
 * 4. 核对管理后台、商户后台的列表、筛选、汇总、资金流水；
 * 5. 删掉这次建的业务数据（订单、流水、商户、商品、供应商、分类），清相关缓存。管理后台操作日志、安全日志是审计记录，不删。
 *
 * 需要：服务和队列进程在跑（docker compose up -d），本机有号段数据（1380013 北京移动），本机管理员账号。
 * 只在本机 Docker 开发环境跑：服务器不是 Docker，在服务器上会直接退出。
 */
if (! file_exists('/.dockerenv')) {
    fwrite(STDERR, "只在本机 Docker 开发环境跑（会建测试商户和订单），这里不是 Docker 容器，退出。\n");
    exit(1);
}
$options = getopt('', ['username:', 'password:', 'base:', 'keep']);
if (! isset($options['password'])) {
    fwrite(STDERR, "用法：docker exec pb composer smoke -- --password=本机管理员密码 [--username=admin] [--keep]\n");
    exit(1);
}

require dirname(__DIR__) . '/bootstrap.php';

$smoke = new OpenApiSmoke(rtrim($options['base'] ?? 'http://127.0.0.1:9501', '/'), $options['username'] ?? 'admin', $options['password']);
try {
    $smoke->run();
} catch (Throwable $e) {
    $smoke->fail('中途出错：' . $e->getMessage());
} finally {
    isset($options['keep']) ? $smoke->keepNotice() : $smoke->cleanup();
    $smoke->stopReceiver();
}
exit($smoke->summary());

final class OpenApiSmoke
{
    /** 号段 1380013：北京移动 */
    private const MOBILE = '13800138000';

    private const PRICE = '99.50';

    private const NOTIFY_PORT = 9600;

    private string $run;

    private ?string $adminToken = null;

    private ?string $merchantToken = null;

    /** @var array<string, mixed> 这次建的数据，清理用 */
    private array $created = ['suppliers' => [], 'supplier_products' => [], 'products' => [], 'categories' => []];

    private string $appKey = '';

    private string $appSecret = '';

    private string $notifyLog;

    /** @var null|resource */
    private $receiver;

    private int $passed = 0;

    private int $failed = 0;

    public function __construct(private string $base, private string $username, private string $password)
    {
        $this->run = date('His') . random_int(10, 99);
        $this->notifyLog = sys_get_temp_dir() . "/smoke-notify-{$this->run}.log";
    }

    /**
     * 管理后台建模拟供应商、平台商品、可撤单分类、商户，开通商品、加款 1000 元。
     */
    private function setUp(): void
    {
        $this->section("准备数据（冒烟{$this->run}）");
        $categories = $this->must($this->admin('GET', '/admin/product-categories'), '商品分类');
        $categoryId = ($categories['data'] ?? $categories)[0]['id'] ?? throw new RuntimeException('本机还没有商品分类，先在管理后台建一个');
        $cancellable = $this->must($this->admin('POST', '/admin/product-categories', ['name' => "冒烟{$this->run}可撤单", 'allow_cancel' => true]), '可撤单分类');
        $this->created['categories'][] = $cancellable['id'];

        foreach (['ok' => 'success', 'fail' => 'failed', 'wait' => 'processing'] as $key => $result) {
            $supplier = $this->must($this->admin('POST', '/admin/suppliers', [
                'name' => "冒烟{$this->run}-{$key}", 'code' => $this->supplierCode($key), 'driver' => 'mock', 'config' => ['result' => $result, 'cancel_result' => 'accepted'],
            ]), "供应商 {$key}");
            $this->created['suppliers'][$key] = $supplier['id'];
            $product = $this->must($this->admin('POST', '/admin/supplier-products', [
                'supplier_id' => $supplier['id'], 'name' => "冒烟{$this->run}移动100-{$key}", 'face_value' => 100, 'cost_price' => '98.00',
                'external_code' => "smoke100{$key}", 'operators' => ['cmcc'], 'provinces' => ['*'],
            ]), "供应商商品 {$key}");
            $this->created['supplier_products'][$key] = $product['id'];
        }
        $route = fn (string $key, int $priority) => ['supplier_product_id' => $this->created['supplier_products'][$key], 'priority' => $priority];
        foreach ([
            'ok' => [[$route('ok', 1)], $categoryId],
            'failover' => [[$route('fail', 1), $route('ok', 2)], $categoryId],
            'allfail' => [[$route('fail', 1)], $categoryId],
            'wait' => [[$route('wait', 1)], $cancellable['id']],
        ] as $key => [$routes, $category]) {
            $product = $this->must($this->admin('POST', '/admin/products', [
                'category_id' => $category, 'face_value' => 100, 'name' => "冒烟{$this->run}{$key}100元", 'routes' => $routes, 'prices' => ['cmcc' => self::PRICE],
            ]), "平台商品 {$key}");
            $this->created['products'][$key] = ['id' => $product['id'], 'code' => $product['code']];
        }

        $merchant = $this->must($this->admin('POST', '/admin/merchants', ['name' => "冒烟{$this->run}商户", 'notify_url' => 'http://127.0.0.1:' . self::NOTIFY_PORT . '/notify']), '商户');
        $this->created['merchant_id'] = $merchant['id'];
        $this->appKey = $merchant['app_key'];
        $this->appSecret = $merchant['app_secret'];
        foreach ($this->created['products'] as $key => $product) {
            $this->must($this->admin('PUT', "/admin/merchants/{$merchant['id']}/products/{$product['id']}", ['status' => 'active', 'prices' => ['cmcc' => self::PRICE]]), "开通 {$key}");
        }
        $this->must($this->admin('POST', "/admin/merchants/{$merchant['id']}/balance", ['type' => 'recharge', 'amount' => '1000.00', 'remark' => '冒烟测试加款']), '加款');
        echo "  商户 #{$merchant['id']}，3 个供应商、4 个商品已建好\n";
    }

    public function run(): void
    {
        if (Db::table('mobile_segments')->where('segment', substr(self::MOBILE, 0, 7))->doesntExist()) {
            throw new RuntimeException('本机没有号段 ' . substr(self::MOBILE, 0, 7) . '，先用 segment:import 导入号段');
        }
        $this->startReceiver();
        $this->setUp();

        $this->section('商品、余额');
        [$s, $b] = $this->open('GET', 'products');
        $products = array_column($b['data'] ?? [], null, 'product_code');
        $this->check($s === 200 && count($products) === 4 && ($products[$this->code('ok')]['prices']['cmcc'] ?? null) === self::PRICE, '商品列表：4 个，移动价 ' . self::PRICE, $b);
        $this->check($this->balance() === '1000.00', '余额 1000.00');

        $this->section('参数和签名校验');
        $this->checkCode($this->open('POST', 'recharge', $this->order('ok'), 'wrong-secret'), 'INVALID_SIGN', '签名错误');
        $this->checkCode($this->open('POST', 'recharge', ['product_code' => 'NO_SUCH'] + $this->order('ok')), 'PRODUCT_NOT_AVAILABLE', '没开通的商品');
        $this->checkCode($this->open('POST', 'recharge', ['mobile' => '12345'] + $this->order('ok')), 'INVALID_PARAMS', '手机号不对');
        $this->checkCode($this->open('GET', 'order', ['merchant_order_no' => 'NO_SUCH_ORDER']), 'ORDER_NOT_FOUND', '查不存在的单');

        $this->section('1. 正常成功');
        $first = $this->order('ok');
        [$s, $b] = $this->open('POST', 'recharge', $first);
        $this->check($s === 200 && ($b['data']['status'] ?? null) === 'processing' && ($b['data']['amount'] ?? null) === self::PRICE, '下单受理：processing，扣 ' . self::PRICE, $b);
        $this->check($this->balance() === '900.50', '余额扣到 900.50');
        [, $again] = $this->open('POST', 'recharge', $first);
        $this->check(($again['data']['order_no'] ?? null) === $b['data']['order_no'] && $this->balance() === '900.50', '同一商户订单号再下：返回原单，不重复扣款', $again);
        $this->check(($this->waitFinal($first['merchant_order_no'])['status'] ?? null) === 'success', '最终成功');
        [, $byNo] = $this->open('GET', 'order', ['order_no' => $b['data']['order_no']]);
        $this->check(($byNo['data']['status'] ?? null) === 'success', '按平台订单号查也是成功');
        $orders = ['ok' => $b['data']['order_no']];

        $this->section('2. 第一家失败，自动换下一家');
        $failover = $this->order('failover');
        [, $b] = $this->open('POST', 'recharge', $failover);
        $orders['failover'] = $b['data']['order_no'];
        $this->check(($this->waitFinal($failover['merchant_order_no'])['status'] ?? null) === 'success', '换供应商后成功');
        $detail = $this->admin('GET', '/admin/orders/' . $this->adminOrderId($orders['failover']))[1];
        $this->check(array_column($detail['attempts'] ?? [], 'status') === ['failed', 'success'], '后台详情：两次提交，先失败后成功', $detail['attempts'] ?? $detail);
        $this->check($this->balance() === '801.00', '余额 801.00');

        $this->section('3. 全部失败，退款');
        $allFail = $this->order('allfail');
        [, $b] = $this->open('POST', 'recharge', $allFail);
        $orders['allfail'] = $b['data']['order_no'];
        $this->check(($this->waitFinal($allFail['merchant_order_no'])['status'] ?? null) === 'failed', '最终失败');
        $this->check($this->balance() === '801.00', '已退款，余额回到 801.00');

        $this->section('4. 上游处理中，供应商回调成功');
        $callback = $this->order('wait');
        [, $b] = $this->open('POST', 'recharge', $callback);
        $orders['callback'] = $b['data']['order_no'];
        $this->waitSubmitted($orders['callback']);
        [, $q] = $this->open('GET', 'order', ['merchant_order_no' => $callback['merchant_order_no']]);
        $this->check(($q['data']['status'] ?? null) === 'processing', '提交后上游处理中', $q);
        [$s] = $this->supplierCallback($orders['callback'], 'success');
        $this->check($s === 200, '供应商回调接收 HTTP 200');
        $this->check(($this->waitFinal($callback['merchant_order_no'])['status'] ?? null) === 'success', '回调后成功');
        $this->check($this->balance() === '701.50', '余额 701.50');

        $this->section('5. 撤单：受理后上游回调失败 → 撤单成功、退款');
        $cancel = $this->order('wait');
        [, $b] = $this->open('POST', 'recharge', $cancel);
        $orders['cancel'] = $b['data']['order_no'];
        $this->waitSubmitted($orders['cancel']);
        [, $c] = $this->open('POST', 'cancel', ['merchant_order_no' => $cancel['merchant_order_no']]);
        $this->check(($c['data']['cancel_status'] ?? null) === 'cancelling', '撤单受理：cancelling', $c);
        [, $q] = $this->open('GET', 'order', ['merchant_order_no' => $cancel['merchant_order_no']]);
        $this->check(($q['data']['status'] ?? null) === 'processing', '撤单中订单仍是 processing', $q);
        $this->supplierCallback($orders['cancel'], 'failed');
        $this->check(($this->waitFinal($cancel['merchant_order_no'])['status'] ?? null) === 'failed', '撤单成功，订单失败');
        $this->check($this->balance() === '701.50', '已退款，余额仍是 701.50');
        $this->checkCode($this->open('POST', 'cancel', ['merchant_order_no' => $first['merchant_order_no']]), 'CANCEL_NOT_ALLOWED', '已成功的单不能撤');

        $this->section('6. 余额不足');
        $this->must($this->admin('POST', "/admin/merchants/{$this->created['merchant_id']}/balance", ['type' => 'deduct', 'amount' => '650.00', 'remark' => '冒烟测试扣款']), '扣款');
        $this->checkCode($this->open('POST', 'recharge', $this->order('ok')), 'INSUFFICIENT_BALANCE', '余额 51.50 下 ' . self::PRICE . ' 的单');
        $this->check($this->balance() === '51.50', '余额没动');

        $this->section('7. 通知商户（验签）');
        $this->checkNotifications([$orders['ok'] => 'success', $orders['failover'] => 'success', $orders['allfail'] => 'failed', $orders['callback'] => 'success', $orders['cancel'] => 'failed']);

        $this->section('8. 管理后台：列表、筛选、汇总、流水');
        $merchantId = $this->created['merchant_id'];
        $this->check(($this->admin('GET', '/admin/orders', ['merchant_id' => $merchantId])[1]['total'] ?? null) === 5, '按商户筛：5 笔');
        $this->check(($this->admin('GET', '/admin/orders', ['merchant_id' => $merchantId, 'status' => 'failed'])[1]['total'] ?? null) === 2, '按状态筛失败：2 笔');
        $this->check(($this->admin('GET', '/admin/orders', ['mobile' => self::MOBILE . "\n13900000000"])[1]['total'] ?? 0) >= 5, '批量手机号筛选包含这 5 笔');
        [, $sum] = $this->admin('GET', '/admin/orders/summary', ['merchant_id' => $merchantId]);
        $this->check([$sum['order_count'] ?? null, $sum['success_count'] ?? null, $sum['failed_count'] ?? null, $sum['amount'] ?? null] === [5, 3, 2, '298.50'], '汇总：5 单、成功 3、失败 2、成功金额 298.50', $sum);
        $this->check(($this->admin('GET', '/admin/balance-logs', ['merchant_id' => $merchantId])[1]['total'] ?? null) === 9, '资金流水 9 条（加款、5 次扣款、2 次退款、扣款）');
        $this->check(($this->admin('GET', '/admin/balance-logs', ['order_no' => $orders['allfail']])[1]['total'] ?? null) === 2, '按订单号查流水：扣款 + 退款');

        $this->section('9. 商户后台：首页、订单筛选、汇总、流水');
        $this->merchantLogin();
        [, $dash] = $this->merchant('dashboard');
        $today = $dash['today'] ?? [];
        $this->check([$today['order_count'] ?? null, $today['success_count'] ?? null, $today['failed_count'] ?? null, $today['success_amount'] ?? null, $dash['balance'] ?? null] === [5, 3, 2, '298.50', '51.50'], '首页今日：5 单、成功 3、失败 2、298.50，余额 51.50', $dash);
        $this->check(($this->merchant('orders')[1]['total'] ?? null) === 5, '订单列表 5 笔');
        $this->check(($this->merchant('orders', ['status' => 'processing'])[1]['total'] ?? null) === 0, '筛处理中：0 笔');
        $this->check(($this->merchant('orders', ['status' => 'success'])[1]['total'] ?? null) === 3, '筛成功：3 笔');
        [, $kw] = $this->merchant('orders', ['keyword' => $allFail['merchant_order_no']]);
        $this->check(($kw['total'] ?? null) === 1 && ($kw['data'][0]['status'] ?? null) === 'failed', '按商户订单号查：1 笔失败', $kw);
        [, $msum] = $this->merchant('orders/summary');
        $this->check([$msum['order_count'] ?? null, $msum['success_rate'] ?? null, $msum['amount'] ?? null] === [5, '60.00', '298.50'], '汇总：成功率 60.00%、298.50', $msum);
        $this->check(($this->merchant('balance-logs')[1]['total'] ?? null) === 9, '资金流水 9 条');
        $this->check(($this->merchant('balance-logs', ['type' => 'order_refund'])[1]['total'] ?? null) === 2, '按类型筛退款：2 条');
        [, $none] = $this->merchant('orders', ['keyword' => 'NO_SUCH_ORDER_X']);
        $this->check(($none['total'] ?? null) === 0 && ($none['data'] ?? null) === [], '筛不出的条件：空列表', $none);
    }

    public function fail(string $message): void
    {
        ++$this->failed;
        echo "  ✗ {$message}\n";
    }

    /**
     * 删掉这次建的业务数据、清相关缓存。管理后台操作日志、安全日志是审计记录，不删。
     */
    public function cleanup(): void
    {
        $merchantId = (int) ($this->created['merchant_id'] ?? 0);
        $productIds = array_values($this->created['products'] ? array_column($this->created['products'], 'id') : []);
        $supplierIds = array_values($this->created['suppliers']);
        $supplierProductIds = array_values($this->created['supplier_products']);
        $orderIds = $merchantId ? Db::table('orders')->where('merchant_id', $merchantId)->pluck('id')->all() : [];
        $merchantProductIds = $merchantId ? Db::table('merchant_products')->where('merchant_id', $merchantId)->pluck('id')->all() : [];
        Db::transaction(static function () use ($merchantId, $productIds, $supplierIds, $supplierProductIds, $orderIds, $merchantProductIds) {
            foreach (['order_notify_logs', 'order_cancels', 'order_attempts'] as $table) {
                Db::table($table)->whereIn('order_id', $orderIds)->delete();
            }
            Db::table('orders')->whereIn('id', $orderIds)->delete();
            Db::table('merchant_product_prices')->whereIn('merchant_product_id', $merchantProductIds)->delete();
            foreach (['merchant_balance_logs', 'merchant_price_logs', 'merchant_products', 'merchant_users'] as $table) {
                Db::table($table)->where('merchant_id', $merchantId)->delete();
            }
            Db::table('merchants')->where('id', $merchantId)->delete();
            foreach (['product_routes', 'product_prices', 'product_daily_stats', 'province_product_daily_stats'] as $table) {
                Db::table($table)->whereIn('product_id', $productIds)->delete();
            }
            Db::table('products')->whereIn('id', $productIds)->delete();
            foreach (['supplier_product_operators', 'supplier_product_provinces'] as $table) {
                Db::table($table)->whereIn('supplier_product_id', $supplierProductIds)->delete();
            }
            Db::table('supplier_products')->whereIn('id', $supplierProductIds)->delete();
            foreach (['supplier_provinces', 'province_daily_stats'] as $table) {
                Db::table($table)->whereIn('supplier_id', $supplierIds)->delete();
            }
            Db::table('suppliers')->whereIn('id', $supplierIds)->delete();
        });
        Db::table('product_categories')->whereIn('id', $this->created['categories'])->delete();

        $container = ApplicationContext::getContainer();
        $container->get(ProductRouteService::class)->flushConfig();
        $container->get(MerchantPriceService::class)->flush();
        if ($this->appKey !== '') {
            $container->get(MerchantLookupService::class)->forget($this->appKey);
        }
        echo "\n已删除这次建的商户、供应商、商品、分类、订单和资金流水（操作日志、安全日志保留）。\n";
    }

    public function keepNotice(): void
    {
        echo "\n--keep：数据没删，商户 #" . ($this->created['merchant_id'] ?? '?') . "，名称前缀「冒烟{$this->run}」。\n";
    }

    public function stopReceiver(): void
    {
        if (is_resource($this->receiver)) {
            proc_terminate($this->receiver);
            proc_close($this->receiver);
        }
        @unlink($this->notifyLog);
    }

    /**
     * @return int 进程退出码：全部通过 0，否则 1
     */
    public function summary(): int
    {
        echo "\n" . ($this->failed === 0 ? "全部通过（{$this->passed} 项）" : "{$this->failed} 项没通过，{$this->passed} 项通过") . "\n";

        return $this->failed === 0 ? 0 : 1;
    }

    private function startReceiver(): void
    {
        file_put_contents($this->notifyLog, '');
        $this->receiver = proc_open(
            ['php', '-S', '127.0.0.1:' . self::NOTIFY_PORT, __DIR__ . '/notify-receiver.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['SMOKE_NOTIFY_LOG' => $this->notifyLog] + getenv(),
        );
        usleep(300000);
    }

    /**
     * 每笔订单最后一条通知是预期的结果，而且所有通知的签名都对。
     *
     * @param array<string, string> $expect 平台订单号 => 最终状态
     */
    private function checkNotifications(array $expect): void
    {
        $last = [];
        $badSign = 0;
        for ($i = 0; $i < 20 && array_intersect_key($last, $expect) != $expect; ++$i) {
            usleep(500000);
            $last = [];
            $badSign = 0;
            foreach (file($this->notifyLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $notify = json_decode($line, true);
                if (! is_array($notify)) {
                    continue;
                }
                $badSign += self::sign($notify, $this->appSecret) === ($notify['sign'] ?? '') ? 0 : 1;
                $last[$notify['order_no']] = $notify['status'];
            }
        }
        $this->check($badSign === 0, '通知的签名都对');
        $this->check(array_intersect_key($last, $expect) == $expect, count($expect) . ' 笔订单都通知了最终结果', $last);
    }

    private function section(string $title): void
    {
        echo "== {$title}\n";
    }

    private function check(bool $ok, string $what, mixed $detail = null): void
    {
        $ok ? ++$this->passed : ++$this->failed;
        echo ($ok ? '  ✓ ' : '  ✗ ') . $what . ($ok || $detail === null ? '' : '  → ' . json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
    }

    /**
     * @param array{0: int, 1: mixed} $response
     */
    private function checkCode(array $response, string $code, string $what): void
    {
        $this->check(($response[1]['code'] ?? null) === $code, "{$what} → {$code}", $response[1]);
    }

    /**
     * @param array{0: int, 1: mixed} $response
     * @return array<string, mixed>
     */
    private function must(array $response, string $what): array
    {
        [$status, $body] = $response;
        if ($status >= 300 || ! is_array($body)) {
            throw new RuntimeException("{$what}失败（HTTP {$status}）：" . json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        return $body;
    }

    /**
     * @return array<string, string> 下单参数，商户订单号每次不同
     */
    private function order(string $product): array
    {
        return ['product_code' => $this->code($product), 'mobile' => self::MOBILE, 'merchant_order_no' => 'SMOKE' . $this->run . random_int(100000, 999999)];
    }

    private function code(string $product): string
    {
        return $this->created['products'][$product]['code'];
    }

    private function supplierCode(string $key): string
    {
        return "smoke_{$this->run}_{$key}";
    }

    private function balance(): ?string
    {
        return $this->open('GET', 'balance')[1]['data']['balance'] ?? null;
    }

    /**
     * 等订单出结果（成功 / 失败），最多等 $seconds 秒。
     *
     * @return array<string, mixed>
     */
    private function waitFinal(string $merchantOrderNo, int $seconds = 25): array
    {
        $data = [];
        for ($i = 0; $i < $seconds * 2; ++$i) {
            $data = $this->open('GET', 'order', ['merchant_order_no' => $merchantOrderNo])[1]['data'] ?? [];
            if (($data['status'] ?? 'processing') !== 'processing') {
                break;
            }
            usleep(500000);
        }

        return $data;
    }

    /**
     * 等队列把订单提交给供应商（有了提交记录），供应商回调、撤单都要在这之后。
     */
    private function waitSubmitted(string $orderNo): void
    {
        for ($i = 0; $i < 40; ++$i) {
            $orderId = Db::table('orders')->where('order_no', $orderNo)->value('id');
            if ($orderId !== null && Db::table('order_attempts')->where('order_id', $orderId)->exists()) {
                return;
            }
            usleep(250000);
        }
        throw new RuntimeException("订单 {$orderNo} 10 秒内没提交给供应商，看看队列进程（async-queue）在不在");
    }

    /**
     * @return array{0: int, 1: mixed}
     */
    private function supplierCallback(string $orderNo, string $status): array
    {
        return $this->http('POST', '/notify/supplier/' . $this->supplierCode('wait'), [], [], (string) json_encode(['attempt_no' => $orderNo . '01', 'status' => $status]));
    }

    private function adminOrderId(string $orderNo): int
    {
        return (int) ($this->admin('GET', '/admin/orders', ['keyword' => $orderNo])[1]['data'][0]['id'] ?? 0);
    }

    private function merchantLogin(): void
    {
        $username = 'smoke' . $this->run;
        $password = 'Sm' . bin2hex(random_bytes(8));
        $this->must($this->admin('POST', "/admin/merchants/{$this->created['merchant_id']}/users", ['username' => $username, 'password' => $password]), '商户后台账号');
        [, $login] = $this->http('POST', '/merchant/auth/login', ['username' => $username, 'password' => $password]);
        $this->merchantToken = $login['token'] ?? null;
        $this->check($this->merchantToken !== null, '商户后台登录', $login);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: int, 1: mixed}
     */
    private function admin(string $method, string $path, array $data = []): array
    {
        if ($this->adminToken === null) {
            $login = $this->must($this->http('POST', '/admin/auth/login', ['username' => $this->username, 'password' => $this->password]), '管理后台登录');
            $this->adminToken = $login['token'] ?? throw new RuntimeException('管理后台登录没拿到 token（开了短信验证的话先关掉）');
        }

        return $this->http($method, $path, $data, ["Authorization: Bearer {$this->adminToken}"]);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: int, 1: mixed}
     */
    private function merchant(string $path, array $query = []): array
    {
        return $this->http('GET', '/merchant/' . $path, $query, ["Authorization: Bearer {$this->merchantToken}"]);
    }

    /**
     * 调开放接口，按 docs/api.md 2.2 签名。
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: mixed}
     */
    private function open(string $method, string $path, array $params = [], ?string $secret = null): array
    {
        $params += ['app_key' => $this->appKey, 'timestamp' => (string) time(), 'nonce' => bin2hex(random_bytes(8))];
        $params['sign'] = self::sign($params, $secret ?? $this->appSecret);

        return $this->http($method, '/open/v1/' . $path, $params);
    }

    /**
     * docs/api.md 2.2：去掉 sign 和空值，按参数名排序，key=value 用 & 连起来，HMAC-SHA256 转小写十六进制。
     * 故意不用 App\Security\OpenApiSigner，按文档自己实现，等于从商户那边核对。
     *
     * @param array<string, mixed> $params
     */
    private static function sign(array $params, string $secret): string
    {
        unset($params['sign']);
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        ksort($params, SORT_STRING);
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return hash_hmac('sha256', implode('&', $pairs), $secret);
    }

    /**
     * @param array<string, mixed> $data GET 拼到地址上，其他按 JSON 发
     * @param list<string> $headers
     * @return array{0: int, 1: mixed} HTTP 状态码、解析后的 JSON（不是 JSON 就是原文）
     */
    private function http(string $method, string $path, array $data = [], array $headers = [], ?string $rawBody = null): array
    {
        $url = $this->base . $path . ($method === 'GET' && $data ? '?' . http_build_query($data) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20]);
        if ($method !== 'GET') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody ?? json_encode($data, JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false) {
            throw new RuntimeException("请求 {$url} 失败：" . curl_error($ch) . '（服务没起？）');
        }

        return [$status, json_decode((string) $body, true) ?? $body];
    }
}
