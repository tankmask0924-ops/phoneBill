# 多宝鱼Turbot · API 接口文档

签名协议版本 v1 · 基础路径 /api/public/v1

## 接口文档

### <span style="background:#fef3c7;color:#b45309;font-weight:bold;padding:0 4px;border-radius:4px">POST</span> `/api/public/v1/orders` — 创建订单（external_order_no 幂等）

#### 下单

创建订单（external_order_no 幂等）

> **⚠️ 重要提示**
>
> **HTTP 200 + code=OK** 只表示系统已接受本次下单请求，并返回当前订单状态。
>
>
> **这不等于充值已经成功**；订单最终是否成功，请以后续查单或状态回调中的 `status` 为准。

用于客户系统发起充值订单，请求必须带签名字段。

#### 请求字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| user_id | string | 必填 | 接入用户 ID |
| timestamp | string | 必填 | Unix 秒 |
| nonce | string | 必填 | 一次性随机串, 16~64位长度之间 |
| external_order_no | string | 必填 | 客户订单号（幂等键） |
| external_user_id | string | 选填 | 客户用户标识；选填，但只要该 key 出现在请求 JSON 中，就必须按原值参与签名；若传空字符串，后续回调会原样透传空字符串 |
| customer_product_code | string | 必填 | 客户商品编码 |
| target | string | 必填 | 充值目标账号 |
| notify_url | string | 选填 | 状态回调地址；为空表示不接收回调、需自行查单；若传则仅支持 http/https，且禁止 query/userinfo；参与下单签名时按 URL encode 后写入 canonical_body，请求 JSON 里仍填写原始 URL |
| ext | object<string,string> | 选填 | 订单扩展字段；一级对象，key 需 snake_case，value 必须是字符串；不参与签名但参与幂等 |
| signature | string | 必填 | HMAC-SHA256 小写 hex |

#### 响应字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| order_no | string | 必填 | 平台订单号 |
| external_order_no | string | 必填 | 客户订单号 |
| external_user_id | string | 必填 | 客户用户标识；下单未传时为空字符串 |
| customer_product_code | string | 必填 | 服务端确认后的客户商品编码 |
| status | string | 必填 | 订单当前状态：PENDING/PROCESSING=处理中，SUCCESS=成功，FAILED/CANCELLED=失败或已取消，CHARGEBACK/REFUNDED=已冲正或已退款 |
| user_id | string | 必填 | 签名用户 ID |
| idempotency_hit | boolean | 必填 | 是否命中幂等 |

#### 接口错误码

| HTTP | 错误码 | 说明 |
| --- | --- | --- |
| 400 | INVALID_REQUEST | 缺少必要字段 / 商品不可用或未授权 / 用户下单开关关闭 / 余额或在途限制不足 / target、手机号、运营商或地区限制不合法 / notify_url 不合法 / ext 结构不合法 |
| 409 | IDEMPOTENCY_CONFLICT | 同一账号下同 external_order_no 但关键字段冲突 |

#### 业务约束

- HTTP 200 + code=OK = 下单接口调用成功；HTTP 非 200 = 下单接口调用失败，应按错误码处理
- external_order_no 在「同一个 user_id（即同一个账号）」范围内唯一：同一账号下同 external_order_no 仅允许一张订单；不同账号（同租户或跨租户）可以各自使用相同的 external_order_no
- external_order_no 一经占用永久占用：订单表无软删除，撤单/失败也不会释放该单号，同一个账号内不可复用
- external_order_no 的重复判定使用 MySQL utf8mb4_unicode_ci 排序规则，即大小写与尾随空格不敏感（ABC 与 abc、'X ' 与 'X' 视为同一单号），不是精确字节匹配
- 重复请求且语义一致时返回原订单并标记 idempotency_hit=true
- 幂等冲突判断比较 user_id / customer_product_code / target / ext（按 key 排序后的稳定 JSON）；external_user_id 与 notify_url 不参与冲突键计算
- 同一账号下同 external_order_no 的幂等重放不会覆盖首单已保存的 external_user_id 与 notify_url；如需修改这两个字段，请使用新的 external_order_no
- ext 永远不参与签名；即使 ext 改变，签名串也不会包含 ext
- ext 是未签名输入，但会被结构校验并落库留痕；建议调用方在业务侧自行校验
- 新创建订单通常返回 status=PENDING；命中幂等时，会返回该订单当前真实状态
- 下单返回的 status 只表示当前状态，不表示最终结果；只有 status=SUCCESS 才能视为订单成功
- status=FAILED/CANCELLED 可直接视为订单失败；status=CHARGEBACK/REFUNDED 表示订单曾成功但后续被冲正或退款
- status=PENDING/PROCESSING 表示仍在处理中，不能按成功或失败提前结论
- 渠道 PLACE 下单由后台异步执行；系统侧发起 PLACE/QUERY 等渠道 HTTP 请求的默认超时为 90 秒，渠道实例或接口单独配置 timeout_ms 时以配置为准
- 选填字段是否参与签名，取决于该字段是否实际出现在请求 JSON 顶层；“非必填”不等于“传了也可以不签”
- notify_url 若出现在请求 JSON 顶层，必须参与签名；计算 canonical_body 时需要 URL encode，JSON 请求体不要预编码
- 下单未传 notify_url 时，本单不会触发状态回调；需要由客户系统主动查单确认最终状态
- notify_url 支持 http/https，禁止 query/userinfo

