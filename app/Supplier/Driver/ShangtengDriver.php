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

namespace App\Supplier\Driver;

use App\Enum\Operator;
use App\Network\HttpClient;
use App\Supplier\CallbackResult;
use App\Supplier\CancelResult;
use App\Supplier\ProvidesUpstreamProducts;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\SupportsCancel;
use App\Supplier\UnclearResultException;
use App\Supplier\UpstreamProduct;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Logger\LoggerFactory;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 商腾科技话费接口，文档见 docs/API接口.md（下单、查单、回调、余额、商品列表）。
 *
 * - external_orderno 传提交单号 attempt_no，product_id 传供应商商品编码；
 * - 签名：参数按名升序转 JSON（不转义斜杠和中文），sha1(秒级时间戳 + JSON + ApiKey)，放在 Sign / Timestamp / Userid 请求头；
 * - 回调不带签名，不能信：只取订单号，结果以主动查单为准；查单没拿到明确结果时回 fail 让上游重推；
 * - 下单返回 status 非 200 表示没建单（已和上游确认），直接失败；网络异常、HTTP 出错、返回无法解析（没有拿到返回值）
 *   按接口异常处理，订单立即转异常人工处理（2026-10-15 定）；
 * - 文档没说查不到订单时返回什么，所以查单只认明确状态，其余一律处理中，到时转异常人工处理。
 * - 撤单 /api/Order/close 按提交单号取消，status=200 算受理，结果仍以查单为准；
 */
class ShangtengDriver implements SupplierDriverInterface, ProvidesUpstreamProducts, SupportsCancel
{
    /** 上游 isp：1 移动、2 联通、3 电信，4 虚拟不对应我们的运营商 */
    private const OPERATORS = [1 => Operator::Cmcc, 2 => Operator::Cucc, 3 => Operator::Ctcc];

    /** 商品列表每页条数和最多翻几页，防止上游分页信息异常时死循环 */
    private const PRODUCT_PAGE_SIZE = 100;

    private const PRODUCT_MAX_PAGES = 50;

    private const STATUS_OK = 200;

    /** 下单时传了会让上游校验面值的取值，其他面值不传 */
    private const CHECKED_FACE_VALUES = [50, 100, 200, 300, 500];

    #[Inject]
    protected HttpClient $http;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    public function code(): string
    {
        return 'shangteng';
    }

