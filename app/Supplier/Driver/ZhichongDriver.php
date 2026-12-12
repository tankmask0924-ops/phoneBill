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
use App\Supplier\ProvidesUpstreamProducts;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\UnclearResultException;
use App\Supplier\UpstreamProduct;
use DateTimeImmutable;
use DateTimeZone;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 直充接口（文档没写平台名），文档见 docs/直充接口文档.md（最后是对接方式、结果判定表和待确认事项）。
 * 只接话费：话费直充 /api/hf/order/submit、查单、余额、商品同步、订单通知；不接通用直充、卡券、验证码。
 *
 * - 全部接口表单 POST；outOrderId 传提交单号 attempt_no，uuid 传手机号，itemId 传供应商商品编码，itemFace 传面值（让上游校验，
 *   防商品配错错充），isp 按我们识别的运营商传（yd / lt / dx / gd），provinceName 传省份，callbackUrl 传自动生成的回调地址；
 * - timestamp 是北京时间 yyyyMMddHHmmssSSS；签名：非空参数加上 appSecret 按名升序拼 k=v&...（不编码），md5 小写；
 * - 结果码按文档封闭判定：00 受理；-10 / -12 / -13 / -14 / -15 / -18 没建单，判失败换下一家；
 *   -16 重复下单、-99 系统异常（文档：存疑）、文档外的码、没拿到返回转异常人工处理；
 * - 查单：文档要求下单 3 分钟后才能查（频繁查会被拉黑 IP），提交不满 3 分钟不发请求；orderStatus 2 成功、3 失败、1 处理中、
 *   4 未查询到订单（满 3 分钟才查，按文档判失败）；
 * - 订单通知：表单 POST，同一套签名验签、核对 appId，orderStatus 2 成功、3 失败，回 ok。
 */
class ZhichongDriver implements SupplierDriverInterface, ProvidesUpstreamProducts
{
    private const PATH_SUBMIT = '/api/hf/order/submit';

    private const PATH_QUERY = '/api/order/query';

    private const PATH_BALANCE = '/api/account/balance';

    private const PATH_ITEMS = '/api/item/query';

    private const CODE_OK = '00';

    /** 下单明确失败（没建单）：系统维护、参数错误 / 黑名单、请求超速、鉴权失败、订购失败、余额不足 */
    private const FAILED_CODES = ['-10', '-12', '-13', '-14', '-15', '-18'];

    private const STATUS_PROCESSING = '1';

    private const STATUS_SUCCESS = '2';

    private const STATUS_FAILED = '3';

    private const STATUS_NOT_FOUND = '4';

    /** 文档：下单 3 分钟后才能查单，返回 4 也要满 3 分钟才能判失败 */
    private const QUERY_AFTER = 180;

