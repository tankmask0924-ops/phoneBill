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
use App\Supplier\RechargeStatus;
use App\Supplier\SupplierDriverInterface;
use App\Supplier\UnclearResultException;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 米爱充值平台接口，文档见 docs/米爱接口文档.md（最后是对接方式、结果判定表和待确认事项）。只接直充话费：下单、查单、余额、回调；
 * 不接验证码产品（1 码 / 2 码）、加款记录，上游没有撤单和商品列表接口。
 *
 * - order_id 传提交单号 attempt_no，goods_id 传供应商商品编码，mobile 传手机号，buy_num 固定 1，notifyurl 传自动生成的回调地址；
 * - 全部接口表单 POST；签名：去掉 sign，按名升序拼 k1v1k2v2...（没有分隔符），末尾拼 appkey，md5 小写；余额接口不签名；
 * - 下单返回的 data.order_id 是**上游**系统订单号；查单、回调里的 data.order_id 是**我们的**提交单号；
 * - 下单 HTTP 200 且 code=1 受理；code=0 判失败换下一家，但「该订单已有处理记录」是重复提交、上游已有这笔单，按处理中；
 *   其他 code、HTTP 不是 200、返回无法解析（没有拿到返回值）转异常人工处理；
 * - 查单 status：1 成功，-1 失败，0 / 2 / 3 / 4 / 5 和其他处理中；code 不是 1、订单号对不上只记录；
 * - 回调不带签名，不能信：只取 data.order_id，结果以主动查单为准，查到成功 / 失败回 ok；查单出错、还没有终态回 fail，稍后重新确认。
 */
class MiaiDriver implements SupplierDriverInterface
{
    private const PATH_ORDER = '/api/index/order';

    private const PATH_QUERY = '/api/index/order_query';

    /** 上游接口名就是 quey_balance，不是笔误 */
    private const PATH_BALANCE = '/api/index/quey_balance';

    private const CODE_OK = '1';

    private const CODE_FAILED = '0';

    /** 下单重复提交的提示（「该订单已有处理记录，请勿重复提交」）里的文字：上游已有这笔单，不能判失败 */
    private const DUPLICATE_HINTS = ['已有处理记录', '重复提交'];

    private const STATUS_SUCCESS = '1';

