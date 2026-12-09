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

use App\Network\HttpClient;
use App\Supplier\CallbackResult;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * 皮口袋话费接口，文档见 docs/皮口袋.md（产品编码下单、任意充、查单、余额、回调，最后是对接方式和待确认事项），
 * 上游完整文档 docs/皮口袋虚拟商品分销平台接口文档.md。
 *
 * - 两种下单方式，供应商接口参数「接入方式」里选，默认产品编码下单：
 *   - 产品编码下单 /api/order/phone-by-product：product_no 传供应商商品编码，num 固定 1；
 *   - 话费任意充 /api/order/phone-any：amount 传面值，isp_name 传运营商（移动 / 联通 / 电信，其他不传由上游自己判断），
 *     charge_mode 按接口参数传快充 / 慢充（不参与签名），供应商商品编码不用；
 * - merchant_order_no 传提交单号 attempt_no，equity_number 传手机号；
 * - 全部接口 POST JSON；签名：除 sign 外参数按名 ASCII 升序拼 键值键值...（无分隔符，空值也参与），末尾拼密钥，md5 小写；
 * - 下单只有 code=1000 算受理；上游有返回、code 是别的（含 1003 订单号重复、1007 系统繁忙、文档外的码）一律判失败换下一家；
 *   网络异常、HTTP 出错、返回无法解析（没有拿到返回值）按接口异常处理，订单立即转异常人工处理（2026-10-15 定）；
 * - 查单 2001 查不到订单只记录，订单状态不动（下单受理了就以下单为准，2026-10-15 定）；
 * - 响应里的 sign 怎么算（data 是嵌套对象）文档没说，不验。
 *
 * 天津惠省（HuishengDriver）是同一套平台，继承这个类，多一种面值下单（/api/order/phone），见 modes()。
 */
class PikoudaiDriver implements SupplierDriverInterface
{
    /** 接入方式：产品编码下单（不配或配了不支持的方式也走它） */
    protected const MODE_PRODUCT = 'product';

    /** 接入方式：话费任意充 */
    protected const MODE_ANY = 'any';

    /** 接入方式：面值下单（皮口袋文档里没有，天津惠省用） */
    protected const MODE_FACE = 'face';

    private const PATHS = [
        self::MODE_PRODUCT => '/api/order/phone-by-product',
        self::MODE_ANY => '/api/order/phone-any',
        self::MODE_FACE => '/api/order/phone',
    ];

    /** 任意充 / 面值下单的 isp_name 只能传这三个，别的运营商不传，由上游自己判断 */
    private const ISP_NAMES = [
        'cmcc' => '移动',
        'cucc' => '联通',
        'ctcc' => '电信',
    ];

    private const CHARGE_MODES = ['快充', '慢充'];

    private const PATH_QUERY = '/api/order/getorder';

    private const PATH_BALANCE = '/api/merchant/balance';

    private const CODE_OK = '1000';

    /** 查单时查不到订单：只记录，订单状态不动 */
    private const CODE_NOT_FOUND = '2001';