    public function name(): string
    {
        return '商腾科技 API（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口地址', 'type' => 'text', 'required' => true, 'placeholder' => 'https://上游域名'],
            ['key' => 'user_id', 'label' => '用户ID（Userid）', 'type' => 'text', 'required' => true],
            ['key' => 'api_key', 'label' => 'ApiKey', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $business = [
            'external_orderno' => $request->attemptNo,
            'product_id' => $request->externalCode,
            'recharge_account' => $request->mobile,
            'notify_url' => $request->config['notify_url'] ?? '',
        ];
        if (in_array($request->faceValue, self::CHECKED_FACE_VALUES, true)) {
            $business['face_value'] = (string) $request->faceValue;
        }
        // 下单耗时记到 supplier 日志（shangteng_create），排查上游慢用；不记 ApiKey
        $context = ['attempt_no' => $request->attemptNo, 'url' => rtrim($request->config['api_url'] ?? '', '/') . '/api/Order/create', 'userid' => $request->config['user_id'] ?? ''];
        $start = microtime(true);
        try {
            [$sent, $response] = $this->call($request->config, '/api/Order/create', $business, 10.0);
        } catch (Throwable $e) {
            $this->loggerFactory->get('supplier')->error('shangteng_create', $context + ['ms' => self::elapsedMs($start), 'error' => $e->getMessage()]);

            throw $e;
        }
        $this->loggerFactory->get('supplier')->info('shangteng_create', $context + [
            'ms' => self::elapsedMs($start),
            'request' => $sent,
            'http_status' => $response['status'],
            'response' => mb_substr($response['body'], 0, 2000),
        ]);
        $body = $this->decode($response['body']);
        if ($body === null) {
            // HTTP 5xx 页面、返回乱码：没有拿到返回值，不知道建没建单，转异常人工处理
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($body, $response), $sent, $response['body']);
        }
        if ($body['status'] !== self::STATUS_OK) {
            return RechargeResult::failed('上游拒单：' . $this->describe($body, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        return RechargeResult::processing($request->supplierOrderNo, null, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        return $this->queryOrder($request->config, $request->attemptNo, $request->supplierOrderNo);
    }

    /**
     * 撤单：/api/Order/close 按提交单号取消，status=200 算受理（撤没撤成仍以查单为准）。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        [$sent, $response] = $this->call($request->config, '/api/Order/close', ['external_orderno' => $request->attemptNo]);
        $body = $this->decode($response['body']);
        if ($body === null) {
            return CancelResult::unclear('撤单没拿到上游明确答复：' . $this->describe($body, $response), $sent, $response['body']);
        }

        return $body['status'] === self::STATUS_OK
            ? CancelResult::accepted($this->describe($body, $response), $sent, $response['body'])
            : CancelResult::rejected($this->describe($body, $response), $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $raw = (string) $request->getBody();
        $params = json_decode($raw, true);
        if (! is_array($params)) {
            $params = $request->getParsedBody();
        }
        $attemptNo = is_array($params) && is_scalar($params['external_orderno'] ?? null) ? (string) $params['external_orderno'] : '';
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        try {
            $result = $this->queryOrder($config, $attemptNo, null, true);
        } catch (UnclearResultException $e) {
            // 查单出错或没拿到明确结果就不应答 ok，让上游重推；带上原因和报文，记到提交上并稍后重新确认，定时查单也会继续
            return new CallbackResult(false, 'fail', $attemptNo, null, null, $e->result);
        } catch (Throwable $e) {
            return new CallbackResult(false, 'fail', $attemptNo, null, null, RechargeResult::processing(null, mb_substr('调用异常：' . $e->getMessage(), 0, 255)));
        }

        return new CallbackResult(true, 'ok', $attemptNo, $result->supplierOrderNo, $result);
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, '/api/User/balance', []);
        $body = $this->decode($response['body']);
        if ($body === null || $body['status'] !== self::STATUS_OK || ! is_scalar($body['data']['phone_balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . mb_substr($response['body'], 0, 200));
        }

        return (string) $body['data']['phone_balance'];
    }

    /**
     * 商品列表是分页的，逐页取完。上架且开启了 API 充值的才算在售。
     */
    public function upstreamProducts(array $config): array
    {
        $products = [];
        for ($page = 1; $page <= self::PRODUCT_MAX_PAGES; ++$page) {
            [, $response] = $this->call($config, '/api/Product/index', ['limit' => (string) self::PRODUCT_PAGE_SIZE, 'page' => (string) $page]);
            $body = $this->decode($response['body']);
            if ($body === null || $body['status'] !== self::STATUS_OK) {
                throw new RuntimeException('查询商品失败：' . $this->describe($body, $response));
            }
            [$items, $lastPage] = $this->productPage($body['data'] ?? null);
            foreach ($items as $item) {
                if (is_array($item) && is_scalar($item['id'] ?? null)) {
                    $products[] = $this->toUpstreamProduct($item);
                }
            }
            if ($items === [] || $page >= $lastPage) {
                break;
            }
        }

        return $products;
    }

    /**
     * 按上游文档「签名生成」计算签名，返回实际发送的请求体和 Sign。
     *
     * @param array<string, string> $params
     * @return array{0: string, 1: string}
     */
    public static function sign(array $params, string $timestamp, string $apiKey): array
    {
        if ($params === []) {
            $json = '{}';
        } else {
            ksort($params, SORT_STRING);
            $json = (string) json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return [$json, sha1($timestamp . $json . $apiKey)];
    }

    /**
     * 查单并转成结果。只有上游返回了这笔单（单号对得上）且状态明确时才算成功 / 失败，其余都是处理中。
     *
     * @param array<string, string> $config
     * @param bool $throwIfUnclear 没拿到明确结果时抛异常而不是返回处理中（回调用，好让上游重推）
     */
    private function queryOrder(array $config, string $attemptNo, ?string $supplierOrderNo, bool $throwIfUnclear = false): RechargeResult
    {
        [$sent, $response] = $this->call($config, '/api/Order/query', ['external_orderno' => $attemptNo]);
        $body = $this->decode($response['body']);
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $matched = is_scalar($data['external_orderno'] ?? null) && (string) $data['external_orderno'] === $attemptNo;
        if ($body === null || $body['status'] !== self::STATUS_OK || ! $matched || ! is_numeric($data['status'] ?? null)) {
            $result = RechargeResult::processing($supplierOrderNo, '查单未拿到明确结果：' . $this->describe($body, $response), $sent, $response['body']);
            if ($throwIfUnclear) {
                throw new UnclearResultException($result);
            }

            return $result;
        }
        $orderNo = is_scalar($data['orderno'] ?? null) && $data['orderno'] !== '' ? (string) $data['orderno'] : $supplierOrderNo;
        $reason = is_scalar($data['msg'] ?? null) ? trim((string) $data['msg']) : '';

        // 查单和回调的状态码含义不完全一样（3 在查单里是已失败、在回调里是取消），3 / 4 / 5 都是终态失败
        return match ((int) $data['status']) {
            2 => RechargeResult::success($orderNo, null, $sent, $response['body']),
            3 => RechargeResult::failed($reason === '' ? '上游已失败或取消' : $reason, $orderNo, $sent, $response['body']),
            4 => RechargeResult::failed('上游已退款', $orderNo, $sent, $response['body']),
            5 => RechargeResult::failed($reason === '' ? '上游充值失败' : $reason, $orderNo, $sent, $response['body']),
            default => RechargeResult::processing($orderNo, null, $sent, $response['body']),
        };
    }

    /**
     * 文档示例里分页对象外面又包了一层数组，两种都认；没有分页信息时当只有一页。
     *
     * @return array{0: list<mixed>, 1: int} 本页商品、总页数
     */
    private function productPage(mixed $data): array
    {
        if (is_array($data) && array_is_list($data) && is_array($data[0] ?? null) && array_key_exists('data', $data[0])) {
            $data = $data[0];
        }
        if (is_array($data) && array_key_exists('data', $data)) {
            $items = is_array($data['data']) ? array_values($data['data']) : [];

            return [$items, is_numeric($data['last_page'] ?? null) ? (int) $data['last_page'] : 1];
        }

        return [is_array($data) ? array_values($data) : [], 1];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function toUpstreamProduct(array $item): UpstreamProduct
    {
        $operator = is_numeric($item['isp'] ?? null) ? (self::OPERATORS[(int) $item['isp']] ?? null) : null;
        $apiOpen = ! is_numeric($item['api_open'] ?? null) || (int) $item['api_open'] === 1;
        $note = array_filter([
            $apiOpen ? null : '未开启API充值',
            is_scalar($item['success_rate'] ?? null) && $item['success_rate'] !== '' ? "成功率 {$item['success_rate']}" : null,
            is_scalar($item['time_cost'] ?? null) && $item['time_cost'] !== '' ? "平均耗时 {$item['time_cost']}" : null,
        ]);

        return new UpstreamProduct(
            (string) $item['id'],
            is_scalar($item['name'] ?? null) ? (string) $item['name'] : '',
            is_scalar($item['price'] ?? null) ? (string) $item['price'] : null,
            null,
            $operator === null ? [] : [$operator->value],
            $apiOpen && is_numeric($item['status'] ?? null) && (int) $item['status'] === 1,
            $note === [] ? null : implode(' · ', $note),
        );
    }

    /**
     * 带签名请求头发 JSON 请求。
     *
     * @param array<string, string> $config
     * @param array<string, string> $params
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的请求体、响应
     */
    private function call(array $config, string $path, array $params, float $timeout = 5.0): array
    {
        $timestamp = (string) time();
        [$json, $sign] = self::sign($params, $timestamp, $config['api_key'] ?? '');
        try {
            $response = $this->http->postRaw(rtrim($config['api_url'] ?? '', '/') . $path, $json, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Sign' => $sign,
                'Timestamp' => $timestamp,
                'Userid' => $config['user_id'] ?? '',
            ], $timeout);
        } catch (Throwable $e) {
            // 连不上、超时：带上发出的请求报文，提交 / 查单记录里能看到
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $json), $e);
        }

        return [$json, $response];
    }

    private static function elapsedMs(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }

    /**
     * @return null|array{status: int, msg?: mixed, data?: mixed}
     */
    private function decode(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (! is_array($body) || ! is_numeric($body['status'] ?? null)) {
            return null;
        }
        $body['status'] = (int) $body['status'];

        return $body;
    }

    /**
     * @param null|array{status: int, msg?: mixed} $body
     * @param array{status: int, body: string} $response
     */
    private function describe(?array $body, array $response): string
    {
        if ($body === null) {
            return 'HTTP ' . $response['status'] . ' ' . mb_substr($response['body'], 0, 100);
        }

        return '[' . $body['status'] . '] ' . (is_scalar($body['msg'] ?? null) ? (string) $body['msg'] : '');
    }
}
