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

/**
 * 天津惠省（琅西科技）虚拟商品分销平台，文档见 docs/天津惠省虚拟商品分销平台接口文档.md。
 *
 * 和皮口袋（PikoudaiDriver，docs/皮口袋.md）是同一套平台：签名、下单返回、查单、余额、回调、错误码全都一样，
 * 规则全部沿用皮口袋。只多一种接入方式「面值下单」（/api/order/phone：face_value 传面值、num 固定 1、
 * isp_name 传运营商），三种方式（面值 / 产品编码 / 任意充）都能选；接入方式必选，不给默认值。
 *
 * 下单 1003 订单号重复、1007 系统繁忙文档写的是「已经提交过」「需人工确认或查询」，仍和皮口袋一样判失败换下一家（2026-12-09 定）。
 */
class HuishengDriver extends PikoudaiDriver
{
    public function code(): string
    {
        return 'huisheng';
    }

    public function name(): string
    {
        return '天津惠省（话费）';
    }

    public function configSchema(): array
    {
        return array_map(static function (array $field) {
            if ($field['key'] === 'mode') {
                $field['required'] = true;
            }

            return $field;
        }, parent::configSchema());
    }

    protected function modes(): array
    {
        return [
            self::MODE_FACE => '面值下单（按面值和运营商下单，商品编码不用）',
            self::MODE_PRODUCT => '产品编码下单（商品编码填上游产品编码）',
            self::MODE_ANY => '话费任意充（按面值下单，商品编码不用）',
        ];
    }
}
