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
use App\Supplier\RechargeRequest;
use App\Supplier\RechargeResult;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\UnclearResultException;
use DateTimeImmutable;
use DateTimeZone;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 增值业务接口 V2.3，文档见 docs/增值业务接入指引文档V2.3.md（最后是对接方式、结果判定表和待确认事项）。只接话费：下单、查单、余额、回调；
 * 上游没有商品列表接口。
 *
 * - 全部接口表单 POST，szFormat=json；szOrderId 传提交单号 attempt_no，szPhoneNum 传手机号，nMoney 传面值，nSortType 按运营商
 *   （1 移动 2 联通 3 电信），nProductClass / nProductType 固定 1，szTimeStamp 传当前北京时间，szNotifyUrl 传自动生成的回调地址；
 *   供应商商品编码填上游的产品编码 szProductId（常规话费不传，商品编码填 0 或 -）；
 * - 签名：按文档给的**固定顺序**拼 k=v&...，末尾拼 &szKey=密钥，md5 小写（不是按名排序）；回调同样按固定顺序验签，szRtnMsg 不参与；
 * - 下单 nRtn：0 受理；3003 订单号重复按处理中（文档：等待回调或查询结果）；1000～2030 的明确失败判失败换下一家；
 *   其他 nRtn、网络异常、返回无法解析转异常人工处理（文档：未确认，人工核实或查询确认）；
 * - 查单 nRtn：5012 成功，5013 失败，5011 充值中；5005 订单不存在：提交满 10 分钟判失败（文档），不满只记录；5002 查询频繁和其他只记录；
 * - 回调 nFlag：2 成功，3 失败，其他不处理订单；验签通过回 ok。
 */
class ZengzhiDriver implements SupplierDriverInterface
{
    private const PATH_SUBMIT = '/plat/api/hf/submitorder';

    private const PATH_QUERY = '/plat/api/queryorder';

    private const PATH_BALANCE = '/plat/api/querybalance';

    private const SUBMIT_OK = '0';

    /** 下单：订单号重复，上游已有这笔单 */
    private const SUBMIT_DUPLICATE = '3003';

    /** 下单明确失败（没建单）的 nRtn */
    private const SUBMIT_FAILED = ['1000', '1001', '1003', '1004', '2001', '2002', '2003', '2020', '2021', '1006', '2030'];

    private const QUERY_SUCCESS = '5012';

    private const QUERY_FAILED = '5013';

    private const QUERY_PROCESSING = '5011';

    private const QUERY_NOT_FOUND = '5005';

    private const BALANCE_OK = '0';

    /** 运营商编码 */
    private const SORT_TYPES = ['cmcc' => '1', 'cucc' => '2', 'ctcc' => '3'];

    /** 查不到订单时，提交满多少秒才判失败（文档：提交订单 10 分钟后查询返回订单不存在可补充或失败） */
    private const NOT_FOUND_FAIL_AFTER = 600;

    /** 下单签名的参数顺序（文档「加密参数（固定）」） */
    private const SUBMIT_SIGN_ORDER = ['szAgentId', 'szOrderId', 'szPhoneNum', 'nMoney', 'nSortType', 'nProductClass', 'nProductType', 'szTimeStamp'];

