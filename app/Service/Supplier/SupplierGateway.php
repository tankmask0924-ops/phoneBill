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

namespace App\Service\Supplier;

use App\Dao\SupplierDao;
use App\Dao\SupplierProductDao;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\Supplier;
use App\Network\HttpClient;
use App\Security\Encrypter;
use App\Service\AbstractService;
use App\Service\Setting\SettingService;
use App\Supplier\CallbackResult;
use App\Supplier\CancelResult;
use App\Supplier\ProvidesUpstreamProducts;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\SupplierDriverRegistry;
use App\Supplier\SupportsCancel;
use App\Supplier\UnclearResultException;
use App\Supplier\UpstreamProduct;
use Hyperf\Cache\Annotation\Cacheable;
use Hyperf\Cache\Annotation\CacheEvict;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Logger\LoggerFactory;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * 调供应商的统一出口：找驱动、解密接口参数、兜住驱动抛出的异常、记日志（渠道 supplier）。
 *
 * 驱动抛异常（网络超时等）一律当处理中，绝不当失败，之后靠回调或查单拿结果。
 */
class SupplierGateway extends AbstractService
{
    /** 系统配置里回调域名的设置项，值为 {base_url: string} */
    public const NOTIFY_BASE_SETTING = 'notify.base_url';

    #[Inject]
    protected SupplierDao $supplierDao;

    #[Inject]
    protected SettingService $settingService;

    #[Inject]
    protected SupplierProductDao $supplierProductDao;

    #[Inject]
    protected SupplierDriverRegistry $driverRegistry;

    #[Inject]
    protected Encrypter $encrypter;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    #[Inject]
    protected HttpClient $http;

    public function recharge(Order $order, OrderAttempt $attempt): RechargeResult
    {
        return $this->call('recharge', $order, $attempt);
    }

    public function query(Order $order, OrderAttempt $attempt): RechargeResult
    {
        return $this->call('query', $order, $attempt);
    }

    /**
     * 这次提交所在的供应商（含已删除的）的驱动能不能撤单。
     */
    public function supportsCancel(OrderAttempt $attempt): bool
    {
        $supplier = $this->supplierDao->findWithTrashed($attempt->supplier_id);

        return $supplier !== null && $this->driverRegistry->find($supplier->driver) instanceof SupportsCancel;
    }

    /**
     * 向上游申请撤掉这次提交。驱动抛异常（网络超时等）一律当没拿到明确答复，不当拒绝。
     */
    public function cancel(Order $order, OrderAttempt $attempt): CancelResult
    {
        [$supplier, $request] = $this->request($order, $attempt);
        $driver = $this->driver($supplier);
        if (! $driver instanceof SupportsCancel) {
            return CancelResult::rejected('充值通道不支持撤单');
        }
        try {
            $result = $driver->cancel($request);
        } catch (UnclearResultException $e) {
            $result = CancelResult::unclear($e->result->message, $e->result->request, $e->result->response);
        } catch (Throwable $e) {
            $result = CancelResult::unclear(mb_substr('调用异常：' . $e->getMessage(), 0, 255));
        }
        $this->logger()->info('cancel', [
            'supplier' => $supplier->code,
            'attempt_no' => $attempt->attempt_no,
            'status' => $result->status->value,
            'message' => $result->message,
            'response' => $result->response === null ? null : mb_substr($result->response, 0, 2000),
        ]);

        return $result;
    }

    public function parseCallback(Supplier $supplier, ServerRequestInterface $request): CallbackResult
    {
        $this->http->forgetLastStatus();
        $result = $this->driver($supplier)->parseCallback($request, $this->driverConfig($supplier));
        // 回调后要查单确认的驱动：记下确认查单时接口通不通
        $status = $this->http->lastStatus();
        if ($status !== null) {
            $result = new CallbackResult(
                $result->verified,
                $result->reply,
                $result->attemptNo,
                $result->supplierOrderNo,
                $result->result?->withHttpStatus($status),
                $result->unconfirmed?->withHttpStatus($status),
            );
        }
        $this->logger()->info('callback', [
            'supplier' => $supplier->code,
            'verified' => $result->verified,
            'attempt_no' => $result->attemptNo,
            'supplier_order_no' => $result->supplierOrderNo,
            'status' => $result->result?->status->value,
            // 确认查单没拿到明确结果的原因（接口出错、超时、查无此单等）
            'unconfirmed' => $result->unconfirmed?->message,
            'body' => mb_substr((string) $request->getBody(), 0, 2000),
        ]);

        return $result;
    }

    /**
     * 查我们在供应商那边的余额。驱动不支持返回 supported=false；查询出错不抛异常，放在 error 里。
     * 结果（含出错）按供应商缓存 30 秒：有的上游限频（炫捷 30 秒只能查一次），列表反复打开时直接用上次的结果。
     *
     * @return array{supported: bool, balance: null|string, error: null|string}
     */
    #[Cacheable(prefix: 'supplier_balance', value: '#{supplier.id}', ttl: 30)]
    public function balance(Supplier $supplier): array
    {
        try {
            $balance = $this->driver($supplier)->balance($this->driverConfig($supplier));
            $result = ['supported' => $balance !== null, 'balance' => $balance, 'error' => null];
        } catch (Throwable $e) {
            $result = ['supported' => true, 'balance' => null, 'error' => mb_substr($e->getMessage(), 0, 255)];
        }
        $this->logger()->info('balance', ['supplier' => $supplier->code] + $result);

        return $result;
    }

