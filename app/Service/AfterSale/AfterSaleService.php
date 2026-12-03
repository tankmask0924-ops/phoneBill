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

namespace App\Service\AfterSale;

use App\Dao\AfterSaleCategoryDao;
use App\Dao\AfterSaleDao;
use App\Dao\AfterSaleMessageDao;
use App\Dao\OrderDao;
use App\Model\AdminUser;
use App\Model\AfterSale;
use App\Model\AfterSaleCategory;
use App\Model\AfterSaleMessage;
use App\Model\Merchant;
use App\Model\MerchantUser;
use App\Model\Order;
use App\Service\AbstractService;
use App\Service\Setting\OrderSettingService;
use App\Service\Storage\ObjectStorageService;
use Hyperf\Database\Exception\QueryException;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Throwable;

/**
 * 售后单（docs/project.md 4.8），商户后台和管理后台共用：发起、发消息、关闭。退款见 AfterSaleRefundService。
 *
 * - 只有成功、商户能看到结果、还在售后期限内的订单能发起；一笔订单同时只能有一张没关闭的（open_order_id 唯一索引）；
 * - 商户发起 / 回复 → 待处理，平台回复 → 已回复，任一方关闭 → 已关闭（不能再发消息，期限内可以再发起一张）；
 * - 改售后单都先锁住这一行，锁内重新判断状态；
 * - 平台回复、关闭要带页面看到的最后一条商户消息：期间商户又发了就拒绝，免得没看到就变成已回复漏处理；
 * - 内部备注只给管理端看，不改状态、不算未读。
 */
class AfterSaleService extends AbstractService
{
    public const MAX_IMAGES = 5;

    public const MAX_CONTENT = 1000;

    /** 一张售后单最多多少条消息 */
    private const MAX_MESSAGES = 200;

    #[Inject]
    protected AfterSaleDao $afterSaleDao;

    #[Inject]
    protected AfterSaleMessageDao $messageDao;

    #[Inject]
    protected AfterSaleCategoryDao $categoryDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected OrderSettingService $orderSettingService;

    #[Inject]
    protected ObjectStorageService $storage;

    /**
     * 商户发起售后。这笔订单已有没关闭的售后单时直接返回那张（这次填的内容不写进去）。
     *
     * @param array<string, mixed> $data order_id / category_id / content / images
     * @return array{after_sale: AfterSale, created: bool}
     */
    public function open(Merchant $merchant, MerchantUser $user, array $data): array
    {
        $order = is_numeric($data['order_id'] ?? null) ? $this->orderDao->find((int) $data['order_id']) : null;
        if ($order === null || $order->merchant_id !== $merchant->id) {
            throw new HttpException(404, '订单不存在');
        }
        $existing = $this->afterSaleDao->findOpenForOrder($order->id);
        if ($existing !== null) {
            return ['after_sale' => $existing, 'created' => false];
        }
        $this->assertCanOpen($order);
        $category = is_numeric($data['category_id'] ?? null) ? $this->categoryDao->find((int) $data['category_id']) : null;
        if ($category === null || $category->status !== AfterSaleCategory::STATUS_ACTIVE) {
            throw new HttpException(422, '请选择售后分类');
        }
        [$content, $images] = $this->message($data, self::merchantImageDir($merchant->id), '问题描述', true);

        try {
            $afterSale = Db::transaction(function () use ($merchant, $user, $order, $category, $content, $images) {
                $now = date('Y-m-d H:i:s');
                $afterSale = $this->afterSaleDao->create([
                    'merchant_id' => $merchant->id,
                    'merchant_user_id' => $user->id,
                    'order_id' => $order->id,
                    'open_order_id' => $order->id,
                    'order_no' => $order->order_no,
                    'merchant_order_no' => $order->merchant_order_no,
                    'mobile' => $order->mobile,
                    'product_name' => $order->product_name,
                    'face_value' => $order->face_value,
                    'category_id' => $category->id,
                    'category_name' => $category->name,
                    'status' => AfterSale::STATUS_PENDING,
                    'pending_since' => $now,
                ]);
                $message = $this->write($afterSale->id, AfterSaleMessage::TYPE_MERCHANT, AfterSaleMessage::SENDER_MERCHANT, $user->id, $content, $images);
                $this->afterSaleDao->update($afterSale->id, ['last_message_id' => $message->id, 'last_merchant_message_id' => $message->id, 'last_message_at' => $now]);

                return $afterSale;
            });
        } catch (QueryException $e) {
            // 同一笔订单并发发起，唯一索引冲突：返回先建成的那张
            $existing = $this->afterSaleDao->findOpenForOrder($order->id);
            if ($existing === null) {
                throw $e;
            }

            return ['after_sale' => $existing, 'created' => false];
        }

        return ['after_sale' => $this->afterSaleDao->find($afterSale->id), 'created' => true];
    }

