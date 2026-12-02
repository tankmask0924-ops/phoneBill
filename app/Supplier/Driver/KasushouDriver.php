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
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * 卡速售 2.0 API，文档见 docs/卡速售2.0API接口文档.md（最后是对接方式、结果判定表和待确认事项）。只接话费：下单、查单、余额、
 * 商品列表、订单回调、撤单；不接售后。编码是 kasushou2：kasushou 以前误用在「节点」上（已改名 jiedian），不复用。
 *
 * - external_orderno 传提交单号 attempt_no，id 传供应商商品编码（上游商品 ID），quantity 固定 1，
 *   attach.recharge_account 传手机号，url 传自动生成的回调地址；后台选了「校验进价」时 safe_price 传供应商商品成本价；
 * - 全部接口 POST JSON，请求头 Sign / Timestamp(13 位毫秒) / UserId；Sign = sha1(Timestamp + 请求体 + apikey)，
 *   请求体是按参数名升序、不转义斜杠和中文的 JSON（空参数传 {}），签名的就是发出去的那串；
 * - 下单 code=200 按 data.status 判定（下单一般是处理中）；400 失败换下一家；500 未知错误、网络异常、返回无法解析或没有 code
 *   转异常人工处理（文档要求下单超时去查单确认）；其他 code 判失败；
 * - 查单 / 回调 status 3 成功；4 取消交易、5 已退款失败（订单已经成功的不退款，转异常人工处理）；1 / 2 / -1 和其他处理中；
 *   查单列表里没有这笔只记录（标记查无此单）；
 * - 回调验签：去掉 sign、card_list、express_list，按名升序 json_encode（只不转义中文），sha1(time + JSON + apikey)，通过回 ok。
 * - 撤单 /api/v1/order/close 按上游订单号 ordersn（没有就不能撤）：code 200 只是受理（不代表退款），400 拒绝，结果以订单回调 / 查单为准；
 *   不传撤单回调地址（撤单结果回调格式不同，靠订单回调和查单）；
 */
class KasushouDriver implements SupplierDriverInterface, ProvidesUpstreamProducts, SupportsCancel
{
    private const PATH_BUY = '/api/v1/order/buy';

    private const PATH_ORDER_INFO = '/api/v1/order/info';

    private const PATH_USER_INFO = '/api/v1/user/info';

    private const PATH_GOODS_LIST = '/api/v1/goods/list';

    private const PATH_CLOSE = '/api/v1/order/close';

    private const CODE_OK = '200';

    /** 失败（msg 返回错误信息） */
    private const CODE_FAILED = '400';

    /** 未知错误：不知道建没建单 */
    private const CODE_UNKNOWN = '500';

    private const STATUS_SUCCESS = '3';

    /** 4 取消交易、5 已退款 */
    private const STATUS_FAILED = ['4', '5'];

    /** 下单模板里充值账号的变量名 */
    private const ACCOUNT_KEY = 'recharge_account';

    /** 商品列表每页条数（文档最大 100）、最多翻几页 */
    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 50;

    #[Inject]
    protected HttpClient $http;

    public function code(): string
    {
        return 'kasushou2';
    }

