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
 * 科答权益外部接口，文档见 docs/科答权益API接口文.md（最后是对接方式和待确认事项）。
 *
 * 和节点（JiedianDriver，docs/节点.md）是同一套平台：路径、{data, sign, timestamp, appId, appKey} 报文、签名、下单字段、
 * 回调字段、没有查单接口、回调不带签名都一样，规则全部沿用节点（回调只认后台填的上游回调 IP）。
 * 只多一个公共参数 requestCode：文档没写放在哪，后台填了就作为顶层字段随每个请求发（不参与签名），不填不发。
 */
class KedaDriver extends JiedianDriver
{
    public function code(): string
    {
        return 'keda';
    }

    public function name(): string
    {
        return '科答权益（话费）';
    }

    public function configSchema(): array
    {
        $schema = parent::configSchema();
        $schema[0]['placeholder'] = 'https://o2o.8910.net（不含 /prod-api）';
        $schema[] = ['key' => 'request_code', 'label' => 'requestCode', 'type' => 'text', 'required' => false, 'placeholder' => '上游给的公共参数 requestCode；填了随每个请求发，不参与签名'];

        return $schema;
    }

    protected function extraPublicParams(array $config): array
    {
        $code = trim($config['request_code'] ?? '');

        return $code === '' ? [] : ['requestCode' => $code];
    }
}
