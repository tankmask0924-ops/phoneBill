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
use App\Supplier\UnclearResultException;
use DateTimeImmutable;
use DateTimeZone;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 易信友 WEBAPI，文档见 docs/易信友.md（最后是对接方式、结果判定表和待确认事项）。只接话费：提交充值、查询充值状态、余额、
 * 缴费状态回调；不接客户余额查询、QQ 业务、其他缴费。上游没有商品列表接口。
 *
 * - 全部接口 GET，带 ref=1 要 JSON（也认「返回值|说明|...」的竖线格式）；
 * - ord 传提交单号 attempt_no（24 位，上游要求 30 位以内、三天内不重复），mob 传手机号，amt 传面值（元），
 *   tim 传当前北京时间 YYYYMMDDHHMMSS（上游要求是当天），yysid 传供应商商品编码（运营商编号，没指定填 0），hmlx 固定 0；
 * - 签名：下单 MD5(usr+ord+mob+amt+tim+key)、查单 MD5(usr+ord+key)、余额 MD5(usr+key)、回调 MD5(ord+state+key)，都转大写；
 * - **回调地址不随单传**，要在上游那边配置自动生成的回调地址；回调 GET 带 usr / ord / state / bz / sgn，验签通过回 ok
 *   （上游不看返回内容，验签失败也不会重发）；
 * - 下单 code 0 提交成功、-2 命令已发送（要查单核实）、11 流水号重复（上游已有这笔单）按处理中；其他 code 判失败换下一家；
 *   网络异常、返回无法解析转异常人工处理；
 * - 查单 / 回调：1 成功、2 失败、0 充值中和其他处理中；查单 3 无此订单只记录（标记查无此单）。
 */
class YixinyouDriver implements SupplierDriverInterface
{
    private const PATH_PAY = '/webInface/PayPhone.ashx';

    private const PATH_STATE = '/webInface/GetOrderState.ashx';

    private const PATH_BALANCE = '/webInface/GetBalance.ashx';

    private const CODE_OK = '0';

    /** 下单：命令已发送，服务器排队处理，要查单核实 */
    private const CODE_SENT = '-2';

    /** 下单：流水号重复，上游已有这笔单 */
    private const CODE_DUPLICATE = '11';

    /** 查单 / 回调：充值成功 */
    private const STATE_SUCCESS = '1';

    /** 查单 / 回调：充值失败 */
    private const STATE_FAILED = '2';