    public function name(): string
    {
        return '卡速售（话费）';
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'api_url', 'label' => '平台域名', 'type' => 'text', 'required' => true, 'placeholder' => 'https://平台域名（不含 /api/v1）'],
            ['key' => 'user_id', 'label' => '接口 APPID（UserId）', 'type' => 'text', 'required' => true],
            ['key' => 'api_key', 'label' => '接口密钥 apikey', 'type' => 'secret', 'required' => true],
            ['key' => 'safe_price', 'label' => '下单校验进价', 'type' => 'select', 'required' => false, 'options' => [
                ['value' => '0', 'label' => '不校验'],
                ['value' => '1', 'label' => '校验（上游售价高于成本价时拒单）'],
            ]],
        ];
    }

    public function recharge(RechargeRequest $request): RechargeResult
    {
        $body = [
            'id' => self::number($request->externalCode),
            'external_orderno' => $request->attemptNo,
            'quantity' => 1,
            'attach' => [self::ACCOUNT_KEY => $request->mobile],
        ];
        if (($request->config['notify_url'] ?? '') !== '') {
            $body['url'] = $request->config['notify_url'];
        }
        if (($request->config['safe_price'] ?? '') === '1' && $request->costPrice !== null && $request->costPrice !== '') {
            $body['safe_price'] = $request->costPrice;
        }
        [$sent, $response] = $this->call($request->config, self::PATH_BUY, $body, 10.0);
        $reply = $this->decode($response['body']);
        if ($reply === null) {
            return RechargeResult::callFailed('下单没有拿到上游返回，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] === self::CODE_UNKNOWN) {
            return RechargeResult::callFailed('上游返回未知错误，不知道是否已建单，转异常人工处理：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        if ($reply['code'] !== self::CODE_OK) {
            return RechargeResult::failed('上游拒单：' . $this->describe($reply, $response), $request->supplierOrderNo, $sent, $response['body']);
        }
        $data = is_array($reply['data'] ?? null) ? $reply['data'] : [];

        return $this->conclude($data, $this->orderNo($data) ?? $request->supplierOrderNo, $sent, $response['body']);
    }

    public function query(RechargeRequest $request): RechargeResult
    {
        [$sent, $response] = $this->call($request->config, self::PATH_ORDER_INFO, ['external_orderno' => $request->attemptNo]);
        $reply = $this->decode($response['body']);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_array($reply['data'] ?? null)) {
            return RechargeResult::processing($request->supplierOrderNo, '查单未拿到明确结果：' . $this->describe($reply, $response), $sent, $response['body']);
        }
        foreach ($reply['data'] as $item) {
            if (is_array($item) && is_scalar($item['external_orderno'] ?? null) && (string) $item['external_orderno'] === $request->attemptNo) {
                return $this->conclude($item, $this->orderNo($item) ?? $request->supplierOrderNo, $sent, $response['body']);
            }
        }

        // 下单受理了就以下单为准，查不到只记录；异常订单人工查单时按查无此单置失败
        return RechargeResult::processing($request->supplierOrderNo, '查单：上游查不到这笔订单，只记录', $sent, $response['body'])->asNotFound();
    }

    /**
     * 撤单：要上游订单号 ordersn，200 受理（不代表退款，结果以查单 / 订单回调为准），400 拒绝。
     */
    public function cancel(RechargeRequest $request): CancelResult
    {
        if ($request->supplierOrderNo === null || $request->supplierOrderNo === '') {
            return CancelResult::rejected('没有上游订单号，不能撤单');
        }
        [$sent, $response] = $this->call($request->config, self::PATH_CLOSE, ['ordersn' => $request->supplierOrderNo]);
        $reply = $this->decode($response['body']);

        return match ($reply['code'] ?? null) {
            self::CODE_OK => CancelResult::accepted($this->describe($reply, $response), $sent, $response['body']),
            self::CODE_FAILED => CancelResult::rejected($this->describe($reply, $response), $sent, $response['body']),
            default => CancelResult::unclear('撤单没拿到上游明确答复：' . $this->describe($reply, $response), $sent, $response['body']),
        };
    }

    public function parseCallback(ServerRequestInterface $request, array $config): CallbackResult
    {
        $raw = (string) $request->getBody();
        $params = json_decode($raw, true);
        if (! is_array($params)) {
            $params = $request->getParsedBody();
        }
        if (! is_array($params)) {
            return new CallbackResult(false, 'fail');
        }
        $given = is_string($params['sign'] ?? null) ? strtolower($params['sign']) : '';
        $key = $config['api_key'] ?? '';
        if ($given === '' || $key === '' || ! self::callbackSignMatches($params, $key, $given)) {
            return new CallbackResult(false, 'fail');
        }
        $attemptNo = is_scalar($params['external_orderno'] ?? null) ? trim((string) $params['external_orderno']) : '';
        $orderNo = $this->orderNo($params);
        if ($attemptNo === '' && $orderNo === null) {
            return new CallbackResult(false, 'fail');
        }

        return new CallbackResult(true, 'ok', $attemptNo === '' ? null : $attemptNo, $orderNo, $this->conclude($params, $orderNo, null, $raw));
    }

    public function balance(array $config): ?string
    {
        [, $response] = $this->call($config, self::PATH_USER_INFO, []);
        $reply = $this->decode($response['body']);
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_numeric($reply['data']['balance'] ?? null)) {
            throw new RuntimeException('查询余额失败：' . $this->describe($reply, $response));
        }

        return (string) $reply['data']['balance'];
    }

    public function upstreamProducts(array $config): array
    {
        $products = [];
        $seen = 0;
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            [, $response] = $this->call($config, self::PATH_GOODS_LIST, ['limit' => self::PAGE_SIZE, 'page' => $page]);
            $reply = $this->decode($response['body']);
            $list = $reply['data']['list'] ?? null;
            if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_array($list)) {
                throw new RuntimeException('查询商品失败：' . $this->describe($reply, $response));
            }
            foreach ($list as $item) {
                if (is_array($item) && is_scalar($item['id'] ?? null) && (string) $item['id'] !== '') {
                    $products[] = $this->toUpstreamProduct($item);
                }
            }
            $seen += count($list);
            $total = is_numeric($reply['data']['total'] ?? null) ? (int) $reply['data']['total'] : 0;
            if ($list === [] || $seen >= $total) {
                break;
            }
        }

        return $products;
    }

    /**
     * 请求体：按参数名升序（只排第一层，和文档的 PHP 示例一样），不转义斜杠和中文；空参数是 {}。签名和发送都用这一串。
     *
     * @param array<string, mixed> $body
     */
    public static function encodeBody(array $body): string
    {
        if ($body === []) {
            return '{}';
        }
        ksort($body, SORT_STRING);

        return (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * 文档「签名规范」：sha1(13 位毫秒时间戳 + 请求体 JSON + apikey)。
     */
    public static function sign(string $timestamp, string $body, string $apiKey): string
    {
        return sha1($timestamp . $body . $apiKey);
    }

    /**
     * 回调签名：去掉 sign 和不参与签名的 card_list、express_list，按名升序 json_encode($post, 256)（只不转义中文，斜杠照转义），
     * sha1(time + JSON + 密钥)。
     *
     * @param array<string, mixed> $params
     */
    public static function callbackSign(array $params, string $apiKey, int $flags = JSON_UNESCAPED_UNICODE): string
    {
        unset($params['sign'], $params['card_list'], $params['express_list']);
        ksort($params, SORT_STRING);
        $time = is_scalar($params['time'] ?? null) ? (string) $params['time'] : '';

        return sha1($time . json_encode($params, $flags) . $apiKey);
    }

    /**
     * 文档示例的 PHP 是 json_encode($post, 256)；上游实现万一不转义斜杠（回调地址、提示信息里可能有 /），也认。
     *
     * @param array<string, mixed> $params
     */
    private static function callbackSignMatches(array $params, string $apiKey, string $given): bool
    {
        foreach ([JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES] as $flags) {
            if (hash_equals(self::callbackSign($params, $apiKey, $flags), $given)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 商品 ID 是 int：全是数字时按整数发，否则原样。
     */
    private static function number(string $value): int|string
    {
        return preg_match('/^[1-9]\d{0,17}$/', $value) === 1 ? (int) $value : $value;
    }

    /**
     * 签好名发 JSON POST。
     *
     * @param array<string, string> $config
     * @param array<string, mixed> $body
     * @return array{0: string, 1: array{status: int, body: string}} 实际发送的请求体、响应
     * @throws UnclearResultException 连不上、超时等，结果里带着发出的请求报文
     */
    private function call(array $config, string $path, array $body, float $timeout = 5.0): array
    {
        $sent = self::encodeBody($body);
        $timestamp = (string) (int) floor(microtime(true) * 1000);
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Sign' => self::sign($timestamp, $sent, $config['api_key'] ?? ''),
            'Timestamp' => $timestamp,
            'UserId' => $config['user_id'] ?? '',
        ];
        $url = rtrim($config['api_url'] ?? '', '/') . $path;
        try {
            $response = $this->http->postRaw($url, $sent, $headers, $timeout);
        } catch (Throwable $e) {
            throw new UnclearResultException(RechargeResult::callFailed(mb_substr('调用异常：' . $e->getMessage(), 0, 255), $sent), $e);
        }

        return [$sent, $response];
    }

    /**
     * 没有 code 算没拿到返回值；HTTP 4xx / 5xx 只要带着可解析的 code 也按上游的回复处理。code 统一成字符串。
     *
     * @return null|array<string, mixed>
     */
    private function decode(string $raw): ?array
    {
        $body = json_decode($raw, true);
        if (! is_array($body) || ! is_scalar($body['code'] ?? null) || (string) $body['code'] === '') {
            return null;
        }
        $body['code'] = (string) $body['code'];

        return $body;
    }

    /**
     * 按订单 status 判定：3 成功；4 取消交易、5 已退款失败（已经成功的转异常人工处理）；1 等待处理、2 正在处理、-1 未支付和其他处理中。
     *
     * @param array<string, mixed> $order
     */
    private function conclude(array $order, ?string $orderNo, ?string $sent, string $raw): RechargeResult
    {
        $status = is_scalar($order['status'] ?? null) ? trim((string) $order['status']) : '';
        if ($status === self::STATUS_SUCCESS) {
            return RechargeResult::success($orderNo, null, $sent, $raw);
        }
        if (in_array($status, self::STATUS_FAILED, true)) {
            $hint = is_scalar($order['recharge_hints'] ?? null) ? trim((string) $order['recharge_hints']) : '';
            $label = $status === '5' ? '上游已退款' : '上游取消交易';

            return RechargeResult::failed($label . ($hint === '' ? '' : "：{$hint}"), $orderNo, $sent, $raw)->asAbnormalIfSucceeded();
        }

        return RechargeResult::processing($orderNo, null, $sent, $raw);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function orderNo(array $data): ?string
    {
        return is_scalar($data['ordersn'] ?? null) && trim((string) $data['ordersn']) !== '' ? trim((string) $data['ordersn']) : null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function toUpstreamProduct(array $item): UpstreamProduct
    {
        $name = is_scalar($item['goods_name'] ?? null) ? trim((string) $item['goods_name']) : '';
        // 商品列表没有运营商字段，商品名里带运营商名时才认
        $operators = [];
        foreach (Operator::cases() as $operator) {
            if (str_contains($name, $operator->label())) {
                $operators[] = $operator->value;
            }
        }
        $faceValue = $item['face_value'] ?? null;
        $stock = $item['stock_num'] ?? null;
        $onSale = (string) ($item['status'] ?? '') === '1' && (! is_numeric($stock) || (int) $stock > 0);
        $type = (string) ($item['goods_type'] ?? '');

        return new UpstreamProduct(
            (string) $item['id'],
            $name,
            is_numeric($item['goods_price'] ?? null) ? (string) $item['goods_price'] : null,
            is_numeric($faceValue) && floor((float) $faceValue) === (float) $faceValue ? (int) $faceValue : null,
            $operators,
            $onSale,
            match ($type) {
                '1' => '卡密商品',
                '2' => '虚拟商品',
                default => null,
            },
        );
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