    /** 下单错误码的文档说明：上游没给描述时用；除了 1000 都按失败处理 */
    private const REJECT_CODES = [
        '1003' => '订单号重复',
        '1007' => '系统繁忙',
        '1001' => '验签失败',
        '1002' => 'IP不正确',
        '1004' => '额度不足',
        '1005' => '价格配置不正确',
        '1006' => '匹配参数值不能为空',
        '1008' => '商户号不存在',
        '1011' => '禁止进单',
        '1012' => '产品Key不正确',
    ];

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'pikoudai';
    }

    public function name(): string
    {
        return '皮口袋 API（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口域名', 'type' => 'text', 'required' => true, 'placeholder' => 'https://上游域名'],
            ['key' => 'merchant_no', 'label' => '商户编号（merchant_no）', 'type' => 'text', 'required' => true],
            ['key' => 'secret', 'label' => '密钥', 'type' => 'secret', 'required' => true],
            ['key' => 'mode', 'label' => '接入方式', 'type' => 'select', 'required' => false, 'options' => array_map(
                static fn (string $value, string $label) => ['value' => $value, 'label' => $label],
                array_keys($this->modes()),
                $this->modes(),
            )],
            ['key' => 'charge_mode', 'label' => '快慢充（产品编码下单不传）', 'type' => 'select', 'required' => false, 'options' => [
                ['value' => 'none', 'label' => '不传'],
                ['value' => '快充', 'label' => '快充'],
                ['value' => '慢充', 'label' => '慢充'],
            ]],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $mode = $request->config['mode'] ?? '';
        if (! isset($this->modes()[$mode])) {
            $mode = self::MODE_PRODUCT;
        }
        $business = ['merchant_order_no' => $request->attemptNo];
        $unsigned = [];
        if ($mode === self::MODE_PRODUCT) {
            $business += ['product_no' => $request->externalCode, 'num' => 1];
        } else {
            $business += $mode === self::MODE_ANY ? ['amount' => $request->faceValue] : ['face_value' => $request->faceValue, 'num' => 1];
            if (isset(self::ISP_NAMES[$request->operator])) {
                $business['isp_name'] = self::ISP_NAMES[$request->operator];
            }
            $chargeMode = $request->config['charge_mode'] ?? '';
            // charge_mode 不参与签名
            $unsigned = in_array($chargeMode, self::CHARGE_MODES, true) ? ['charge_mode' => $chargeMode] : [];
        }
        $business += ['equity_number' => $request->mobile, 'notify_url' => $request->config['notify_url'] ?? ''];
        [$sent, $response] = $this->call($request->config, self::PATHS[$mode], $business, 10.0, $unsigned);
        $body = $this->decode($response['body']);
        if ($body === null) {
            // HTTP 出错、返回无法解析：没有拿到返回值，不知道建没建单，转异常人工处理
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($body, $response), $sent, $response['body']);
        }
        if ($body['code'] !== self::CODE_OK) {
            return RechargeResult::failed('上游拒单：' . $this->describe($body, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        return RechargeResult::processing($this->orderNo($body['data'] ?? null) ?? $request->supplierOrderNo, null, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, ['merchant_order_no' => $request->attemptNo]);
        $body = $this->decode($response['body']);
        if ($body !== null && $body['code'] === self::CODE_NOT_FOUND) {
            return RechargeResult::processing($request->supplierOrderNo, '查单：上游查不到这笔订单，只记录：' . $this->describe($body, $response), $sent, $response['body'])->asNotFound();
        }
        $data = $body !== null && $body['code'] === self::CODE_OK && is_array($body['data'] ?? null) ? $body['data'] : null;
        if ($data === null || ! is_string($data['orderStatus'] ?? null) || ! $this->sameOrder($data, $request->attemptNo)) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($body, $response), $sent, $response['body']);
        }

        return $this->statusResult($data['orderStatus'], $this->orderNo($data) ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $raw = (string) $request->getBody();
        $params = self::decodeKeepingNumbers($raw);
        if ($params === null) {
            $params = $request->getParsedBody();
        }
        if (! is_array($params)) {
            return new CallbackResult(false, 'fail');
        }
        $params = array_map(static fn ($v) => self::stringify($v), $params);
        $attemptNo = $params['MerchantOrderNo'] ?? '';
        $given = strtolower($params['Sign'] ?? '');
        $secret = $config['secret'] ?? '';
        unset($params['Sign']);
        if ($attemptNo === '' || $given === '' || $secret === '' || ! hash_equals(self::sign($params, $secret), $given)) {
            return new CallbackResult(false, 'fail');
        }
        if (($params['MerchantNo'] ?? '') !== ($config['merchant_no'] ?? '')) {
            return new CallbackResult(false, 'fail');
        }

        return new CallbackResult(true, 'success', $attemptNo, null, $this->statusResult($params['Status'] ?? '', null, null, $raw));
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, self::PATH_BALANCE, ['timestamp' => (string) (int) (microtime(true) * 1000)]);
        $body = $this->decode($response['body']);
        if ($body === null || $body['code'] !== self::CODE_OK || ! is_scalar($body['data']['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . mb_substr($response['body'], 0, 200));
        }

        return (string) $body['data']['balance'];
    }

    /**
     * 按上游文档「签名算法」计算签名，请求签名和回调验签共用：去掉 sign，按名 ASCII 升序，
     * 键和值直接首尾相连（空值也参与），末尾拼密钥，md5 小写。
     *
     * @param array<string, mixed> $params
     */
    public static function sign(array $params, string $secret): string
    {
        unset($params['sign']);
        ksort($params, SORT_STRING);
        $plain = '';
        foreach ($params as $key => $value) {
            $plain .= $key . self::stringify($value);
        }

        return md5($plain . $secret);
    }

    /**
     * 支持的接入方式：值 => 后台下拉框显示的说明。
     *
     * @return array<string, string>
     */
    protected function modes(): array
    {
        return [
            self::MODE_PRODUCT => '产品编码下单（默认，商品编码填上游产品编码）',
            self::MODE_ANY => '话费任意充（按面值下单，商品编码不用）',
        ];
    }

    /**
     * 回调里的 Payment 可能是 JSON 数字，json_decode 会把 48.50 变成 48.5 导致验签对不上，
     * 先把顶层的数字值原样转成字符串再解析。
     *
     * @return null|array<string, mixed>
     */
    private static function decodeKeepingNumbers(string $raw): ?array
    {
        $quoted = preg_replace('/("[A-Za-z0-9_]+"\s*:\s*)(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(\s*[,}])/', '$1"$2"$3', $raw);
        $params = json_decode($quoted ?? $raw, true);

        return is_array($params) ? $params : null;
    }

    /**
     * 查单和回调的状态：Success 成功、Failure 失败，其他（Processing 等）都是处理中。
     */
    private function statusResult(string $status, ?string $supplierOrderNo, ?string $request, string $raw): RechargeResult
    {
        return match ($status) {
            'Success' => RechargeResult::success($supplierOrderNo, null, $request, $raw),
            'Failure' => RechargeResult::failed('上游充值失败', $supplierOrderNo, $request, $raw),
            default => RechargeResult::processing($supplierOrderNo, null, $request, $raw),
        };
    }

    /**
     * 上游带回了商户订单号时必须是这一笔。
     *
     * @param array<string, mixed> $data
     */
    private function sameOrder(array $data, string $attemptNo): bool
    {
        return ! is_scalar($data['merchantOrderNo'] ?? null) || (string) $data['merchantOrderNo'] === '' || (string) $data['merchantOrderNo'] === $attemptNo;
    }

    private function orderNo(mixed $data): ?string
    {
        return is_array($data) && is_scalar($data['orderNo'] ?? null) && (string) $data['orderNo'] !== '' ? (string) $data['orderNo'] : null;
    }

    /**
     * 带上 merchant_no 和签名发 JSON 请求；$unsigned 里的参数照发，但不参与签名。
     *
     * @param array<string, string> $config
     * @param array<string, int|string> $business
     * @param array<string, string> $unsigned
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     */
    private function call(array $config, string $path, array $business, float $timeout = 5.0, array $unsigned = []): array
    {
        $signed = $business + ['merchant_no' => $config['merchant_no'] ?? ''];
        $params = $signed + $unsigned;
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        $response = $this->http->postJson($url, $params + ['sign' => self::sign($signed, $config['secret'] ?? '')], $timeout);

        return [(string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $response];
    }

    /**
     * code 统一转成字符串（文档示例里是数字）。
     *
     * @return null|array<string, mixed>
     */
    private function decode(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (! is_array($body) || ! is_scalar($body['code'] ?? null)) {
            return null;
        }
        $body['code'] = (string) $body['code'];

        return $body;
    }

    /**
     * @param null|array<string, mixed> $body
     * @param array{status: int, body: string} $response
     */
    private function describe(?array $body, array $response): string
    {
        if ($body === null) {
            return 'HTTP ' . $response['status'] . ' ' . mb_substr($response['body'], 0, 100);
        }

        $message = is_scalar($body['message'] ?? null) ? trim((string) $body['message']) : '';

        return '[' . $body['code'] . '] ' . ($message === '' ? self::REJECT_CODES[$body['code']] ?? '' : $message);
    }

    private static function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return $value === null ? '' : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