    /**
     * 商户回复：转待处理。
     *
     * @param array<string, mixed> $data content / images
     */
    public function merchantReply(AfterSale $afterSale, MerchantUser $user, array $data): void
    {
        [$content, $images] = $this->message($data, self::merchantImageDir($afterSale->merchant_id), '回复内容', false);
        $this->locked($afterSale->id, function (AfterSale $s) use ($user, $content, $images) {
            $message = $this->write($s->id, AfterSaleMessage::TYPE_MERCHANT, AfterSaleMessage::SENDER_MERCHANT, $user->id, $content, $images);
            $now = date('Y-m-d H:i:s');
            $this->afterSaleDao->update($s->id, [
                'status' => AfterSale::STATUS_PENDING,
                'last_message_id' => $message->id,
                'last_merchant_message_id' => $message->id,
                'last_message_at' => $now,
                // 一直在等平台的，从最早那次算起，补充内容不往后排
                'pending_since' => $s->status === AfterSale::STATUS_PENDING ? $s->pending_since : $now,
            ]);
        });
    }

    /**
     * 商户确认问题已解决，关闭。
     */
    public function merchantClose(AfterSale $afterSale, MerchantUser $user): void
    {
        $this->locked($afterSale->id, function (AfterSale $s) use ($user) {
            $message = $this->write($s->id, AfterSaleMessage::TYPE_CLOSE, AfterSaleMessage::SENDER_MERCHANT, $user->id, '商户确认问题已解决', []);
            $this->close($s, $message, AfterSaleMessage::SENDER_MERCHANT, $user->id, $s->merchant_unread);
        });
    }

    /**
     * 平台回复：转已回复，商户标未读。
     *
     * @param array<string, mixed> $data content / images / last_merchant_message_id
     */
    public function adminReply(AfterSale $afterSale, AdminUser $operator, array $data): void
    {
        [$content, $images] = $this->message($data, self::adminImageDir($operator->id), '回复内容', false);
        $this->locked($afterSale->id, function (AfterSale $s) use ($operator, $data, $content, $images) {
            $this->assertSeen($s, $data['last_merchant_message_id'] ?? null);
            $message = $this->write($s->id, AfterSaleMessage::TYPE_ADMIN, AfterSaleMessage::SENDER_ADMIN, $operator->id, $content, $images);
            $this->afterSaleDao->update($s->id, [
                'status' => AfterSale::STATUS_REPLIED,
                'last_message_id' => $message->id,
                'last_message_at' => date('Y-m-d H:i:s'),
                'pending_since' => null,
                'merchant_unread' => true,
            ]);
        });
    }

    /**
     * 内部备注：商户看不到，不改状态，关闭了也能记。
     *
     * @param array<string, mixed> $data content / images
     */
    public function adminNote(AfterSale $afterSale, AdminUser $operator, array $data): void
    {
        [$content, $images] = $this->message($data, self::adminImageDir($operator->id), '备注内容', false);
        $this->locked($afterSale->id, function (AfterSale $s) use ($operator, $content, $images) {
            $this->write($s->id, AfterSaleMessage::TYPE_NOTE, AfterSaleMessage::SENDER_ADMIN, $operator->id, $content, $images);
        }, true);
    }

    /**
     * 平台关闭，处理结论必填（商户可见）。
     */
    public function adminClose(AfterSale $afterSale, AdminUser $operator, mixed $conclusion, mixed $lastMerchantMessageId): void
    {
        $conclusion = $this->content($conclusion, '处理结论', true);
        $this->locked($afterSale->id, function (AfterSale $s) use ($operator, $conclusion, $lastMerchantMessageId) {
            $this->assertSeen($s, $lastMerchantMessageId);
            $message = $this->write($s->id, AfterSaleMessage::TYPE_CLOSE, AfterSaleMessage::SENDER_ADMIN, $operator->id, $conclusion, []);
            $this->close($s, $message, AfterSaleMessage::SENDER_ADMIN, $operator->id, true);
        });
    }

    /**
     * 写一条消息，在锁住售后单的事务里调用。
     *
     * @param list<string> $images
     * @param array<string, mixed> $extra amount / balance_log_id
     */
    public function write(int $afterSaleId, string $type, string $senderType, int $senderId, ?string $content, array $images, array $extra = []): AfterSaleMessage
    {
        /* @var AfterSaleMessage */
        return $this->messageDao->create([
            'after_sale_id' => $afterSaleId,
            'type' => $type,
            'sender_type' => $senderType,
            'sender_id' => $senderId,
            'content' => $content,
            'images' => $images,
        ] + $extra);
    }