#### 请求示例

```json
{
  "user_id": "01JUSER...",
  "timestamp": "1760000000",
  "nonce": "0dff4b4c2b8e4f40a4b7",
  "external_order_no": "C202603080001",
  "external_user_id": "client-user-1001",
  "customer_product_code": "HF100-CNY",
  "target": "13800138000",
  "notify_url": "http://client.example.com/callback/order",
  "ext": {
    "area": "广东"
  },
  "signature": "ab12cd..."
}
```

#### 响应示例

```json
{
  "code": "OK",
  "message": "success",
  "request_id": "01J...",
  "data": {
    "order_no": "20260308000001",
    "external_order_no": "C202603080001",
    "external_user_id": "client-user-1001",
    "customer_product_code": "HF100-CNY",
    "status": "PENDING",
    "user_id": "01JUSER...",
    "idempotency_hit": false
  }
}
```

### <span style="background:#fef3c7;color:#b45309;font-weight:bold;padding:0 4px;border-radius:4px">POST</span> `/api/public/v1/orders/query` — 按 order_no 或 external_order_no 查询订单

#### 查单

按 order_no 或 external_order_no 查询订单

> **⚠️ 重要提示**
>
> **HTTP 200 + code=OK** 表示查单请求成功，且订单存在并属于当前签名用户。
>
>
> 对接时判断订单结果，应该直接看返回里的 `status`；这比猜测“下单是否已经成功”可靠得多。

order_no 与 external_order_no 必须二选一。

#### 请求字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| user_id | string | 必填 | 接入用户 ID |
| timestamp | string | 必填 | Unix 秒 |
| nonce | string | 必填 | 一次性随机串, 16~64位长度之间 |
| order_no | string | 选填 | 平台订单号 |
| external_order_no | string | 选填 | 客户订单号 |
| signature | string | 必填 | HMAC-SHA256 小写 hex |

#### 响应字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| order_no | string | 必填 | 平台订单号 |
| external_order_no | string | 必填 | 客户订单号 |
| external_user_id | string | 必填 | 客户用户标识；下单未传时为空字符串 |
| status | string | 必填 | 订单当前状态：PENDING/PROCESSING=处理中，SUCCESS=成功，FAILED/CANCELLED=失败或已取消，CHARGEBACK/REFUNDED=已冲正或已退款 |
| user_id | string | 必填 | 签名用户 ID |
| target | string | 必填 | 下单目标，如手机号 |
| customer_product_code | string | 必填 | 客户商品编码 |
| product_name | string | 必填 | 商品名称 |
| face_value | string(decimal) | 必填 | 面值 |
| sale_amount | string(decimal) | 必填 | 销售金额 |
| channel_order_no | string | 必填 | 渠道订单号；未取到时为空字符串 |
| serial_no | string | 必填 | 渠道流水号；未取到时为空字符串 |
| created_at | string(date-time) | 必填 | 订单创建时间，RFC3339 |
| updated_at | string(date-time) | 必填 | 订单最近更新时间，RFC3339 |
| finalized_at | string/null | 选填 | 终态时间；当前仅 SUCCESS/FAILED/CANCELLED/REFUNDED 返回非 null，CHARGEBACK/PENDING/PROCESSING 返回 null；判断订单结果请以 status 为准 |

#### 接口错误码

| HTTP | 错误码 | 说明 |
| --- | --- | --- |
| 400 | INVALID_REQUEST | order_no 与 external_order_no 未按规则填写 |
| 404 | ORDER_NOT_FOUND | 订单不存在或无权限 |

#### 业务约束

- HTTP 200 + code=OK = 查单成功；HTTP 404 ORDER_NOT_FOUND = 订单不存在、无权限，或查询键不属于当前用户
- order_no 与 external_order_no 必须二选一
- 仅可查询当前签名用户自身订单
- status=SUCCESS 表示订单成功；status=FAILED/CANCELLED 表示订单失败或已取消
- status=CHARGEBACK/REFUNDED 表示订单曾成功，但后续发生冲正或退款
- status=PENDING/PROCESSING 表示订单仍在处理中，不能视为最终成功或失败
- finalized_at 非 null 时，表示订单已经进入可结算终态；当前非 null 状态集合为 SUCCESS/FAILED/CANCELLED/REFUNDED，CHARGEBACK 需直接以 status 判断

