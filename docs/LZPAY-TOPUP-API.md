# LZPAYAPIHX

## 订单充值

### 简要描述

- 话商下单接口，一单对应一个充值号码。请勿传输多个，如需多个号码请多次下单
- 签名算法，sign=md5(account+orderId+tel+product+price+timeout+notify+time+商户秘钥)

### 请求URL

- `{{url}}/api/public/mobile_topup_offer/upload`

### 请求方式

- POST

### 参数

```
{
  "account": "商户名称", //商户名称
  "orderId": "MF20250101123456789", //订单号
  "tel": "15011112222", //充值号码
  "product": "1", //充值产品
  "price": 100, //充值金额
  "timeout": "864000", //超时时间, 单位秒(必须符合充值产品要求)
  "notify": "你的充值回调地址", //回调地址(post json)
  "time": "123256678899", //时间戳(13位)
  "sign": "9a03f54c522c48de97727f28bb34dc351", //签名sign=md5(account+orderId+tel+product+price+timeout+notify+time+商户秘钥)
  "telname": "*伟", //机主姓名，选填，不参与签名
  "carrier": "联通", //运营商，选填，不参与签名
  "province": "广东", //手机号归属省份，选填，不参与签名
}
```

| 参数名 | 必选 | 类型 | 说明 |
| :---- | :--- | :------ | ----- |
| account | 是 | string | 商户号 |
| orderId | 是 | string | 订单号 |
| tel | 是 | string | 充值号码 |
| product | 是 | int\|string | 充值产品 |
| price | 是 | int\|string | 充值金额 |
| timeout | 是 | string | 超时时间(秒) |
| notify | 是 | string | 你的充值回调地址 |
| time | 是 | string | 时间戳(13位) |
| sign | 是 | string | 签名 |
| telname | 否 | string | 机主姓名，不参与签名 |
| carrier | 否 | string | 运营商，不参与签名 |
| province | 否 | string | 手机号归属省份，不参与签名 |

### 返回示例

```
  //成功
  {'success': True, 'code': 0, 'message': 'success', 'data': 'LZ2026030614255469797A6EB407A3CE'}

  //失败
  {'success': False, 'code': 1, 'message': '话单产品不存在', 'data': ''}
```

### 返回参数说明

| 参数名 | 类型 | 说明 |
| :----- | :----- | ----- |
| success | int | True成功 |
| code | int | 0成功 |
| message | string | 描述 |
| data | string | 平台订单号 |

---

## 充值回调

### 简要描述

- 当订单充值成功时，充值网关会向商户系统发起回调通知。如果商户系统没有正确返回，充值网关会延迟再次通知。商户接收到通知后，返回success字符串（小写字母），平台将不再通知；如果没有反馈，充值系统会每10s发送一次回调，共计重复发送5次回调，之后将不再主动发起通知。注意：商户收到通知需做幂等性处理，判断本地订单状态，防止重复充值。返回 success 则不再通知。
- 签名算法sign=md5(account+orderId+ptOrderNum+tel+product+price+status+arrival+time+商户秘钥)

### 请求URL

- ` 订单充值传的地址 `

### 请求方式

- POST

### 参数

```
{
	"account": "717b46d48", //商户号
	"orderId": "MF20250101123456789", //充值订单号
	"ptOrderNum": "SF665E440A29360AC715591F77", //平台订单号
	"tel": "15011112222", //充值号码
	"product": "AA", //充值产品
	"price": 100, //充值金额
	"offOrderNum": "T100P2584921731082172769", //官方流水号(不参与签名)
	"status": 2, //充值状态(0待充值，1充值中，2充值成功，3充值失败，4冻结中)
	"arrival": 2, //到账状态(0待到账，1到账中，2已到账，3已退款)
	"time": 1731082189163, //时间戳(13位)
	"sign": "9a03f54c522c48de97727f28bb34dc351", //签名算法  	sign=md5(account+orderId+ptOrderNum+tel+product+price+status+arrival+time+商户秘钥)
	"official_no": "110101100020260525011954499811"  //网厅官方流水号(非网厅订单这里为空串)
}
```