    /**
     * 图片的临时链接。存储没配好或签名出错时不影响看详情，只是图片打不开。
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function imageUrls(array $keys): array
    {
        try {
            return array_map(fn (string $key) => $this->storage->url($key), $keys);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * 上传一张图片，返回 key（发消息时带上）和预览链接。
     *
     * @return array{key: string, url: string}
     */
    public function uploadImage(string $dir, mixed $file): array
    {
        $key = $this->storage->uploadImage($dir, $file);

        return ['key' => $key, 'url' => $this->storage->url($key)];
    }

    public static function merchantImageDir(int $merchantId): string
    {
        return "after-sales/{$merchantId}";
    }

    public static function adminImageDir(int $adminId): string
    {
        return "after-sales/admin/{$adminId}";
    }

    /**
     * 能不能发起：成功、商户能看到结果、完成时间在售后期限内（0 不限）。
     */
    private function assertCanOpen(Order $order): void
    {
        if ($order->status !== Order::STATUS_SUCCESS || ! $order->resultVisibleToMerchant()) {
            throw new HttpException(422, '只有充值成功的订单可以发起售后');
        }
        $days = $this->orderSettingService->afterSaleDays();
        $finishedAt = $order->finished_at ?? $order->created_at;
        if ($days > 0 && $finishedAt !== null && $finishedAt->getTimestamp() < time() - $days * 86400) {
            throw new HttpException(422, "订单完成超过 {$days} 天，不能再发起售后");
        }
    }

    /**
     * 锁住售后单，锁内重新判断还没关闭，再执行。
     *
     * @param callable(AfterSale): void $fn
     */
    private function locked(int $id, callable $fn, bool $allowClosed = false): void
    {
        Db::transaction(function () use ($id, $fn, $allowClosed) {
            $s = $this->afterSaleDao->lockForUpdate($id);
            if ($s === null) {
                throw new HttpException(404, '售后单不存在');
            }
            if ($s->isClosed() && ! $allowClosed) {
                throw new HttpException(422, '售后单已完成');
            }
            if ($this->messageDao->countForAfterSale($s->id) >= self::MAX_MESSAGES) {
                throw new HttpException(422, '这张售后单的消息已经到上限，不能再发');
            }
            $fn($s);
        });
    }

    private function close(AfterSale $s, AfterSaleMessage $message, string $byType, int $by, bool $unread): void
    {
        $now = date('Y-m-d H:i:s');
        $this->afterSaleDao->update($s->id, [
            'status' => AfterSale::STATUS_CLOSED,
            'open_order_id' => null,
            'last_message_id' => $message->id,
            'last_message_at' => $now,
            'pending_since' => null,
            'merchant_unread' => $unread,
            'closed_by_type' => $byType,
            'closed_by' => $by,
            'closed_at' => $now,
        ]);
    }

    private function assertSeen(AfterSale $s, mixed $lastMerchantMessageId): void
    {
        if (! is_numeric($lastMerchantMessageId) || (int) $lastMerchantMessageId !== $s->last_merchant_message_id) {
            throw new HttpException(422, '商户刚补充了内容，请刷新后再处理');
        }
    }

    /**
     * 一条消息的文字和图片：文字必填的（发起、结论）要有文字，其余文字和图片至少有一样。
     *
     * @param array<string, mixed> $data content / images
     * @return array{0: null|string, 1: list<string>}
     */
    private function message(array $data, string $imageDir, string $label, bool $contentRequired): array
    {
        $images = $this->images($data['images'] ?? null, $imageDir);

        return [$this->content($data['content'] ?? null, $label, $contentRequired || $images === []), $images];
    }

    private function content(mixed $value, string $label, bool $required): ?string
    {
        $value = trim(is_string($value) ? $value : '');
        if (mb_strlen($value) > self::MAX_CONTENT) {
            throw new HttpException(422, "{$label}最多 " . self::MAX_CONTENT . ' 个字');
        }
        if ($value === '') {
            if ($required) {
                throw new HttpException(422, "请填写{$label}");
            }

            return null;
        }

        return $value;
    }

    /**
     * 图片只能是自己上传的。
     *
     * @return list<string>
     */
    private function images(mixed $value, string $dir): array
    {
        if ($value === null || $value === []) {
            return [];
        }
        if (! is_array($value) || count($value) > self::MAX_IMAGES) {
            throw new HttpException(422, '图片最多 ' . self::MAX_IMAGES . ' 张');
        }
        $keys = [];
        foreach ($value as $key) {
            if (! is_string($key) || ! $this->storage->isUnder($key, $dir)) {
                throw new HttpException(422, '图片无效，请重新上传');
            }
            $keys[] = $key;
        }

        return array_values(array_unique($keys));
    }
}