#### 请求示例

```json
{
  "user_id": "01JUSER...",
  "timestamp": "1760000000",
  "nonce": "0dff4b4c2b8e4f40a4b7",
  "external_order_no": "C202603080001",
  "signature": "ab12cd..."
}
```

#### 响应示例

```json
{
  "code": "OK",
  "message": "success",
  "request_id": "01J...",
  "data": {
    "order_no": "20260308000001",
    "external_order_no": "C202603080001",
    "external_user_id": "client-user-1001",
    "status": "SUCCESS",
    "user_id": "01JUSER...",
    "target": "13800138000",
    "customer_product_code": "HF100-CNY",
    "product_name": "全国移动 100 元",
    "face_value": "100.000000",
    "sale_amount": "98.500000",
    "channel_order_no": "CH20260308000001",
    "serial_no": "SER20260308000001",
    "created_at": "2026-03-08T12:00:00Z",
    "updated_at": "2026-03-08T12:01:01Z",
    "finalized_at": "2026-03-08T12:01:01Z"
  }
}
```

### <span style="background:#fef3c7;color:#b45309;font-weight:bold;padding:0 4px;border-radius:4px">POST</span> `/api/public/v1/orders/cancel` — 发起撤单请求

#### 撤单

发起撤单请求

> **⚠️ 重要提示**
>
> **参数缺失（order_no/external_order_no 未按规则填写）与订单不存在（或无权限）仍返回业务错误**，这两类属于对接错误，便于调用方排查对接问题。
>
>
> **其余撤单业务结果（状态不可撤、渠道拒绝等）统一返回 HTTP 200 + code=OK**，业务失败不体现在 HTTP 状态码上；响应 message 统一为“撤单请求已受理，最终结果等待回调”，最终结果以回调通知或查询接口为准。
>
>
> 真正表示订单已取消的字段是 `status=CANCELLED`；`cancel_status` 只表示这次撤单请求的处理结果。

支持按 order_no 或 external_order_no 发起撤单，且两者必须二选一。

#### 请求字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| user_id | string | 必填 | 接入用户 ID |
| timestamp | string | 必填 | Unix 秒 |
| nonce | string | 必填 | 一次性随机串, 16~64位长度之间 |
| order_no | string | 选填 | 平台订单号 |
| external_order_no | string | 选填 | 客户订单号 |
| reason | string | 选填 | 调用方撤单原因（建议填写，用于日志与审计） |
| signature | string | 必填 | HMAC-SHA256 小写 hex |

#### 响应字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| order_no | string | 选填 | 平台订单号；未能定位订单时为空 |
| status | string | 选填 | 订单真实主状态；只有 status=CANCELLED 才表示订单已取消 |
| cancel_status | string(enum:DONE/ACCEPTED/REJECTED) | 选填 | 撤单请求处理结果：DONE=已完成撤单或订单本来就已取消，ACCEPTED=已受理撤单请求但未进入最终取消态，REJECTED=本次撤单被拒绝（最终仍以回调或查单为准） |
| message | string | 选填 | 撤单处理结果说明；最终结果以回调或查询接口为准 |
| reason | string | 选填 | 系统侧处理原因码 |

#### 接口错误码

| HTTP | 错误码 | 说明 |
| --- | --- | --- |
| 400 | INVALID_REQUEST | order_no 与 external_order_no 未按规则填写 |
| 404 | ORDER_NOT_FOUND | 订单不存在或无权限 |

#### 业务约束

- order_no 与 external_order_no 必须二选一；未按规则填写返回 400 INVALID_REQUEST，订单不存在或无权限返回 404 ORDER_NOT_FOUND——这两类属于对接错误，说明对接尚未打通
- 除上述两类对接错误外，撤单业务结果（状态不可撤、渠道拒绝、内部错误等）统一返回 HTTP 200 + code=OK，业务失败不体现在 HTTP 状态码与 code 上，失败原因仅记录服务端日志
- status 表示订单主状态；cancel_status 仅表示撤单请求处理结果，二者语义必须分离
- PENDING 本地直接取消：status=CANCELLED, cancel_status=DONE
- cancel_status=DONE 时，可直接理解为这次撤单已经落成，订单当前应为 CANCELLED，或订单本来就已是 CANCELLED
- PROCESSING 且支持渠道 CANCEL：成功受理返回 status=PROCESSING, cancel_status=ACCEPTED，最终是否 CANCELLED 需等待后续回调推进
- cancel_status=ACCEPTED 时，只能理解为“撤单请求已发出并被受理”；这不是最终成功，必须继续查单或等回调确认是否进入 CANCELLED
- PROCESSING 订单发起渠道 CANCEL 时同样使用渠道 HTTP 默认超时 90 秒，渠道实例或接口单独配置 timeout_ms 时以配置为准
- PROCESSING 但渠道不支持 CANCEL，或订单已处于 SUCCESS/FAILED/REFUNDED/CHARGEBACK 等不可撤状态时，仍返回 HTTP 200 + cancel_status=REJECTED，最终结果以回调或查询接口为准
- 已 CANCELLED 订单重复撤单按幂等成功返回 cancel_status=DONE
- 签名/鉴权类公共错误（见公共错误码）始终按对应 HTTP 状态返回

