# 外部接口文档

文档说明：本文档为第三方外部对接接口文档，所有接口请求均为POST、Content-Type: application/json，全部接口需要按照签名规则生成 sign 签名进行身份校验。

**服务域名地址：**https://o2o.8910.net/

公共参数：

<span style="color:#0000FF">requestCode：2b12c52abc9f4ab8bba8b0d0a90fa2a5</span>

## 签名生成步骤

### 准备参数

1. 用户凭证信息
   - appId：分配给调用方应用 ID
   - appKey：分配给调用方密钥（注意保密，不能随请求明文传输）
   - timestamp：毫秒级当前时间戳，Java 示例 System.currentTimeMillis()
   - data：业务请求 data 对象内的业务参数

### 请求报文整体示例（Json）

```json
{
    "data": {
        "productId": 31,
        "number": 17636618110,
        "buyNum": 1,
        "apiOrderSn": "20251114",
        "callbackUrl": "https://605d71f4.r5.cpolar.top/module-api/external/product/getProductInfo",
        "api":"api"
    },
    "sign": "cb109f0bc4c93be8b85985a9cbc9bd1e",
    "timestamp": 1763974149213,
    "appId": "29cd9e0e496e48e9be755f928f500a81",
    "appKey": "e61384f551704865b11edb41d0a97d42"
}
```

## 参数排序与拼接

1. 取出data内全部业务参数，按照**参数名字典序升序**排序；
2. 过滤掉值为空的参数；
3. 按key+value直接拼接（无分隔符）；
4. 构造待加密原始串：appKey + timestamp + 排序拼接后的参数字符串。

待加密原始串示例：

```text
e61384f551704865b11edb41d0a97d421764036549080apiapiapiOrderSn20251114buyNum1callbackUrlhttps://605d71f4.r5.cpolar.top/module-api/external/product/getProductInfonumber17636618110productId31
```

## MD5 加密

对拼接完成的原始字符串做 MD5 加密，得到最终 sign 签名值。（Java 代码示例）

```java
public static void testDemo(){
    String appId = "29cd9e0e496e48e9be755f928f500a81";//用户appId
    String appKey = "e61384f551704865b11edb41d0a97d42";//用户appKey
    Long timestamp = System.currentTimeMillis();
    String strTime=String.valueOf( timestamp) ;//当前时间戳
    System.out.println("时间戳："+strTime);

    JSONObject body = new JSONObject();//请求data对象
    body.put("productId", "31");
    body.put("number", "17636618110");
    body.put("buyNum", "1");
    body.put("apiOrderSn", "20251114");
    body.put("callbackUrl", "https://605d71f4.r5.cpolar.top/module-api/external/product/getProductInfo");
    body.put("api", "api");

    Map<String, Object> map = JSON.parseObject(JSON.toJSONString(body).getBytes(), Map.class);
    String md5Sign =SignUtils.createSignNew(map, appKey, strTime);
    System.out.println("用户签名加密串：" + md5Sign);
}
```

## java签名工具方法示例

### java签名生成方法

```java
public static String createSignNew(Map<String, Object> params, String appKey,String timestamp) {
    String signValue = "";
    StringBuilder sb = new StringBuilder();
    try {
        // 将参数以参数名的字典升序排序
        Map<String, Object> sortParams = new TreeMap<String, Object>(params);
        // 遍历排序的字典,并拼接"keyvalue"格式
        for (Map.Entry<String, Object> entry : sortParams.entrySet()) {
            Object key = entry.getKey();
            Object value = entry.getValue();
            if (!StringUtils.isEmpty(value))
                sb.append(key).append(value);
        }
        String stringSignTemp = appKey + timestamp + sb.toString();
        System.out.println("签名加密参数值："+stringSignTemp);
        signValue = DigestUtils.md5Hex(stringSignTemp);
        System.out.println("正确签名："+signValue);
    } catch (Exception e) {
        throw new ServiceException("错误,请检查参数");
    }
    return signValue;
}
```

## 业务接口列表

公共说明：

1. 请求方式：POST；Content-Type：application/json
2. 接口域名：{服务域名地址}，对接时替换为实际服务域名
3. 请求体固定包含：data(业务对象)、sign(签名)、timestamp(毫秒时间戳)、appId、appKey

## 1 产品列表

- 请求地址：https://{服务域名地址}/prod-api/module-api/external/product/pageList
- 请求方式：POST

### 请求 Body 示例