    /** 查单：无此订单 */
    private const STATE_NOT_FOUND = '3';

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'yixinyou';
    }

    public function name(): string
    {
        return '易信友（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口网址', 'type' => 'text', 'required' => true, 'placeholder' => 'http://上游网址（不含 /webInface）'],
            ['key' => 'usr', 'label' => '用户名 usr', 'type' => 'text', 'required' => true],
            ['key' => 'key', 'label' => '密钥 key', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $usr = $request->config['usr'] ?? '';
        $amt = (string) $request->faceValue;
        $tim = self::beijingTime(time());
        $yysid = $request->externalCode === '' ? '0' : $request->externalCode;
        $query = [
            'usr' => $usr,
            'ord' => $request->attemptNo,
            'mob' => $request->mobile,
            'amt' => $amt,
            'tim' => $tim,
            'yysid' => $yysid,
            'sgn' => self::sign([$usr, $request->attemptNo, $request->mobile, $amt, $tim], $request->config['key'] ?? ''),
            'hmlx' => '0',
            'ref' => '1',
        ];
        [$sent, $response] = $this->call($request->config, self::PATH_PAY, $query, 10.0);
        $reply = $this->decode($response['body']);
        if ($reply === null) {
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] === self::CODE_SENT || $reply['code'] === self::CODE_DUPLICATE) {
            return RechargeResult::processing($request->supplierOrderNo, '上游没给明确结果，按处理中等查单：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] !== self::CODE_OK) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        // 提交成功，结果以回调或查单为准
        return RechargeResult::processing($request->supplierOrderNo, null, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        $usr = $request->config['usr'] ?? '';
        [$sent, $response] = $this->call($request->config, self::PATH_STATE, [
            'usr' => $usr,
            'ord' => $request->attemptNo,
            'sgn' => self::sign([$usr, $request->attemptNo], $request->config['key'] ?? ''),
            'ref' => '1',
        ]);
        $reply = $this->decode($response['body']);
        if ($reply === null) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        $detail = $this->describe($reply, $response);
        if ($reply['code'] === self::STATE_NOT_FOUND) {
            // 下单受理了就以下单为准，查不到只记录；异常订单人工查单时按查无此单置失败
            return RechargeResult::processing($request->supplierOrderNo, '查单：上游无此订单，只记录：' . $detail, $sent, $response['body'])->asNotFound();
        }
        if ($reply['code'] === self::STATE_SUCCESS) {
            return RechargeResult::success($request->supplierOrderNo, $detail, $sent, $response['body']);
        }
        if ($reply['code'] === self::STATE_FAILED) {
            return RechargeResult::failed('上游充值失败：' . $detail, $request->supplierOrderNo, $sent, $response['body']);
        }
        if ($reply['code'] === self::CODE_OK) {
            return RechargeResult::processing($request->supplierOrderNo, null, $sent, $response['body']);
        }

        return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $detail, $sent, $response['body']);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $params = $request->getQueryParams();
        $body = $request->getParsedBody();
        if (is_array($body)) {
            $params += $body;
        }
        $ord = is_scalar($params['ord'] ?? null) ? trim((string) $params['ord']) : '';
        $state = is_scalar($params['state'] ?? null) ? trim((string) $params['state']) : '';
        $given = is_string($params['sgn'] ?? null) ? strtoupper(trim($params['sgn'])) : '';
        $key = $config['key'] ?? '';
        if ($ord === '' || $given === '' || $key === '' || ! hash_equals(self::sign([$ord, $state], $key), $given)) {
            return new CallbackResult(false, 'fail');
        }
        $usr = is_scalar($params['usr'] ?? null) ? trim((string) $params['usr']) : '';
        if ($usr !== '' && ($config['usr'] ?? '') !== '' && $usr !== $config['usr']) {
            return new CallbackResult(false, 'fail');
        }
        $remark = is_scalar($params['bz'] ?? null) ? trim((string) $params['bz']) : '';
        $raw = http_build_query($params);

        $result = match ($state) {
            self::STATE_SUCCESS => RechargeResult::success(null, $remark === '' ? null : mb_substr("运营商流水号：{$remark}", 0, 255), null, $raw),
            self::STATE_FAILED => RechargeResult::failed('上游充值失败' . ($remark === '' ? '' : "：{$remark}"), null, null, $raw),
            default => RechargeResult::processing(null, null, null, $raw),
        };

        return new CallbackResult(true, 'ok', $ord, null, $result);
    }

    public function balance(array $config): ?string
    {
        $usr = $config['usr'] ?? '';
        [, $response] = $this->call($config, self::PATH_BALANCE, [
            'usr' => $usr,
            'sgn' => self::sign([$usr], $config['key'] ?? ''),
            'ref' => '1',
        ]);
        $reply = $this->decode($response['body']);
        // JSON 里叫 blance（原文如此）；竖线格式是「0|余额|佣金」
        $balance = $reply['blance'] ?? $reply['balance'] ?? $reply['msg'] ?? null;
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_numeric($balance)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        // JSON 里是数字（70.00 解出来是 70.0），按两位小数给
        return is_float($balance) ? number_format($balance, 2, '.', '') : (string) $balance;
    }

    /**
     * 文档的签名：各字段按规定顺序直接拼接，末尾拼 key，MD5 转大写。
     *
     * @param list<string> $values
     */
    public static function sign(array $values, string $key): string
    {
        return strtoupper(md5(implode('', $values) . $key));
    }

    /**
     * 秒级时间戳转北京时间 YYYYMMDDHHMMSS（上游要求提交日期是当天，不受服务器时区影响）。
     */
    public static function beijingTime(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('YmdHis');
    }

    /**
     * GET 请求。
     *
     * @param array<string, string> $config
     * @param array<string, string> $query
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sgn）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $query, float $timeout = 5.0): array
    {
        $logged = $query;
        unset($logged['sgn']);
        $sent = (string) json_encode($logged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->get($url, $query, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 解析返回：JSON（ref=1）或竖线格式「返回值|说明|...」（查单前面多一个 |）。没有返回值算没拿到返回。code 统一成字符串。
     *
     * @return null|array<string, mixed>
     */
    private function decode(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (is_array($body)) {
            if (! is_scalar($body['code'] ?? null) || trim((string) $body['code']) === '') {
                return null;
            }
            $body['code'] = trim((string) $body['code']);

            return $body;
        }
        $text = trim($raw);
        if (str_starts_with($text, '|')) {
            $text = substr($text, 1);
        }
        $parts = explode('|', $text);
        if (preg_match('/^-?\d+$/', trim($parts[0])) !== 1) {
            return null;
        }

        return ['code' => trim($parts[0]), 'msg' => trim($parts[1] ?? ''), 'extra' => trim($parts[2] ?? '')];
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
        $extra = '';
        foreach (['yystrjn', 'extra'] as $key) {
            if (is_scalar($reply[$key] ?? null) && trim((string) $reply[$key]) !== '') {
                $extra = ' ' . trim((string) $reply[$key]);
                break;
            }
        }

        return '[' . $reply['code'] . '] ' . (is_scalar($reply['msg'] ?? null) ? trim((string) $reply['msg']) : '') . $extra;
    }
}