#### 请求示例

```json
{
  "user_id": "01JUSER...",
  "timestamp": "1760000000",
  "nonce": "0dff4b4c2b8e4f40a4b7",
  "external_order_no": "C202603080001",
  "reason": "user_requested_cancel",
  "signature": "ab12cd..."
}
```

#### 响应示例

```json
{
  "code": "OK",
  "message": "撤单请求已受理，最终结果等待回调",
  "request_id": "01J...",
  "data": {
    "order_no": "20260308000001",
    "status": "PROCESSING",
    "cancel_status": "ACCEPTED",
    "message": "撤单请求已受理",
    "reason": "runtime_cancel_sent"
  }
}
```

### <span style="background:#fef3c7;color:#b45309;font-weight:bold;padding:0 4px;border-radius:4px">POST</span> `/api/public/v1/account/info` — 查询账户余额、授信和签名状态

#### 账户信息

查询账户余额、授信和签名状态

用于联调签名和账户可用性。

#### 请求字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| user_id | string | 必填 | 接入用户 ID |
| timestamp | string | 必填 | Unix 秒 |
| nonce | string | 必填 | 一次性随机串, 16~64位长度之间 |
| signature | string | 必填 | HMAC-SHA256 小写 hex |

#### 响应字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| user_id | string | 必填 | 签名用户 ID |
| balance | string(decimal) | 必填 | 余额 |
| credit_limit | string(decimal) | 必填 | 授信额度 |
| frozen_balance | string(decimal) | 必填 | 冻结金额 |
| available_amount | string(decimal) | 必填 | 可用额度 |
| currency | string | 必填 | 币种，当前固定为 CNY |
| api_sign_enabled | boolean | 必填 | 签名开关状态 |
| api_secret_exists | boolean | 必填 | 是否已生成 API 密钥 |

#### 接口错误码

| HTTP | 错误码 | 说明 |
| --- | --- | --- |
| 403 | USER_DISABLED | 用户不可用 |
| 404 | USER_NOT_FOUND | 用户不存在 |

#### 业务约束

- available_amount = balance + credit_limit - frozen_balance

#### 请求示例

```json
{
  "user_id": "01JUSER...",
  "timestamp": "1760000000",
  "nonce": "0dff4b4c2b8e4f40a4b7",
  "signature": "ab12cd..."
}
```

#### 响应示例

```json
{
  "code": "OK",
  "message": "success",
  "request_id": "01J...",
  "data": {
    "user_id": "01JUSER...",
    "balance": "100.000000",
    "credit_limit": "50.000000",
    "frozen_balance": "0",
    "available_amount": "150.000000",
    "currency": "CNY",
    "api_sign_enabled": true,
    "api_secret_exists": true
  }
}
```

## 回调文档

### 回调机制总览

订单进入可投递状态后，由系统 POST 到下单时提供的 notify_url。

#### 可通知状态

SUCCESS / FAILED / CANCELLED / CHARGEBACK / REFUNDED

不发送 PENDING/PROCESSING 状态

#### ACK 规则

HTTP 200 且 body（去首尾空白）等于 `success`（大小写不敏感）

ACK 失败会重试：默认 HTTP 超时 90 秒，最多 8 次业务重试，间隔 1m/5m/15m/30m/1h/2h/6h/12h。

#### PATH 规则

回调签名中的 PATH 取 notify_url 的路径部分（不含 scheme、host、query）。若路径为空则使用 `/`

下单时的 notify_url 禁止携带 query/userinfo；如需透传业务标识，请放在 path 或订单 ext / external_order_no 中。

### <span style="background:#fef3c7;color:#b45309;font-weight:bold;padding:0 4px;border-radius:4px">POST</span> `{notify_url}` — 订单进入可投递状态时由我方 POST 到下单时提供的 notify_url

#### 我方回调客户

订单进入可投递状态时由我方 POST 到下单时提供的 notify_url

> **⚠️ 重要提示**
>
> **核心机制：** `status` 才是订单状态事实；HTTP 200 只表示我方成功把请求发到你的服务。
>
>
> 真正决定这次投递是否被我方视为成功的是：你返回的 ACK 是否满足规则。
>
>
> **签名注意：** 回调里的 `PATH` 不是完整 URL，而是 `notify_url` 的路径部分。比如 `https://client.example.com/callback/order` 参与签名的 `PATH` 是 `/callback/order`。下单时的 `notify_url` 禁止携带 query。

