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
use App\Supplier\CancelResult;
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\SupportsCancel;
use App\Supplier\UnclearResultException;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * LZPAY 话单接口，文档见 docs/LZPAY-TOPUP-API.md（最后是对接方式、结果判定表和待确认事项）。下单、查单、订单关闭（撤单）、回调；
 * 上游没有余额和商品列表接口。
 *
 * - 全部接口 POST JSON；orderId 传提交单号 attempt_no，tel 传手机号，product 传供应商商品编码（充值产品），price 传面值，
 *   timeout 传后台配的超时秒数（要符合充值产品要求），notify 传自动生成的回调地址，time 传 13 位毫秒时间戳；
 *   telname / carrier / province 选填不传；
 * - 签名：各接口按文档规定的字段顺序直接拼接值，末尾拼商户秘钥，md5 小写；
 * - 下单 code=0（success=true）受理，data 是平台订单号；其他 code 判失败换下一家，但提示「重复 / 已存在」按处理中；
 *   HTTP 不是 200、没拿到返回转异常人工处理；文档的返回示例是 Python 写法（单引号、True / False），也认；
 * - 查单 error=0 看 offer_status：2 已完成成功（已支付金额小于订单金额的部分到账留给人工）、3 已退回失败（已经成功的转异常人工处理）、
 *   0 / 1 处理中；其他 error 只记录；
 * - 回调 POST JSON，验签、核对 account：status=2 且 arrival=2 成功；arrival=3 已退款、status=3 充值失败判失败（已经成功的转异常人工处理）；
 *   其他（待充值、充值中、冻结中、待到账）处理中；回 success；
 * - 订单关闭 revoke：code=0 受理（结果以查单 / 回调为准），其他是拒绝，没拿到返回拿不准。
 */
class LzpayDriver implements SupplierDriverInterface, SupportsCancel
{
    private const PATH_UPLOAD = '/api/public/mobile_topup_offer/upload';

    private const PATH_QUERY = '/api/public/mobile_topup_offer/query';

    private const PATH_REVOKE = '/api/public/mobile_topup_offer/revoke';