    /** 运营商编码 */
    private const ISP = ['cmcc' => 'yd', 'cucc' => 'lt', 'ctcc' => 'dx', 'cbn' => 'gd'];

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'zhichong';
    }

    public function name(): string
    {
        return '直充接口（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口地址', 'type' => 'text', 'required' => true, 'placeholder' => 'http://IP:端口（不含 /api）'],
            ['key' => 'app_id', 'label' => 'appId', 'type' => 'text', 'required' => true],
            ['key' => 'app_secret', 'label' => 'appSecret', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_SUBMIT, [
            'outOrderId' => $request->attemptNo,
            'uuid' => $request->mobile,
            'itemId' => $request->externalCode,
            'itemFace' => (string) $request->faceValue,
            'isp' => self::ISP[$request->operator] ?? '',
            'provinceName' => $request->province,
            'callbackUrl' => $request->config['notify_url'] ?? '',
        ], 10.0);
        $reply = $this->decode($response);
        $code = $reply['code'] ?? null;
        if ($code === self::CODE_OK) {
            return RechargeResult::processing($this->scalar($reply, 'orderId') ?? $request->supplierOrderNo, null, $sent, $response['body']);
        }
        if (in_array($code, self::FAILED_CODES, true)) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        // -16 重复下单、-99 系统异常（文档：存疑处理）、文档外的码、没拿到返回：不知道建没建单，转异常人工处理
        return RechargeResult::callFailed('下单没有拿到明确结果，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        if ($request->submittedAt !== null && time() - $request->submittedAt < self::QUERY_AFTER) {
            // 文档：下单 3 分钟后才能查，频繁查会被拉黑 IP
            return RechargeResult::processing($request->supplierOrderNo, '提交不满 3 分钟，上游不让查单，等回调');
        }
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, ['outOrderId' => $request->attemptNo]);
        $reply = $this->decode($response);
        $order = $reply !== null && $reply['code'] === self::CODE_OK && $this->scalar($reply, 'outOrderId') === $request->attemptNo ? $reply : null;
        $status = $order === null ? null : $this->scalar($order, 'orderStatus');
        if ($order !== null && $status === self::STATUS_NOT_FOUND && $request->submittedAt !== null) {
            return RechargeResult::failed('查单：上游未查询到订单（已提交满 3 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
        }
        if ($order === null || ! in_array($status, [self::STATUS_PROCESSING, self::STATUS_SUCCESS, self::STATUS_FAILED], true)) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return $this->conclude($order, $this->scalar($order, 'orderId') ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $params = $request->getParsedBody();
        if (! is_array($params) || $params === []) {
            parse_str((string) $request->getBody(), $params);
        }
        $params = array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $params);
        $given = strtolower(trim($params['sign'] ?? ''));
        $secret = $config['app_secret'] ?? '';
        if ($given === '' || $secret === '' || ! hash_equals(self::sign($params, $secret), $given)) {
            return new CallbackResult(false, 'fail');
        }
        if (($params['appId'] ?? '') !== ($config['app_id'] ?? '')) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = trim($params['outOrderId'] ?? '');
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        unset($params['sign']);
        $orderNo = $this->scalar($params, 'orderId');

        return new CallbackResult(true, 'ok', $attemptNo, $orderNo, $this->conclude($params, $orderNo, null, http_build_query($params)));
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, self::PATH_BALANCE, []);
        $reply = $this->decode($response);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_numeric($reply['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return (string) $reply['balance'];
    }

    /**
     * 商品同步：只取直充商品（itemType=0）；itemId 作编码、itemName 作名称、price 作进价、itemVal 作面值、status=1 才算上架；
     * 运营商接口不给，按商品名里的运营商名认。
     */
    public function upstreamProducts(array $config): array
    {
        [, $response] = $this->call($config, self::PATH_ITEMS, []);
        $reply = $this->decode($response);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_array($reply['data'] ?? null)) {
            throw new RuntimeException('查询商品失败：' . $this->describe($reply, $response));
        }
        $products = [];
        foreach ($reply['data'] as $item) {
            if (! is_array($item) || $this->scalar($item, 'itemId') === null || $this->scalar($item, 'itemType') !== '0') {
                continue;
            }
            $name = $this->scalar($item, 'itemName') ?? '';
            $operators = [];
            foreach (Operator::cases() as $operator) {
                if (str_contains($name, $operator->label())) {
                    $operators[] = $operator->value;
                }
            }
            $face = $this->scalar($item, 'itemVal');
            $products[] = new UpstreamProduct(
                (string) $this->scalar($item, 'itemId'),
                $name,
                is_numeric($item['price'] ?? null) ? (string) $item['price'] : null,
                is_numeric($face) && floor((float) $face) === (float) $face ? (int) $face : null,
                $operators,
                $this->scalar($item, 'status') === '1',
                $this->scalar($item, 'itemFace'),
            );
        }

        return $products;
    }

    /**
     * 文档「签名」：非空参数加上 appSecret 按名升序，= 连接、& 分隔（不做 URL 编码），md5 小写；sign 不参与。
     *
     * @param array<string, mixed> $params
     */
    public static function sign(array $params, string $secret): string
    {
        unset($params['sign']);
        $params['appSecret'] = $secret;
        $pairs = [];
        foreach ($params as $key => $value) {
            if ((is_scalar($value) || $value === null) && (string) $value !== '') {
                $pairs[(string) $key] = (string) $value;
            }
        }
        ksort($pairs, SORT_STRING);
        $parts = [];
        foreach ($pairs as $key => $value) {
            $parts[] = $key . '=' . $value;
        }

        return md5(implode('&', $parts));
    }

    /**
     * 秒级时间戳转北京时间 yyyyMMddHHmmssSSS（毫秒按当前时间取）。
     */
    public static function timestamp(float $microtime): string
    {
        $time = (new DateTimeImmutable('@' . (int) floor($microtime)))->setTimezone(new DateTimeZone('Asia/Shanghai'));

        return $time->format('YmdHis') . sprintf('%03d', (int) (($microtime - floor($microtime)) * 1000));
    }

    /**
     * 订单状态：2 成功（ext1 是流水号）、3 失败、其他处理中。
     *
     * @param array<string, mixed> $order
     */
    private function conclude(array $order, ?string $orderNo, ?string $sent, string $raw): RechargeResult
    {
        $desc = $this->scalar($order, 'orderDesc');

        return match ($this->scalar($order, 'orderStatus')) {
            self::STATUS_SUCCESS => RechargeResult::success($orderNo, ($serial = $this->scalar($order, 'ext1')) === null ? $desc : mb_substr("流水号：{$serial}", 0, 255), $sent, $raw),
            self::STATUS_FAILED => RechargeResult::failed(mb_substr('上游充值失败' . ($desc === null ? '' : "：{$desc}"), 0, 255), $orderNo, $sent, $raw),
            default => RechargeResult::processing($orderNo, null, $sent, $raw),
        };
    }

    /**
     * 带上 appId、timestamp 和签名表单 POST；空值不发。
     *
     * @param array<string, string> $config
     * @param array<string, string> $business
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $business, float $timeout = 5.0): array
    {
        $params = ['appId' => $config['app_id'] ?? ''] + array_filter($business, static fn (string $v) => $v !== '') + ['timestamp' => self::timestamp(microtime(true))];
        $sent = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->postForm($url, $params + ['sign' => self::sign($params, $config['app_secret'] ?? '')], $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 返回 JSON 且有 code 才算拿到返回；code 统一成字符串。
     *
     * @param array{status: int, body: string} $response
     * @return null|array<string, mixed>
     */
    private function decode(array $response): ?array
    {
        $body = json_decode($response['body'], true);
        if (! is_array($body) || ! is_scalar($body['code'] ?? null) || trim((string) $body['code']) === '') {
            return null;
        }
        $body['code'] = trim((string) $body['code']);

        return $body;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function scalar(array $data, string $key): ?string
    {
        return is_scalar($data[$key] ?? null) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;
    }

    /**
     * @param null|array<string, mixed> $reply
     * @param array{status: int, body: string} $response
     */
    private function describe(?array $reply, array $response): string
    {
        if ($reply === null) {
            return 'HTTP ' . $response['status'] . ' ' . mb_substr($response['body'], 0, 100);
        }

        return '[' . $reply['code'] . '] ' . (is_scalar($reply['msg'] ?? null) ? trim((string) $reply['msg']) : '');
    }
}