| 参数名 | 必选 | 类型 | 说明 |
| :---- | :--- | :----- | ----- |
| account | 是 | string | 商户号 |
| orderId | 是 | string | 订单号 |
| ptOrderNum | 是 | string | 平台订单号 |
| tel | 是 | string | 充值号码 |
| product | 是 | string | 充值产品 |
| price | int | string | 充值金额 |
| status | 是 | int | 充值状态(0待充值，1充值中，2充值成功，3充值失败，4冻结中) |
| arrival | 是 | int | 到账状态(0待到账，1到账中，2已到账，3已退款) |
| time | 是 | string | 时间戳(13位) |
| sign | 是 | string | 签名 |
| official_no | 是 | string | 网厅官方流水号, 不参与签名 |

### 返回示例

```
  "success"
```

### 返回参数说明

返回 "success" 字符

---

## 订单关闭

### 简要描述

- 签名算法：sign=md5(account+orderId+商户秘钥)

### 请求URL

- `{{url}}/api/public/mobile_topup_offer/revoke`

### 请求方式

- POST

### 参数

```
{
  "account": "717b46d48", //商户号
  "orderId": "MF20250101123456789", //订单号
  "sign": "9a03f54c522c48de97727f28bb34dc351" //签名算法sign=md5md5(account+orderId+商户秘钥)
}
```

| 参数名 | 必选 | 类型 | 说明 |
| :---- | :--- | :----- | ----- |
| account | 是 | string | 商户号 |
| orderId | 是 | string | 订单号 |
| sign | 是 | string | 签名 |

### 返回示例

```
  //成功
	 {
		"success": true, //操作是否成功
		"code": 0, //操作代码(0=成功，其他失败)
		"message": "操作成功", //提示信息(具体错误原因，例如：签名失败)
		"data": null //null
	}
  //失败
  {'success': False, 'code': 1, 'message': 'msg', 'data': ''}
```

### 返回参数说明

| 参数名 | 类型 | 说明 |
| :----- | :----- | ----- |
| success | int | True成功 |
| code | int | 0成功 |
| message | string | 描述 |

---

## 订单查询

### 简要描述

- 签名算法：sign=md5(account+orderId+商户秘钥)

### 请求URL

- `{{url}}/api/public/mobile_topup_offer/query`

### 请求方式

- POST

### 参数

```
{
  "account": "示例商户", //用户名
  "orderId": "MF20250101123456789", //订单号
  "sign": "9a03f54c522c48de97727f28bb34dc351" //签名算法sign=md5(account+orderId+商户秘钥)
}
```

| 参数名 | 必选 | 类型 | 说明 |
| :---- | :--- | :----- | ----- |
| account | 是 | string | 商户号 |
| orderId | 是 | string | 订单号 |
| sign | 是 | string | 签名 |

### 返回示例

```
//成功
{
	'error': 0,
	'msg': 'ok',
	'offer_status': 3,
	'notify_status': 2,
	'phone': '12717925382',
	'amount': '100',
	'carrier': '电信',
	'province': '四川',
	'paid_amount': '0',
	'rate': '0.03'
}
//失败
{'error': 1, 'msg': 'IP不在白名单中'}
```

### 返回参数说明

| 参数名 | 类型 | 说明 |
| :----- | :----- | ----- |
| error | int | 0:成功, 其他失败 |
| msg | String | 消息 |
| offer_status | int | 话单状态 0:待充值 1:充值中 2:已完成 3:已退回 |
| notify_status | int | 通知状态 0:待通知 1:已通知 2:已回调 |
| phone | String | 订单手机号 |
| amount | String | 订单金额 |
| carrier | String | 运营商 |
| province | String | 归属地省份 |
| paid_amount | String | 已支付金额 |
| rate | String | 费率 |