    /** 下单失败但提示这些时，上游已有这笔单，不能判失败 */
    private const DUPLICATE_HINTS = ['重复', '已存在'];

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'lzpay';
    }

    public function name(): string
    {
        return 'LZPAY（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口地址', 'type' => 'text', 'required' => true, 'placeholder' => 'https://上游地址（不含 /api/public）'],
            ['key' => 'account', 'label' => '商户号（account）', 'type' => 'text', 'required' => true],
            ['key' => 'secret', 'label' => '商户秘钥', 'type' => 'secret', 'required' => true],
            ['key' => 'timeout', 'label' => '超时时间（秒）', 'type' => 'text', 'required' => true, 'placeholder' => '要符合充值产品要求，如 864000'],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $timeout = trim($request->config['timeout'] ?? '');
        if (preg_match('/^[1-9]\d{0,8}$/', $timeout) !== 1) {
            return RechargeResult::failed('没有配置超时时间：在供应商接口参数里填超时秒数');
        }
        $params = [
            'account' => $request->config['account'] ?? '',
            'orderId' => $request->attemptNo,
            'tel' => $request->mobile,
            'product' => $request->externalCode,
            'price' => $request->faceValue,
            'timeout' => $timeout,
            'notify' => $request->config['notify_url'] ?? '',
            'time' => (string) (int) floor(microtime(true) * 1000),
        ];
        $params['sign'] = self::sign([$params['account'], $params['orderId'], $params['tel'], $params['product'], $params['price'], $params['timeout'], $params['notify'], $params['time']], $request->config['secret'] ?? '');
        [$sent, $response] = $this->call($request->config, self::PATH_UPLOAD, $params, 10.0);
        $reply = $response['status'] === 200 ? self::decode($response['body']) : null;
        if ($reply === null || ! is_scalar($reply['code'] ?? null)) {
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ((string) $reply['code'] === '0' && ($reply['success'] ?? true) !== false) {
            $orderNo = is_scalar($reply['data'] ?? null) && trim((string) $reply['data']) !== '' ? trim((string) $reply['data']) : $request->supplierOrderNo;

            return RechargeResult::processing($orderNo, null, $sent, $response['body']);
        }
        $message = $this->describe($reply, $response);
        foreach (self::DUPLICATE_HINTS as $hint) {
            if (str_contains($message, $hint)) {
                return RechargeResult::processing($request->supplierOrderNo, '上游提示订单重复（之前已提交过），等查单 / 回调：' . $message, $sent, $response['body']);
            }
        }

        return RechargeResult::failed('上游拒单：' . $message, $request->supplierOrderNo, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        $account = $request->config['account'] ?? '';
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, [
            'account' => $account,
            'orderId' => $request->attemptNo,
            'sign' => self::sign([$account, $request->attemptNo], $request->config['secret'] ?? ''),
        ]);
        $reply = $response['status'] === 200 ? self::decode($response['body']) : null;
        $status = $reply !== null && (string) ($reply['error'] ?? '') === '0' && is_scalar($reply['offer_status'] ?? null) ? (string) $reply['offer_status'] : null;
        $raw = $response['body'];

        switch ($status) {
            case '2':
                $paid = $reply['paid_amount'] ?? null;
                $amount = $reply['amount'] ?? null;
                if (is_numeric($paid) && is_numeric($amount) && bccomp((string) $paid, '0', 2) > 0 && bccomp((string) $paid, (string) $amount, 2) < 0) {
                    return RechargeResult::processing($request->supplierOrderNo, "上游已完成但只到账 {$paid} / {$amount}，需要人工核对后处理", $sent, $raw);
                }

                return RechargeResult::success($request->supplierOrderNo, null, $sent, $raw);
            case '3':
                // 已退回：订单已经成功的不退款，转异常人工处理
                return RechargeResult::failed('上游话单已退回', $request->supplierOrderNo, $sent, $raw)->asAbnormalIfSucceeded();
            case '0':
            case '1':
                return RechargeResult::processing($request->supplierOrderNo, null, $sent, $raw);
            default:
                return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $raw);
        }
    }

    /**
     * 订单关闭：code=0 受理（结果以查单 / 回调为准），其他是拒绝，没拿到返回拿不准。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        $account = $request->config['account'] ?? '';
        [$sent, $response] = $this->call($request->config, self::PATH_REVOKE, [
            'account' => $account,
            'orderId' => $request->attemptNo,
            'sign' => self::sign([$account, $request->attemptNo], $request->config['secret'] ?? ''),
        ]);
        $reply = self::decode($response['body']);
        if ($reply === null || ! is_scalar($reply['code'] ?? null) || $response['status'] >= 500) {
            return CancelResult::unclear('撤单没拿到上游明确答复：' . $this->describe($reply, $response), $sent, $response['body']);
        }

        return (string) $reply['code'] === '0' && ($reply['success'] ?? true) !== false
            ? CancelResult::accepted($this->describe($reply, $response), $sent, $response['body'])
            : CancelResult::rejected($this->describe($reply, $response), $sent, $response['body']);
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
        $params = array_map(static fn ($v) => is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) : '', $params);
        $secret = $config['secret'] ?? '';
        $given = strtolower(trim($params['sign'] ?? ''));
        $fields = ['account', 'orderId', 'ptOrderNum', 'tel', 'product', 'price', 'status', 'arrival', 'time'];
        $expected = self::sign(array_map(static fn (string $f) => $params[$f] ?? '', $fields), $secret);
        if ($given === '' || $secret === '' || ! hash_equals($expected, $given)) {
            return new CallbackResult(false, 'fail');
        }
        if (($params['account'] ?? '') !== ($config['account'] ?? '')) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = trim($params['orderId'] ?? '');
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        $orderNo = trim($params['ptOrderNum'] ?? '') === '' ? null : trim($params['ptOrderNum']);
        $status = $params['status'] ?? '';
        $arrival = $params['arrival'] ?? '';
        if ($status === '2' && $arrival === '2') {
            $serial = trim(($params['official_no'] ?? '') !== '' ? $params['official_no'] : ($params['offOrderNum'] ?? ''));
            $result = RechargeResult::success($orderNo, $serial === '' ? null : mb_substr("官方流水号：{$serial}", 0, 255), null, $raw);
        } elseif ($arrival === '3' || $status === '3') {
            // 已退款 / 充值失败：订单已经成功的不退款，转异常人工处理
            $result = RechargeResult::failed($arrival === '3' ? '上游已退款' : '上游充值失败', $orderNo, null, $raw)->asAbnormalIfSucceeded();
        } else {
            $result = RechargeResult::processing($orderNo, null, null, $raw);
        }

        return new CallbackResult(true, 'success', $attemptNo, $orderNo, $result);
    }

    public function balance(array $config): ?string
    {
        // 上游没有余额接口
        return null;
    }

    /**
     * 文档的签名：按规定字段顺序直接拼接值，末尾拼商户秘钥，md5 小写。
     *
     * @param list<int|string> $values
     */
    public static function sign(array $values, string $secret): string
    {
        return md5(implode('', array_map('strval', $values)) . $secret);
    }

    /**
     * 解析返回：标准 JSON；文档示例是 Python 写法（单引号、True / False / None），解析不了时按这个转一下再试。
     *
     * @return null|array<string, mixed>
     */
    public static function decode(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (is_array($body)) {
            return $body;
        }
        $converted = preg_replace(['/\bTrue\b/', '/\bFalse\b/', '/\bNone\b/'], ['true', 'false', 'null'], str_replace("'", '"', $raw));
        $body = json_decode((string) $converted, true);

        return is_array($body) ? $body : null;
    }

    /**
     * 回调里 price 等可能是 JSON 数字，json_decode 会把 100.50 变成 100.5 导致验签对不上，先把顶层数字原样转成字符串再解析。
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
     * POST JSON。
     *
     * @param array<string, string> $config
     * @param array<string, int|string> $params 含 sign
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $params, float $timeout = 5.0): array
    {
        $logged = $params;
        unset($logged['sign']);
        $sent = (string) json_encode($logged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->postJson($url, $params, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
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
        $code = $reply['code'] ?? $reply['error'] ?? '';
        $message = $reply['message'] ?? $reply['msg'] ?? '';

        return '[' . (is_scalar($code) ? (is_bool($code) ? ($code ? 'true' : 'false') : (string) $code) : '') . '] ' . (is_scalar($message) ? trim((string) $message) : '');
    }
}