    /**
     * 改了供应商的驱动或接口参数后清掉余额缓存，下次按新参数重新查。
     */
    #[CacheEvict(prefix: 'supplier_balance', value: '#{supplierId}')]
    public function forgetBalance(int $supplierId): void
    {
    }

    /**
     * 驱动是否提供查询上游商品。
     */
    public function supportsUpstreamProducts(Supplier $supplier): bool
    {
        return $this->driverRegistry->find($supplier->driver) instanceof ProvidesUpstreamProducts;
    }

    /**
     * 查上游可售商品，出错直接抛异常（只给后台建商品时用，不影响下单）。
     *
     * @return list<UpstreamProduct>
     */
    public function upstreamProducts(Supplier $supplier): array
    {
        $driver = $this->driver($supplier);
        if (! $driver instanceof ProvidesUpstreamProducts) {
            throw new RuntimeException("供应商 {$supplier->code} 的驱动不支持查询商品");
        }
        $products = $driver->upstreamProducts($this->driverConfig($supplier));
        $this->logger()->info('upstream_products', ['supplier' => $supplier->code, 'count' => count($products)]);

        return $products;
    }

    /**
     * 自动生成的回调地址：系统配置里的回调域名 + /notify/supplier/{供应商编码}；没配回调域名时返回 null。
     */
    public function notifyUrl(Supplier $supplier): ?string
    {
        $base = $this->settingService->get(self::NOTIFY_BASE_SETTING)['base_url'] ?? '';

        return is_string($base) && $base !== '' ? rtrim($base, '/') . '/notify/supplier/' . $supplier->code : null;
    }

    /**
     * 交给驱动的接口参数：存储的参数 + 自动生成的回调地址 notify_url。
     * 没配回调域名时沿用以前手填存下的 notify_url，避免上线后、填域名前回调地址为空。
     *
     * @return array<string, string>
     */
    public function driverConfig(Supplier $supplier): array
    {
        $config = $this->decryptConfig($supplier);
        $config['notify_url'] = $this->notifyUrl($supplier) ?? (string) ($config['notify_url'] ?? '');

        return $config;
    }

    /**
     * 存储的接口参数（解密后，含密钥，不要返回给前端），不含自动生成的回调地址；对接供应商用 driverConfig()。
     *
     * @return array<string, string>
     */
    public function decryptConfig(Supplier $supplier): array
    {
        if ($supplier->config === null || $supplier->config === '') {
            return [];
        }
        $config = json_decode($this->encrypter->decrypt($supplier->config), true);

        return is_array($config) ? $config : [];
    }

    private function call(string $method, Order $order, OrderAttempt $attempt): RechargeResult
    {
        [$supplier, $request] = $this->request($order, $attempt);

        $this->http->forgetLastStatus();
        try {
            $result = $this->driver($supplier)->{$method}($request);
        } catch (UnclearResultException $e) {
            // 驱动带着请求报文报的调用异常（连不上、超时等）
            $result = $e->result;
        } catch (Throwable $e) {
            $result = RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255));
        }
        // 接口通不通：最后一个 HTTP 请求的状态码，0 = 没拿到响应
        $result = $result->withHttpStatus($this->http->lastStatus());
        $this->logger()->info($method, [
            'supplier' => $supplier->code,
            'attempt_no' => $attempt->attempt_no,
            'status' => $result->status->value,
            'supplier_order_no' => $result->supplierOrderNo,
            'message' => $result->message,
            'http_status' => $result->httpStatus,
        ]);

        return $result;
    }

    /**
     * @return array{0: Supplier, 1: RechargeRequest}
     */
    private function request(Order $order, OrderAttempt $attempt): array
    {
        // 含已删除的：删除前会检查在途的单，这里兜住检查之后、选路缓存清掉之前提交的单
        $supplier = $this->supplierDao->findWithTrashed($attempt->supplier_id);
        $supplierProduct = $this->supplierProductDao->findWithTrashed($attempt->supplier_product_id);
        if ($supplier === null || $supplierProduct === null) {
            throw new RuntimeException("尝试 {$attempt->attempt_no} 的供应商或供应商商品不存在");
        }
        $request = new RechargeRequest(
            $attempt->attempt_no,
            $order->mobile,
            $order->face_value,
            $order->operator,
            $order->province,
            $supplierProduct->external_code,
            $this->driverConfig($supplier),
            $attempt->supplier_order_no,
            $attempt->cost_price === null ? null : (string) $attempt->cost_price,
            $attempt->submitted_at?->getTimestamp(),
        );

        return [$supplier, $request];
    }

    private function driver(Supplier $supplier): SupplierDriverInterface
    {
        $driver = $this->driverRegistry->find($supplier->driver);
        if ($driver === null) {
            throw new RuntimeException("供应商 {$supplier->code} 的驱动 {$supplier->driver} 没有登记");
        }

        return $driver;
    }

    private function logger(): LoggerInterface
    {
        return $this->loggerFactory->get('supplier');
    }
}