---

## 我们的对接方式（驱动 `lzpay`）

> 以下是本平台的对接说明，不是上游原文。2026-12-12 接入。

- 接口参数：接口地址（即文档里的 `{{url}}`，不含 `/api/public`）、商户号 `account`、商户秘钥、**超时时间（秒，必填）**：要符合充值产品要求（文档示例 `864000`）；不填的话下单直接判失败、换下一家。
- 回调地址自动生成（`回调域名/notify/supplier/{供应商编码}`），每单随下单作为 `notify` 传过去。
- 用下单、查单、订单关闭（撤单）、回调；上游没有余额和商品列表接口，供应商商品编码要手填上游的充值产品编号。
- 字段对应：`orderId` = 提交单号 `attempt_no`，`tel` = 手机号，`product` = 供应商商品编码，`price` = 面值（整数），`timeout` = 后台配的超时秒数，`time` = 13 位毫秒时间戳；`telname`、`carrier`、`province` 选填，不传。下单返回的 `data`（回调里的 `ptOrderNum`）存为供应商订单号；成功时 `official_no`（没有就用 `offOrderNum`）记进提交记录的说明。
- 全部接口 POST JSON。签名：按文档规定的字段顺序**直接拼接值**（没有分隔符），末尾拼商户秘钥，md5 小写；原始报文里不记签名。
- 回调：POST JSON，按 `account+orderId+ptOrderNum+tel+product+price+status+arrival+time+秘钥` 验签（数字按报文原样，如 `100.50` 不会变成 `100.5`），核对 `account`，通过回 `success`；验签不过回 `fail`（HTTP 400）。
- 文档的返回示例是 Python 写法（单引号、`True` / `False` / `None`），标准 JSON 解析不了时会按这个转换后再解析。

| 情况 | 结果 |
|---|---|
| 下单 `code=0`（`success=true`） | 受理，处理中，等回调 / 查单 |
| 下单其他 `code`（如「话单产品不存在」） | 失败，换下一个供应商 |
| 下单失败但提示「重复 / 已存在」 | 处理中（上游已有这笔单，不能判失败） |
| 下单 HTTP 不是 200、网络超时、返回无法解析 | 立即转异常订单并标为人工处理单（见 docs/project.md 2.5） |
| 回调 `status=2` 且 `arrival=2` | 成功 |
| 回调 `arrival=3` 已退款、`status=3` 充值失败 | 订单还在处理中：失败（换下一家 / 全部失败退款）；订单已经成功：不退款，转异常订单并标为人工处理单 |
| 回调 `status` 0 待充值 / 1 充值中 / 4 冻结中，或充值成功但 `arrival` 0 / 1 未到账 | 处理中 |
| 查单 `offer_status=2` 已完成 | 成功；已支付金额大于 0 且小于订单金额时按处理中留给人工核对 |
| 查单 `offer_status=3` 已退回 | 同回调「已退款」 |
| 查单 `offer_status` 0 / 1 | 处理中 |
| 查单 `error` 不是 0、没拿到返回 | 处理中，只记录 |
| 订单关闭 `code=0` | 撤单受理，结果以查单 / 回调为准 |
| 订单关闭其他 `code` | 撤单被拒 |

## 待和上游确认

1. 下单失败（`code` 不是 0）是否一定没建单、没扣款；订单号重复时返回什么。
2. 超时时间各充值产品的要求（现在所有商品用同一个超时秒数）。
3. 查单查不到订单时返回什么（现在只记录）。
4. `paid_amount`（已支付金额）的含义：已完成的单是否一定等于订单金额；部分到账怎么结算。
5. 「冻结中」是什么情况、最后会变成什么状态。
6. 返回到底是标准 JSON 还是文档示例那样的写法；服务器出口 IP 要不要加白名单。