```json
{
  "data": {
    "pageNum": 1,
    "pageSize": 10,
    "productName":null,
    "productSn":null,
    "sourceType":null,
    "productType":null,
    "carrier":null,
    "status":null
  },
  "sign": "2b45e1fd8a3a2ca9462d435669abef86",
  "timestamp": 1764929609790,
  "appId": "62acafd74bfc4e4cb199d254a842a0a6",
  "appKey": "199761066f8b4d04b8b5c06fcf0523ea"
}
```

### 请求参数说明

| 参数名 | 示例值 | 参数类型 | 是否必填 | 参数描述 |
| --- | --- | --- | --- | --- |
| data | - | object | 是 | 业务参数对象 |
| data.pageNum | 1 | number | 是 | 分页参数 |
| data.pageSize | 10 | number | 是 | 每页数量 |
| data.productName | - | string | 否 | 商品名称 |
| data.productSn | - | string | 否 | 商品编号 |
| data.sourceType | - | string | 否 | 产品来源 |
| data.productType | - | string | 否 | 商品类型 |
| data.carrier | - | string | 否 | 运营商 |
| data.status | - | string | 否 | 状态（0：下架，1：上架） |
| sign | 5ea0eb01688e926c0e7989964e16b07b | string | 是 | 签名 |
| timestamp | 1763970302087 | number | 是 | 时间戳（毫秒） |
| appId | 29cd9e0e496e48e9be755f928f500a81 | string | 是 | 用户 appId |
| appKey | e61384f551704865b11edb41d0a97d42 | string | 是 | 用户 appKey |

### 成功响应示例 (200)

```json
{
    "total": 2,
    "rows": [
        {
            "id": 1,
            "productSn": "LX0001",
            "productName": "官方快充-移动50元",
            "categoryName": "官方快充",
            "productType": "1",
            "brandName": null,
            "carrier": "1",
            "price": "50.00",
            "denomination": "50.00",
            "productBrief": null,
            "mainImage": null,
            "sortOrder": 0,
            "sourceType": "2",
            "status": "1",
            "stock": 99999999
        },
        {
            "id": 2,
            "productSn": "LX0002",
            "productName": "官方快充-移动100元",
            "categoryName": "官方快充",
            "productType": "1",
            "brandName": null,
            "carrier": "1",
            "price": "100.00",
            "denomination": "100.00",
            "productBrief": null,
            "mainImage": null,
            "sortOrder": 0,
            "sourceType": "2",
            "status": "1",
            "stock": 9999999
        }
    ],
    "code": 200,
    "msg": "查询成功"
} 
```

## 2 产品详情

- 请求地址：https://{服务域名地址}/prod-api/module-api/external/product/getInfo
- 请求方式：POST

### 请求 Body 示例

```json
{
  "data": {
    "id":1
  },
  "sign": "1134f62fb46a2f37fece9212e31a8dcc",
  "timestamp": 1764929681853,
  "appId": "62acafd74bfc4e4cb199d254a842a0a6",
  "appKey": "199761066f8b4d04b8b5c06fcf0523ea"
}
```

### 请求参数说明

| 参数名 | 示例值 | 参数类型 | 是否必填 | 参数描述 |
| --- | --- | --- | --- | --- |
| data | - | object | 是 | 业务参数对象 |
| data.id | 31 | number | 是 | 商品 id |
| sign | d18bdc1dd1b8c7bee206106d87596d12 | string | 是 | 签名 |
| timestamp | 1763970440817 | number | 是 | 时间戳（毫秒） |
| appId | 29cd9e0e496e48e9be755f928f500a81 | string | 是 | 用户 appId |
| appKey | e61384f551704865b11edb41d0a97d42 | string | 是 | 用户 appKey |

### 成功响应示例 (200)

```json
{
    "code": 200,
    "msg": "操作成功",
    "data": {
        "id": 1,
        "productSn": "LX0001",
        "productName": "官方快充-移动50元",
        "categoryName": "官方快充",
        "productType": "1",
        "brandName": null,
        "carrier": "1",
        "price": "50.00",
        "denomination": "50.00",
        "productBrief": null,
        "mainImage": null,
        "sortOrder": 0,
        "sourceType": "2",
        "status": "1",
        "stock": 99999999
    }
} 
```

## 3 产品分类

- 请求地址：https://{服务域名地址}/prod-api/module-api/external/productCategory/treeList
- 请求方式：POST

### 请求 Body 示例