    private const STATUS_FAILED = '-1';

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'miai';
    }

    public function name(): string
    {
        return '米爱（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '接口域名', 'type' => 'text', 'required' => true, 'placeholder' => 'https://上游域名（不含 /api/index）'],
            ['key' => 'app_id', 'label' => '商户 ID（app_id）', 'type' => 'text', 'required' => true],
            ['key' => 'app_key', 'label' => '商户密钥（appkey）', 'type' => 'secret', 'required' => true],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_ORDER, [
            'order_id' => $request->attemptNo,
            'timestamp' => (string) time(),
            'sign_type' => 'MD5',
            'goods_id' => $request->externalCode,
            'mobile' => $request->mobile,
            'buy_num' => '1',
            'notifyurl' => $request->config['notify_url'] ?? '',
        ], 10.0);
        $body = $this->decode($response);
        if ($body !== null && $body['code'] === self::CODE_OK) {
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            $orderNo = is_scalar($data['order_id'] ?? null) ? trim((string) $data['order_id']) : '';

            // 受理成功，结果以查单为准（回调触发或定时）
            return RechargeResult::processing($orderNo === '' ? $request->supplierOrderNo : $orderNo, null, $sent, $response['body']);
        }
        if ($body !== null && $body['code'] === self::CODE_FAILED) {
            if ($this->isDuplicate($body)) {
                return RechargeResult::processing($request->supplierOrderNo, '上游提示重复提交（已有这笔订单），按处理中：' . $this->describe($body, $response), $sent, $response['body']);
            }

            return RechargeResult::failed('上游拒单：' . $this->describe($body, $response), $request->supplierOrderNo, $sent, $response['body']);
        }

        // HTTP 不是 200、返回无法解析、code 不是 1 / 0：不知道建没建单，转异常人工处理
        return RechargeResult::callFailed('下单没有拿到明确结果，转异常人工处理：' . $this->describe($body, $response), $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        return $this->queryOrder($request->config, $request->attemptNo, $request->supplierOrderNo);
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $params = json_decode((string) $request->getBody(), true);
        if (! is_array($params)) {
            $params = $request->getParsedBody();
        }
        $data = is_array($params) && is_array($params['data'] ?? null) ? $params['data'] : [];
        $attemptNo = is_scalar($data['order_id'] ?? null) ? trim((string) $data['order_id']) : '';
        if ($attemptNo === '') {
            return new CallbackResult(false, 'fail');
        }
        try {
            $result = $this->queryOrder($config, $attemptNo, null, true);
        } catch (UnclearResultException $e) {
            // 查单出错或没拿到明确结果，回调不采用；带上原因和报文，记到提交上并稍后重新确认，定时查单也会继续
            return new CallbackResult(false, 'fail', $attemptNo, null, null, $e->result);
        }
        if ($result->status === RechargeStatus::Processing) {
            // 上游只在有终态时才推回调，查单还没跟上：回 ok 就不再推了（人工处理单只认回调放行），先不认，稍后重新确认
            $unconfirmed = RechargeResult::processing(null, '收到回调，但查单还没有终态', $result->request, $result->response);

            return new CallbackResult(false, 'fail', $attemptNo, null, null, $unconfirmed);
        }

        return new CallbackResult(true, 'ok', $attemptNo, null, $result);
    }

    public function balance(array $config): ?string
    {
        // 文档：这个接口不校验签名，只传 app_id
        [, $response] = $this->send($config, self::PATH_BALANCE, ['app_id' => $config['app_id'] ?? ''], 5.0);
        $body = $this->decode($response);
        $money = is_array($body['data'] ?? null) ? ($body['data']['money'] ?? null) : null;
        if ($body === null || $body['code'] !== self::CODE_OK || ! is_numeric($money)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($body, $response));
        }

        // JSON 里是数字（80.00 解出来是 80.0），按两位小数给
        return is_string($money) ? $money : number_format((float) $money, 2, '.', '');
    }

    /**
     * 文档「签名算法」：去掉 sign，按参数名升序拼 k1v1k2v2...（没有分隔符），末尾拼 appkey，md5 小写。
     *
     * @param array<string, string> $params
     */
    public static function sign(array $params, string $appKey): string
    {
        unset($params['sign']);
        ksort($params, SORT_STRING);
        $text = '';
        foreach ($params as $name => $value) {
            $text .= $name . $value;
        }

        return md5($text . $appKey);
    }

    /**
     * 按提交单号查单。
     *
     * @param array<string, string> $config
     * @param bool $throwIfUnclear 没拿到明确返回时抛异常（回调后的确认查单用）
     */
    private function queryOrder(array $config, string $attemptNo, ?string $supplierOrderNo, bool $throwIfUnclear = false): RechargeResult
    {
        [$sent, $response] = $this->call($config, self::PATH_QUERY, ['order_id' => $attemptNo]);
        $body = $this->decode($response);
        $order = $body !== null && $body['code'] === self::CODE_OK && is_array($body['data'] ?? null) ? $body['data'] : null;
        $orderId = is_scalar($order['order_id'] ?? null) ? trim((string) $order['order_id']) : '';
        $status = is_scalar($order['status'] ?? null) ? trim((string) $order['status']) : '';
        $unclear = match (true) {
            $order === null => '查单未拿到明确结果：' . $this->describe($body, $response),
            $orderId !== $attemptNo => '查单返回的订单号对不上：' . $orderId,
            $status === '' => '查单没有 status',
            default => null,
        };
        if ($unclear !== null) {
            $result = RechargeResult::processing($supplierOrderNo, $unclear, $sent, $response['body']);
            if ($throwIfUnclear) {
                throw new UnclearResultException($result);
            }

            return $result;
        }

        return match ($status) {
            self::STATUS_SUCCESS => RechargeResult::success($supplierOrderNo, null, $sent, $response['body']),
            self::STATUS_FAILED => RechargeResult::failed('上游充值失败', $supplierOrderNo, $sent, $response['body']),
            // 0 未处理、2 处理中、3 轮询处理中、4 成功处理中、5 失败处理中和表外的状态：还没有终态
            default => RechargeResult::processing($supplierOrderNo, null, $sent, $response['body']),
        };
    }

    /**
     * 带上 app_id 和签名发表单 POST；空值不发（比如没配回调域名时的 notifyurl）。
     *
     * @param array<string, string> $config
     * @param array<string, string> $business
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的参数（不含 sign）、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $business, float $timeout = 5.0): array
    {
        $params = array_filter(['app_id' => $config['app_id'] ?? ''] + $business, static fn (string $v) => $v !== '');

        return $this->send($config, $path, $params + ['sign' => self::sign($params, $config['app_key'] ?? '')], $timeout);
    }

    /**
     * @param array<string, string> $config
     * @param array<string, string> $form
     * @return array{0: string, 1: array{status: int, body: string}}
     * @throws UnclearResultException
     */
    private function send(array $config, string $path, array $form, float $timeout): array
    {
        $logged = $form;
        unset($logged['sign']);
        $sent = (string) json_encode($logged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $response = $this->http->postForm(rtrim($config['api_url'] ?? '', '/') . $path, $form, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * HTTP 200、JSON 里有 code 才算拿到返回值（上游内部出错也可能回 code=0，靠 HTTP 状态码区分）。code 统一成字符串。
     *
     * @param array{status: int, body: string} $response
     * @return null|array<string, mixed>
     */
    private function decode(array $response): ?array
    {
        $body = $response['status'] === 200 ? json_decode($response['body'], true) : null;
        if (! is_array($body) || ! is_scalar($body['code'] ?? null) || is_bool($body['code'])) {
            return null;
        }
        $body['code'] = trim((string) $body['code']);

        return $body;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function isDuplicate(array $body): bool
    {
        $message = is_scalar($body['msg'] ?? null) ? (string) $body['msg'] : '';
        foreach (self::DUPLICATE_HINTS as $hint) {
            if (str_contains($message, $hint)) {
                return true;
            }
        }

        return false;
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

        return '[' . $body['code'] . '] ' . (is_scalar($body['msg'] ?? null) ? trim((string) $body['msg']) : '');
    }
}