    /** 回调签名的参数顺序 */
    private const CALLBACK_SIGN_ORDER = ['szAgentId', 'szOrderId', 'szPhoneNum', 'nDemo', 'fSalePrice', 'nFlag'];

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'zengzhi';
    }

    public function name(): string
    {
        return '增值业务（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口地址', 'type' => 'text', 'required' => true, 'placeholder' => 'http://jxsysd.hnjxkjwl.com:10186（不含 /plat/api）'],
            ['key' => 'agent_id', 'label' => '客户 ID（szAgentId）', 'type' => 'text', 'required' => true, 'placeholder' => '纯数字，如 200000'],
            ['key' => 'key', 'label' => '密钥（szKey）', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $sortType = self::SORT_TYPES[$request->operator] ?? null;
        if ($sortType === null) {
            return RechargeResult::failed('上游不支持这个运营商：' . (Operator::tryFrom($request->operator)?->label() ?? $request->operator));
        }
        $params = [
            'szAgentId' => $request->config['agent_id'] ?? '',
            'szOrderId' => $request->attemptNo,
            'szPhoneNum' => $request->mobile,
            'nMoney' => (string) $request->faceValue,
            'nSortType' => $sortType,
            'nProductClass' => '1',
            'nProductType' => '1',
            'szTimeStamp' => self::beijingTime(time()),
        ];
        $params['szVerifyString'] = self::sign($params, self::SUBMIT_SIGN_ORDER, $request->config['key'] ?? '');
        $productId = trim($request->externalCode);
        if ($productId !== '' && $productId !== '0' && $productId !== '-') {
            $params['szProductId'] = $productId;
        }
        $params['szNotifyUrl'] = $request->config['notify_url'] ?? '';
        $params['szFormat'] = 'json';
        [$sent, $response] = $this->call($request->config, self::PATH_SUBMIT, $params, 10.0);
        $reply = $this->decode($response);
        $code = $reply['nRtn'] ?? null;
        if ($code === self::SUBMIT_OK || $code === self::SUBMIT_DUPLICATE) {
            // 收单成功（或上游已有这笔单），结果以回调或查单为准
            return RechargeResult::processing($request->supplierOrderNo, $code === self::SUBMIT_OK ? null : '上游提示订单号重复，按处理中等结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if (in_array($code, self::SUBMIT_FAILED, true)) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        return RechargeResult::callFailed('下单没有拿到明确结果，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        $params = ['szAgentId' => $request->config['agent_id'] ?? '', 'szOrderId' => $request->attemptNo];
        $params['szVerifyString'] = self::sign($params, ['szAgentId', 'szOrderId'], $request->config['key'] ?? '');
        $params['szFormat'] = 'json';
        [$sent, $response] = $this->call($request->config, self::PATH_QUERY, $params);
        $reply = $this->decode($response);
        $code = $reply['nRtn'] ?? null;
        $matches = $reply !== null && is_scalar($reply['szOrderId'] ?? null) && strcasecmp((string) $reply['szOrderId'], $request->attemptNo) === 0;
        if ($code === self::QUERY_NOT_FOUND) {
            $message = '查单：上游订单不存在：' . $this->describe($reply, $response);
            if ($request->submittedAt !== null && time() - $request->submittedAt >= self::NOT_FOUND_FAIL_AFTER) {
                return RechargeResult::failed($message . '（已提交满 10 分钟，判失败）', $request->supplierOrderNo, $sent, $response['body'])->asNotFound();
            }

            return RechargeResult::processing($request->supplierOrderNo, $message . '（提交不满 10 分钟，只记录）', $sent, $response['body'])->asNotFound();
        }
        if ($matches && $code === self::QUERY_SUCCESS) {
            return RechargeResult::success($request->supplierOrderNo, self::voucher($reply), $sent, $response['body']);
        }
        if ($matches && $code === self::QUERY_FAILED) {
            return RechargeResult::failed('上游充值失败：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }
        if ($matches && $code === self::QUERY_PROCESSING) {
            return RechargeResult::processing($request->supplierOrderNo, null, $sent, $response['body']);
        }

        // 5002 查询频繁、5003 / 5004 参数和签名、订单号对不上、其他：不处理订单
        return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $params = $request->getParsedBody();
        if (! is_array($params) || $params === []) {
            $params = json_decode((string) $request->getBody(), true);
        }
        if (! is_array($params)) {
            return new CallbackResult(false, 'fail');
        }
        $given = is_string($params['szVerifyString'] ?? null) ? strtolower(trim($params['szVerifyString'])) : '';
        $key = $config['key'] ?? '';
        if ($given === '' || $key === '' || ! hash_equals(self::sign($params, self::CALLBACK_SIGN_ORDER, $key), $given)) {
            return new CallbackResult(false, 'fail');
        }
        if (($config['agent_id'] ?? '') !== '' && is_scalar($params['szAgentId'] ?? null) && (string) $params['szAgentId'] !== $config['agent_id']) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['szOrderId'] ?? null) ? trim((string) $params['szOrderId']) : '';
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        $raw = http_build_query($params);
        $flag = is_scalar($params['nFlag'] ?? null) ? trim((string) $params['nFlag']) : '';
        $result = match ($flag) {
            '2' => RechargeResult::success(null, self::voucher($params), null, $raw),
            '3' => RechargeResult::failed('上游充值失败', null, null, $raw),
            default => RechargeResult::processing(null, null, null, $raw),
        };

        return new CallbackResult(true, 'ok', $attemptNo, null, $result);
    }

    public function balance(array $config): ?string
    {
        $params = ['szAgentId' => $config['agent_id'] ?? ''];
        $params['szVerifyString'] = self::sign($params, ['szAgentId'], $config['key'] ?? '');
        $params['szFormat'] = 'json';
        [, $response] = $this->call($config, self::PATH_BALANCE, $params);
        $reply = $this->decode($response);
        $balance = $reply['fBalance'] ?? null;
        if ($reply === null || $reply['nRtn'] !== self::BALANCE_OK || ! is_numeric($balance)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return is_float($balance) || is_int($balance) ? number_format((float) $balance, 2, '.', '') : (string) $balance;
    }

    /**
     * 文档的签名：按给定顺序拼 k=v&...（值原样），末尾拼 &szKey=密钥，32 位 md5 小写。
     *
     * @param array<string, mixed> $params
     * @param list<string> $order
     */
    public static function sign(array $params, array $order, string $key): string
    {
        $parts = [];
        foreach ($order as $name) {
            $value = $params[$name] ?? '';
            $parts[] = $name . '=' . (is_scalar($value) ? (string) $value : '');
        }
        $parts[] = 'szKey=' . $key;

        return md5(implode('&', $parts));
    }

    /**
     * 秒级时间戳转北京时间 yyyy-MM-dd HH:mm:ss（上游要求北京时间，晚于它 1 分钟算过期请求）。
     */
    public static function beijingTime(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 充值凭证（szRtnMsg）记到提交的说明里。
     *
     * @param array<string, mixed> $data
     */
    private static function voucher(array $data): ?string
    {
        $voucher = is_scalar($data['szRtnMsg'] ?? null) ? trim((string) $data['szRtnMsg']) : '';

        return $voucher === '' ? null : mb_substr("充值凭证：{$voucher}", 0, 255);
    }

    /**
     * 表单 POST。
     *
     * @param array<string, string> $config
     * @param array<string, string> $params
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含签名）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $params, float $timeout = 5.0): array
    {
        $logged = $params;
        unset($logged['szVerifyString']);
        $sent = (string) json_encode($logged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->postForm($url, $params, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 返回 JSON 且有 nRtn 才算拿到返回（nRtn 统一成字符串）。
     *
     * @param array{status: int, body: string} $response
     * @return null|array<string, mixed>
     */
    private function decode(array $response): ?array
    {
        $body = json_decode($response['body'], true);
        if (! is_array($body) || ! is_scalar($body['nRtn'] ?? null) || trim((string) $body['nRtn']) === '') {
            return null;
        }
        $body['nRtn'] = trim((string) $body['nRtn']);

        return $body;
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

        return '[' . $reply['nRtn'] . '] ' . (is_scalar($reply['szRtnCode'] ?? null) ? trim((string) $reply['szRtnCode']) : '');
    }
}