```json
{
  "data": {
    "categoryName": null
  },
  "sign": "2f0811f6671e7e8912b27af494b50819",
  "timestamp": 1764929783081,
  "appId": "62acafd74bfc4e4cb199d254a842a0a6",
  "appKey": "199761066f8b4d04b8b5c06fcf0523ea"
}
```

### 请求参数说明

| 参数名 | 示例值 | 参数类型 | 是否必填 | 参数描述 |
| --- | --- | --- | --- | --- |
| data | - | object | 是 | 业务参数对象 |
| data.categoryName | 联通 | string | 否 | 分类名称 |
| sign | ecc6dd950d5af438686ac4d3c734ab2c | string | 是 | 签名 |
| timestamp | 1763970753404 | number | 是 | 时间戳（毫秒） |
| appId | 29cd9e0e496e48e9be755f928f500a81 | string | 是 | 用户 appId |
| appKey | e61384f551704865b11edb41d0a97d42 | string | 是 | 用户 appKey |

### 成功响应示例 (200)

```json
{
    "code": 200,
    "msg": "操作成功",
    "data": [
        {
            "createDept": null,
            "createBy": null,
            "createTime": "2025-12-05 18:07:03",
            "updateBy": null,
            "updateTime": null,
            "id": 1,
            "parentId": 0,
            "categoryName": "话费",
            "sortOrder": 0,
            "status": 1,
            "iconUrl": null,
            "delFlag": null,
            "children": [
                {
                    "createDept": null,
                    "createBy": null,
                    "createTime": "2025-12-05 18:07:21",
                    "updateBy": null,
                    "updateTime": null,
                    "id": 2,
                    "parentId": 1,
                    "categoryName": "官方快充",
                    "sortOrder": 0,
                    "status": 1,
                    "iconUrl": null,
                    "delFlag": null,
                    "children": null
                },
                {
                    "createDept": null,
                    "createBy": null,
                    "createTime": "2025-12-05 18:07:40",
                    "updateBy": null,
                    "updateTime": null,
                    "id": 3,
                    "parentId": 1,
                    "categoryName": "框架直充",
                    "sortOrder": 0,
                    "status": 1,
                    "iconUrl": null,
                    "delFlag": null,
                    "children": null
                },
                {
                    "createDept": null,
                    "createBy": null,
                    "createTime": "2025-12-05 18:08:00",
                    "updateBy": null,
                    "updateTime": null,
                    "id": 4,
                    "parentId": 1,
                    "categoryName": "一级直营",
                    "sortOrder": 0,
                    "status": 1,
                    "iconUrl": null,
                    "delFlag": null,
                    "children": null
                }
            ]
        }
    ]
}
```

## 4 查询用户分类余额

- 请求地址：https://{服务域名地址}/prod-api/module-api/external/userCategoryBalance/balance
- 请求方式：POST

### 请求 Body 示例

```json
{
  "data": {
    "userId": 15,
    "categoryIds": null
  },
  "sign": "75d485640f464961c402b601b10add4c",
  "timestamp": 1764930066088,
  "appId": "62acafd74bfc4e4cb199d254a842a0a6",
  "appKey": "199761066f8b4d04b8b5c06fcf0523ea"
}
```

### 请求参数说明

| 参数名 | 示例值 | 参数类型 | 是否必填 | 参数描述 |
| --- | --- | --- | --- | --- |
| data | - | object | 是 | 业务参数对象 |
| data.userId | 1 | number | 是 | 用户 id |
| data.categoryIds | 34,35 | string | 是 | 分类 ids，多个逗号分隔 |
| sign | b9b53ccc899f7f577778476bd0c3deaa | string | 是 | 签名 |
| timestamp | 1763971809469 | number | 是 | 时间戳（毫秒） |
| appId | 29cd9e0e496e48e9be755f928f500a81 | string | 是 | 用户 appId |
| appKey | e61384f551704865b11edb41d0a97d42 | string | 是 | 用户 appKey |

### 成功响应示例 (200)

```json
{"code":200,"msg":"操作成功","data":"772333.00"}
```

## 5 外部下单接口

- 请求地址：https://{服务域名地址}/prod-api/module-api/external/order/createOrder
- 请求方式：POST

### 请求 Body 示例

