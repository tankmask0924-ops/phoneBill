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

namespace HyperfTest\Cases\AfterSale;

use App\Model\AfterSaleCategory;
use App\Model\Merchant;
use App\Model\MerchantBalanceLog;
use App\Model\MerchantUser;
use App\Model\Order;
use App\Network\HttpClient;
use App\Service\Order\OrderDispatcher;
use App\Service\Setting\OrderSettingService;
use App\Service\Storage\ObjectStorageService;
use App\Storage\CosClient;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ApplicationInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSourceFactory;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesAdmins;
use HyperfTest\Cases\Admin\CreatesCatalog;
use HyperfTest\Support\FakeHttpClient;
use HyperfTest\Support\FakeOrderDispatcher;

use function Hyperf\Support\make;

/**
 * 售后测试公用：不连 COS、不推队列，售后期限用 $this->settings->days 控制。
 */
trait AfterSaleScenarios
{
    use CreatesAdmins;
    use CreatesCatalog;

    /** 1x1 的 PNG */
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected const ALL = ['after_sale.view', 'after_sale.manage', 'after_sale.refund', 'after_sale.category'];

    protected FakeOrderDispatcher $dispatcher;

    /** @var object{days: int}&OrderSettingService */
    protected $settings;

    /** @var list<int> */
    protected array $afterSaleCategoryIds = [];

    protected function setUp(): void
    {
        ApplicationContext::setContainer(new Container((new DefinitionSourceFactory())()));
        $container = ApplicationContext::getContainer();
        $container->get(ApplicationInterface::class);
        $this->dispatcher = new FakeOrderDispatcher();
        $container->set(OrderDispatcher::class, $this->dispatcher);
        $http = new FakeHttpClient();
        $http->responses = [['status' => 200, 'body' => '']];
        $container->set(HttpClient::class, $http);
        $this->settings = new class extends OrderSettingService {
            public int $days = 30;

            public function afterSaleDays(): int
            {
                return $this->days;
            }
        };
        $container->set(OrderSettingService::class, $this->settings);
        $container->set(ObjectStorageService::class, new class($http) extends ObjectStorageService {
            public function __construct(private HttpClient $fake)
            {
            }

            public function config(): ?array
            {
                return ['secret_id' => 'id', 'secret_key' => 'key', 'region' => 'ap-test', 'bucket' => 'b-1', 'path_prefix' => ''];
            }

            public function client(?array $config = null): CosClient
            {
                return new CosClient($this->fake, 'id', 'key', 'b-1', 'ap-test');
            }
        });
        $this->client = make(Client::class);
    }

    protected function tearDown(): void
    {
        AfterSaleCategory::withTrashed()->whereIn('id', $this->afterSaleCategoryIds)->forceDelete();
        $this->cleanUpCatalog();
        $this->cleanUpAdmins();
        parent::tearDown();
    }

    protected function createAfterSaleCategory(string $status = 'active'): AfterSaleCategory
    {
        $category = AfterSaleCategory::create(['name' => $this->uniq('售后'), 'tip' => '请上传余额截图', 'sort' => 1, 'status' => $status]);
        $this->afterSaleCategoryIds[] = $category->id;

        return $category;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    protected function createOrder(Merchant $merchant, string $status = Order::STATUS_SUCCESS, array $attrs = []): Order
    {
        $order = Order::create($attrs + [
            'order_no' => date('YmdHis') . random_int(100000, 999999),
            'merchant_id' => $merchant->id,
            'merchant_order_no' => $this->uniq('M'),
            'product_id' => 0,
            'product_code' => 'P',
            'product_name' => '话费100',
            'mobile' => '1009' . random_int(1000000, 9999999),
            'operator' => 'cmcc',
            'province' => '广东',
            'face_value' => 100,
            'sale_price' => '99.50',
            'cost_price' => '98.00',
            'profit' => '1.50',
            'status' => $status,
            'notify_status' => 'none',
            'finished_at' => $status === Order::STATUS_SUCCESS || $status === Order::STATUS_FAILED ? date('Y-m-d H:i:s') : null,
        ]);

        return Order::find($order->id);
    }

    protected function merchantToken(Merchant $merchant): string
    {
        $user = MerchantUser::create([
            'merchant_id' => $merchant->id,
            'username' => $this->uniq('mu_'),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ]);
        $response = $this->client->request('POST', '/merchant/auth/login', [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => ['username' => $user->username, 'password' => self::PASSWORD],
        ]);

        return $this->body($response)['token'];
    }

    /**
     * @param list<string> $codes
     */
    protected function adminToken(array $codes = self::ALL): string
    {
        return (string) $this->loginAs($this->createAdminWithPermissions($codes));
    }

    /**
     * @return array<string, mixed> 200 的返回
     */
    protected function ok(string $method, string $path, string $token, array $data = []): array
    {
        $response = $this->jsonRequest($method, $path, $token, $data);
        $this->assertSame(200, $response->getStatusCode(), "{$method} {$path}: " . $response->getBody());

        return $this->body($response);
    }

    protected function rejected(int $status, string $method, string $path, string $token, array $data = [], string $message = ''): void
    {
        $response = $this->jsonRequest($method, $path, $token, $data);
        $this->assertSame($status, $response->getStatusCode(), "{$message} {$method} {$path}: " . $response->getBody());
    }

    /**
     * 商户对一笔订单发起售后。
     *
     * @return array<string, mixed>
     */
    protected function openAfterSale(string $token, Order $order, ?AfterSaleCategory $category = null): array
    {
        $category ??= $this->createAfterSaleCategory();

        return $this->ok('POST', '/merchant/after-sales', $token, ['order_id' => $order->id, 'category_id' => $category->id, 'content' => '没有到账']);
    }

    protected function upload(string $path, string $token): string
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, base64_decode(self::PNG));
        rewind($stream);
        $response = $this->client->request('POST', $path, [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'multipart' => [['name' => 'file', 'contents' => $stream, 'filename' => 'a.png']],
        ]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->body($response)['key'];
    }

    protected function balance(Merchant $merchant): string
    {
        return Merchant::find($merchant->id)->balance;
    }

    /**
     * @return list<array{0: string, 1: string}> 资金流水的类型和金额
     */
    protected function logs(Order $order): array
    {
        return MerchantBalanceLog::where('order_id', $order->id)->orderBy('id')->get()->map(static fn ($l) => [$l->type, $l->amount])->all();
    }
}