回调请求同样按 v1 规则签名，客户系统必须按 ACK 规则应答。

#### 请求字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| user_id | string | 必填 | 签名所属用户 ID |
| event | string | 必填 | 固定 ORDER_STATUS_CHANGED |
| event_id | string | 必填 | 事件唯一 ID |
| order_no | string | 必填 | 平台订单号 |
| external_order_no | string | 必填 | 客户订单号 |
| external_user_id | string | 必填 | 客户用户标识；下单时原样透传，可能为空字符串 |
| status | string(enum:SUCCESS/FAILED/CANCELLED/CHARGEBACK/REFUNDED) | 必填 | 订单状态：SUCCESS=成功，FAILED/CANCELLED=失败终态，CHARGEBACK/REFUNDED=成功后被冲正或退款 |
| target | string | 必填 | 下单目标，如手机号 |
| customer_product_code | string | 必填 | 客户商品编码；未取到时可能为空字符串 |
| channel_order_no | string | 必填 | 渠道订单号；未取到时可能为空字符串 |
| serial_no | string | 必填 | 渠道流水号；未取到时可能为空字符串 |
| message | string | 必填 | 状态简述：success/failed/cancelled/chargeback/refunded |
| occurred_at | string(date-time) | 必填 | 事件发生时间，RFC3339 UTC |
| request_id | string | 必填 | 请求链路 ID；未取到时可能为空字符串 |
| timestamp | string | 必填 | Unix 秒 |
| nonce | string | 必填 | 一次性随机串, 16~64位长度之间 |
| signature | string | 必填 | HMAC-SHA256 小写 hex |

#### 响应字段

| 字段名 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| HTTP 200 + body=success | ack | 必填 | 仅当 HTTP 状态码为 200，且响应体去首尾空白后等于 success（大小写不敏感）时，才视为 ACK 成功 |

#### 业务约束

- notify_url 来自下单请求；我方会按该 URL 发起 POST
- notify_url 仅支持 http/https，禁止 query/userinfo；如需透传业务标识，请放在 path 或订单 ext / external_order_no 中
- 回调仅在 SUCCESS/FAILED/CANCELLED/CHARGEBACK/REFUNDED 这些状态触发，不发送 PENDING/PROCESSING
- status=SUCCESS 才表示订单成功；status=FAILED/CANCELLED 可视为失败终态
- status=CHARGEBACK/REFUNDED 表示订单曾成功，但后续发生冲正或退款，不能继续按成功态持有
- 签名 PATH 取 notify_url 的路径部分，不含 scheme、host、query；若路径为空则使用 /
- ACK 不符合规则会进入重试队列；默认 HTTP 超时 90 秒，最多 8 次业务重试，回退间隔为 1m/5m/15m/30m/1h/2h/6h/12h

> **ACK 规则**
>
> HTTP 200 且 body 去首尾空白后等于 success（大小写不敏感）

#### 请求示例

```json
{
  "user_id": "01JUSER...",
  "event": "ORDER_STATUS_CHANGED",
  "event_id": "01JEVT...",
  "order_no": "20260308000001",
  "external_order_no": "C202603080001",
  "external_user_id": "client-user-1001",
  "status": "SUCCESS",
  "target": "13800138000",
  "customer_product_code": "HF100-CNY",
  "channel_order_no": "CH20260308000001",
  "serial_no": "SER20260308000001",
  "message": "success",
  "occurred_at": "2026-03-08T12:00:00Z",
  "request_id": "01JREQ...",
  "timestamp": "1760000200",
  "nonce": "1a2b3c4d5e6f7g8h",
  "signature": "ab12cd..."
}
```

#### 响应示例

```json
success
```

## 签名说明

### 签名协议

公共业务 API 采用 body 签名模式。除 `ext` 外，顶层字段是否参与签名取决于该字段是否实际出现在请求 JSON 中；`ext` 是特例，永远不参与签名。所有参与签名的 key/value 都必须先做 RFC3986 URL encode，`notify_url` 也不例外。

#### 规则清单