```json
{
  "data": {
    "productId": 31,
    "number": 17636618110,
    "buyNum": 1,
    "apiOrderSn": "20251114",
    "callbackUrl": "https://605d71f4.r5.cpolar.top/module-api/external/product/getProductInfo",
    "api":"api"
  },
  "sign": "cb109f0bc4c93be8b85985a9cbc9bd1e",
  "timestamp": 1763974149213,
  "appId": "29cd9e0e496e48e9be755f928f500a81",
  "appKey": "e61384f551704865b11edb41d0a97d42"
}
```

### 请求参数说明

| 参数名 | 示例值 | 参数类型 | 是否必填 | 参数描述 |
| --- | --- | --- | --- | --- |
| data | - | object | 是 | 业务参数对象 |
| data.productId | 31 | number | 是 | 商品 id |
| data.number | 17636618110 | number | 是 | 手机号 |
| data.buyNum | 1 | number | 是 | 数量 |
| data.apiOrderSn | 20251114 | string | 是 | 外部订单编号（调用方唯一） |
| data.callbackUrl | https://xxx | string | 是 | 回调通知地址 |
| data.api | api | string | 是 | 固定参数，值为 api，表示外部下单 |
| sign | d7bf01a1eae331d98864a56a4fdfe31b | string | 是 | 签名 |
| timestamp | 1763689354703 | number | 是 | 时间戳（毫秒） |
| appId | 29cd9e0e496e48e9be755f928f500a81 | string | 是 | 用户 appId |
| appKey | e61384f551704865b11edb41d0a97d42 | string | 是 | 用户 appKey |

### 成功响应示例 (200)

```json
{
    "code": 200,
    "msg": "下单成功",
    "data": {
        "success": true,
        "orderNo": "20251124164921668611",
        "message": "下单成功",
        "orderId": 34668,
        "apiOrderSn": "20251114"
    }
} 
```

## 6 回调参数文档

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| orderSn | String | 平台内部订单号 |
| apiOrderSn | String | 商家外部订单号（下单时传入） |
| orderPrice | BigDecimal | 订单价格 |
| orderStatus | String | 订单状态：1-已支付；3-已完成；4-已取消；5-正在充值 |

### 回调重试规则

1. 调用方回调接口返回内容为success代表接收成功；
2. 如果返回不是success，服务端会进行重试：
   - 第 1 次失败：3 分钟后重试；
   - 第 2 次失败：5 分钟后重试；
   - 最多连续调用 5 次，5 次全部失败则停止推送。


---

## 我们的对接方式（驱动 `keda`）

> 以下是本平台的对接说明，不是上游原文。2026-12-08 接入。

- **和节点（驱动 `jiedian`，[docs/节点.md](节点.md)）是同一套平台**：接口路径、报文结构、签名算法、下单和回调字段、没有查单接口、回调不带签名都一样。驱动 `keda` 继承节点驱动，对接方式和结果判定表见 [docs/节点.md](节点.md) 最后一节，这里只写不同的地方。
- 接口参数：接口域名填 `https://o2o.8910.net`（不含 `/prod-api`）、`appId`、`appKey`；选填用户 ID（`userId`，查余额用）、余额分类 ID；**必填上游回调 IP**（对方发回调的服务器 IP，不在里面的回调一律拒收）；选填 `requestCode`。
- `requestCode`：文档列为公共参数，给了值 `2b12c52abc9f4ab8bba8b0d0a90fa2a5`，但没写放在哪、请求示例里也没有。后台填了就作为顶层字段（和 `appId` 同级）随每个请求发，不放进 `data`、不参与签名；不填不发。
- 供应商商品编码填上游商品 `id`（下单的 `productId`，不是 `productSn`），可以在后台从上游商品列表里选。
- 回调地址自动生成（`回调域名/notify/supplier/{供应商编码}`），每单随下单作为 `callbackUrl` 传过去。
- 结果：下单 `code=200` 且 `data.success=true` 受理；回调 `orderStatus` 3 成功、4 已取消判失败（订单已经成功的转异常人工处理，不退款）、1 / 5 处理中。没有查单接口，定时查单不发请求，一直没回调的订单超时后要人工到上游后台核实。

## 待和上游确认

1. `requestCode` 放在哪（顶层、`data` 里还是请求头），要不要参与签名。
2. 有没有查单接口（现在结果全靠回调）。
3. 回调从哪些 IP 发出（要填到「上游回调 IP」），能不能给回调加签名。
4. `4 已取消` 是否一定没到账、没扣款；有没有「已退款 / 返销」之类的状态。
5. 余额接口的 `userId`、`categoryIds` 填什么；产品列表 `carrier` 的取值。
6. 服务器出口 IP 要不要加白名单。