1. 固定鉴权字段：user_id、timestamp、nonce、signature
2. 仅支持 POST；URL 不允许 query
3. body 必须是一级 JSON 对象；顶层除 ext 外都必须是字符串
4. ext 可选；若传必须是一级对象，key 需 snake_case，value 必须是字符串
5. 选填字段不是“可忽略签名字段”；例如 external_user_id、notify_url 只要出现在 JSON 顶层，就必须按原值参与签名
6. ext 不参与签名；无论是否传 ext，都不会进入 canonical_body
7. 开放中心测试中心的下单测试会始终携带 external_user_id 字段；未填写时也会按 external_user_id= 参与 canonical_body
8. 如果客户系统不是走开放中心测试中心，而是自行直连公共 API，则只有请求 body 实际带上 external_user_id 时，它才参与签名
9. signature 字段本身不参与签名
10. 未约定的顶层字符串字段也会参与签名，但业务处理会忽略；建议调用方不要传未在接口文档中声明的字段
11. canonical_body 规则：key ASCII 升序、key 与 value 都做 RFC3986 URL encode，再按 k=v&k2=v2 拼接
12. 下单传 notify_url 时，签名串里的 notify_url 值必须 URL encode，例如 http://client.example.com/callback/order 参与 canonical_body 时是 notify_url=http%3A%2F%2Fclient.example.com%2Fcallback%2Forder
13. 请求 JSON 中的 notify_url 仍填写原始 URL，不要预先写成 http%3A%2F%2F...；编码只发生在 canonical_body 计算阶段
14. signing_string = METHOD + "\n" + PATH + "\n" + canonical_body
15. signature = lower(hex(hmac_sha256(secret, signing_string)))
16. timestamp 允许偏差 ±300s；nonce 长度 16-64

#### canonical_body 示例

```text
customer_product_code=HF100-CNY&external_order_no=C202603080001&external_user_id=client-user-1001&nonce=0dff4b4c2b8e4f40a4b7&notify_url=http%3A%2F%2Fclient.example.com%2Fcallback%2Forder&target=13800138000&timestamp=1760000000&user_id=01JUSER...
```

#### signing_string 示例

```text
POST
/api/public/v1/orders
customer_product_code=HF100-CNY&external_order_no=C202603080001&external_user_id=client-user-1001&nonce=0dff4b4c2b8e4f40a4b7&notify_url=http%3A%2F%2Fclient.example.com%2Fcallback%2Forder&target=13800138000&timestamp=1760000000&user_id=01JUSER...
```

> <span style="color:#dc2626;font-weight:bold">常见签名失败原因</span>
>
> - <span style="color:#dc2626">body 顶层出现非字符串字段（除 ext 外），或把 timestamp 写成数字/布尔值，导致请求被拒绝</span>
> - <span style="color:#dc2626">ext 不是一级对象，或 ext 的 key 不是 snake_case，或 ext.value 不是字符串</span>
> - <span style="color:#dc2626">把 external_user_id / notify_url 当成“非必填所以不用签”；请求 body 明明带了这个字段，却没有参与 canonical_body</span>
> - <span style="color:#dc2626">下单签名时把 notify_url 原样拼进 canonical_body，漏掉 URL encode（:、/ 必须分别编码为 %3A、%2F）</span>
> - <span style="color:#dc2626">请求 JSON 里把 notify_url 预先 URL encode，导致服务端保存的回调地址不再是可请求的原始 URL</span>
> - <span style="color:#dc2626">把 ext 错误加入 canonical_body，导致签名与服务端不一致</span>
> - <span style="color:#dc2626">自行实现客户端时，external_user_id 传了空字符串，却又把它当成“未传字段”从 canonical_body 中删掉</span>
> - <span style="color:#dc2626">请求体带了未约定字段，但签名计算时漏掉该字段</span>
> - <span style="color:#dc2626">timestamp 非 Unix 秒字符串，或超出 ±300s</span>
> - <span style="color:#dc2626">PATH 大小写、斜杠、版本号不一致，或误把完整 URL / query 放进 PATH</span>
> - <span style="color:#dc2626">请求 URL 携带 query，或误用 GET / 表单方式调用公共 API</span>
> - <span style="color:#dc2626">nonce 重复使用</span>
> - <span style="color:#dc2626">将 signature 字段错误参与签名计算</span>

### 语言示例

#### PHP

```php
<?php
$body = [
  "user_id" => "01JUSER...",
  "timestamp" => strval(time()),
  "nonce" => bin2hex(random_bytes(12)),
  "external_order_no" => "C202603080001",
  "external_user_id" => "client-user-1001",
  "customer_product_code" => "HF100-CNY",
  "target" => "13800138000",
  "notify_url" => "http://client.example.com/callback/order"
];

$canonicalFields = $body;
unset($canonicalFields["signature"], $canonicalFields["ext"]);
ksort($canonicalFields, SORT_STRING);
$pairs = [];
foreach ($canonicalFields as $k => $v) {
  // rawurlencode 会把 notify_url 编码为 http%3A%2F%2F...
  $pairs[] = rawurlencode($k) . "=" . rawurlencode((string)$v);
}
$canonical = implode("&", $pairs);
$signing = "POST\n/api/public/v1/orders\n" . $canonical;
$signature = hash_hmac("sha256", $signing, $secret);
$body["signature"] = strtolower($signature);
```

#### Java

```java
Map<String, String> body = new HashMap<>();
body.put("user_id", "01JUSER...");
body.put("timestamp", String.valueOf(Instant.now().getEpochSecond()));
body.put("nonce", UUID.randomUUID().toString().replace("-", ""));
body.put("external_order_no", "C202603080001");
body.put("external_user_id", "client-user-1001");
body.put("customer_product_code", "HF100-CNY");
body.put("target", "13800138000");
body.put("notify_url", "http://client.example.com/callback/order");
String canonical = body.entrySet().stream()
  .filter(e -> !"signature".equals(e.getKey()))
  .sorted(Map.Entry.comparingByKey())
  // rfc3986 需要按 UTF-8 URL encode，notify_url 会变成 http%3A%2F%2F...
  .map(e -> rfc3986(e.getKey()) + "=" + rfc3986(e.getValue()))
  .collect(Collectors.joining("&"));
String signing = "POST\n/api/public/v1/orders\n" + canonical;
String signature = hmacSha256Hex(secret, signing).toLowerCase();
```

#### Python

```python
import hashlib
import hmac
import json
import time
import urllib.parse
import uuid

def rfc3986(value: str) -> str:
    return urllib.parse.quote(value, safe="-_.~")

body = {
    "user_id": "01JUSER...",
    "timestamp": str(int(time.time())),
    "nonce": uuid.uuid4().hex[:24],
    "external_order_no": "C202603080001",
    "external_user_id": "client-user-1001",
    "customer_product_code": "HF100-CNY",
    "target": "13800138000",
    "notify_url": "http://client.example.com/callback/order",
}

canonical_fields = {
    k: v for k, v in body.items()
    if k not in ("signature", "ext")
}
canonical = "&".join(
    # urllib.parse.quote 会把 notify_url 编码为 http%3A%2F%2F...
    f"{rfc3986(k)}={rfc3986(v)}"
    for k, v in sorted(canonical_fields.items())
)
signing = f"POST\n/api/public/v1/orders\n{canonical}"
body["signature"] = hmac.new(
    secret.encode("utf-8"),
    signing.encode("utf-8"),
    hashlib.sha256,
).hexdigest().lower()

print(json.dumps(body, ensure_ascii=False))
```

#### Go

```go
body := map[string]string{
	"user_id":               "01JUSER...",
	"timestamp":             strconv.FormatInt(time.Now().Unix(), 10),
	"nonce":                 "0dff4b4c2b8e4f40a4b7",
	"external_order_no":     "C202603080001",
	"external_user_id":      "client-user-1001",
	"customer_product_code": "HF100-CNY",
	"target":                "13800138000",
	"notify_url":            "http://client.example.com/callback/order",
}

keys := make([]string, 0, len(body))
for key := range body {
	if key == "signature" {
		continue
	}
	keys = append(keys, key)
}
sort.Strings(keys)

pairs := make([]string, 0, len(keys))
for _, key := range keys {
	// QueryEscape 后把 + 改成 %20；notify_url 会被编码为 http%3A%2F%2F...
	encodedKey := strings.ReplaceAll(url.QueryEscape(key), "+", "%20")
	encodedValue := strings.ReplaceAll(url.QueryEscape(body[key]), "+", "%20")
	pairs = append(pairs, encodedKey+"="+encodedValue)
}

canonical := strings.Join(pairs, "&")
signing := "POST\n/api/public/v1/orders\n" + canonical

mac := hmac.New(sha256.New, []byte(secret))
mac.Write([]byte(signing))
body["signature"] = strings.ToLower(hex.EncodeToString(mac.Sum(nil)))
```

#### cURL

```bash
curl -X POST "https://example.com/api/public/v1/orders" \
  -H "Content-Type: application/json" \
  -d '{
    "user_id":"01JUSER...",
    "timestamp":"1760000000",
    "nonce":"0dff4b4c2b8e4f40a4b7",
    "external_order_no":"C202603080001",
    "external_user_id":"client-user-1001",
    "customer_product_code":"HF100-CNY",
    "target":"13800138000",
    "notify_url":"http://client.example.com/callback/order",
    "signature":"ab12cd..."
  }'
```

## 通用错误码

以下错误码在所有接口中通用，与接口自身的错误码取并集。

| HTTP | 错误码 | 说明 |
| --- | --- | --- |
| 400 | INVALID_REQUEST | 参数不合法 / 请求体结构不符合签名约束 / URL 携带 query |
| 401 | SIGNATURE_INVALID | 签名不合法或时间戳超出窗口 |
| 401 | NONCE_REPLAY | nonce 重放 |
| 403 | SIGN_DISABLED | 用户未启用签名调用 |
| 403 | USER_DISABLED | 用户状态不可用 |
| 403 | IP_NOT_ALLOWED | 客户端IP不在白名单（错误消息中会携带当前IP） |
| 404 | ORDER_NOT_FOUND | 订单不存在 |
| 409 | IDEMPOTENCY_CONFLICT | 同幂等键但请求语义冲突 |
| 500 | INTERNAL_ERROR | 系统错误 |


---

## 我们的对接方式（驱动 `duobaoyu`）

> 以下是本平台的对接说明，不是上游原文。2026-12-07 接入。和 Turbo TOPUP（驱动 `turbo`）不是一家。

- 接口参数：接口域名（如 `https://上游域名`，不含 `/api/public/v1`；路径写在驱动里，域名带路径前缀时签名 PATH 也带上）、用户 ID `user_id`、API 密钥。服务器时间要同步（偏差超过 ±300 秒签名失败）；上游开了 IP 白名单的话要报备服务器出口 IP。
- 回调地址自动生成（`回调域名/notify/supplier/{供应商编码}`，没有 query），每单随下单作为 `notify_url` 传过去。
- 用下单、查单、撤单、账户信息、回调；上游没有商品列表接口。字段对应：`external_order_no` = 提交单号 `attempt_no`，`customer_product_code` = 供应商商品编码（上游给的客户商品编码，手填），`target` = 手机号；`external_user_id`、`ext` 不传。**面值和运营商由商品编码决定**，建供应商商品时要和上游对得上。
- 上游 `order_no` 存为供应商订单号；成功时的 `serial_no`（渠道流水号）记进提交记录的说明。
- 签名：去掉 `signature` 和 `ext`，key、value 都用 RFC3986 编码（PHP `rawurlencode`），按 key 升序拼 `k=v&...`，空字符串也参与；`signing_string = "POST\n" + PATH + "\n" + canonical_body`，HMAC-SHA256（API 密钥）小写十六进制。我们发的请求只放有值的字段，顶层全是字符串；每次请求新生成 32 位 `nonce`。原始报文里不记签名。
- 回调：PATH 取下单时 `notify_url` 的路径（`/notify/supplier/{供应商编码}`）；按实际收到请求的路径算出来的也认（回调域名改过、或者域名带路径前缀时）。核对 `user_id`，通过回 `success`，验签不过回 `fail`（HTTP 400，上游会重试）。不校验回调里的 `timestamp`（理由同叶总：重试时间戳会不会刷新不确定，验签通过的重复回调只生效一次）。
- 余额取 `balance`（不含授信额度 `credit_limit`，不扣冻结金额）。

| 情况 | 结果 |
|---|---|
| 下单 HTTP 200 + `code=OK` | 按 `data.status` 判定（新单一般是 `PENDING`，处理中；命中幂等时是原订单当前状态） |
| 下单 `INVALID_REQUEST`（缺字段、商品不可用 / 未授权、下单开关关闭、余额或在途限制、号码 / 运营商 / 地区不合法） | 没建单，失败，换下一个供应商 |
| 下单 `SIGNATURE_INVALID`、`NONCE_REPLAY`、`SIGN_DISABLED`、`USER_DISABLED`、`IP_NOT_ALLOWED`、`USER_NOT_FOUND` | 没建单，失败，换下一个供应商 |
| 下单 409 `IDEMPOTENCY_CONFLICT`（同单号上游已经有单） | 上游有单但对不上，立即转异常订单并标为人工处理单（见 docs/project.md 2.5） |
| 下单 500 `INTERNAL_ERROR`、其他错误码、网络超时、返回无法解析 | 不知道建没建单，立即转异常订单并标为人工处理单 |
| `status=SUCCESS` | 成功 |
| `status=FAILED` / `CANCELLED` | 失败（换下一家 / 全部失败退款） |
| `status=CHARGEBACK` / `REFUNDED`（成功后冲正 / 退款） | 订单还在处理中：按失败；订单已经成功：不退款，转异常订单并标为人工处理单 |
| `status=PENDING` / `PROCESSING` 或其他 | 处理中 |
| 查单 404 `ORDER_NOT_FOUND` | 提交满 2 分钟判失败，不满只记录 |
| 查单其他错误、订单号对不上、没拿到返回 | 处理中，只记录 |
| 撤单 `code=OK` + `cancel_status=DONE` / `ACCEPTED` | 受理，结果以查单 / 回调为准 |
| 撤单 `cancel_status=REJECTED`、4xx（参数、订单不存在、签名等） | 拒绝 |
| 撤单 5xx、没拿到返回、`cancel_status` 不认识 | 拿不准 |

## 待和上游确认

1. 下单 `INVALID_REQUEST` 是否一定没建单、没扣款（文档里余额不足、商品不可用等都归在这一个码下）。
2. 下单 500 `INTERNAL_ERROR` 时订单有没有建；现在转异常人工处理。
3. 回调重试时 `timestamp`、`nonce`、`signature` 会不会重新生成；会的话可以加 ±300 秒校验。
4. `CHARGEBACK` / `REFUNDED` 会在成功后多久出现、什么原因；我们对已成功的单转人工处理。
5. 有没有 IP 白名单要报备，回调从哪些 IP 发出。
6. 有没有商品列表接口（现在供应商商品编码要手填）。
