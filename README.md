# phoneBill

Hyperf 3.1 + PHP 8.4 + Swoole 后端，附带 Web 管理后台（Vue 3 + TypeScript + Vite + Element Plus）。

话费充值平台，需求与设计见 [docs/project.md](docs/project.md)。

管理后台的基础能力：

- 管理员 / 商户登录（JWT，24 小时有效，改密码后旧登录全部失效）
- 管理员账号：新建、编辑、启用/禁用、重置密码
- 角色权限（RBAC）：自定义角色、勾选权限，防提权（不能授予自己没有的权限、不能改自己所在角色）
- 操作日志：所有带权限的写操作自动记录，敏感字段打码
- 登录日志（`security_logs`，「系统设置 - 登录日志」）：管理后台、商户后台的登录成功 / 失败（原因、连续第几次、是否因此封禁）、改自己的密码，商户自助重置签名密钥、改 IP 白名单、绑定手机、开关登录短信验证、批量下单，都带 IP 和 User-Agent
- 定时任务（`hyperf/crontab`）、异步队列（`hyperf/async-queue`）进程已注册

已完成的业务模块。第一阶段：

- 商品中心：供应商（接口参数加密存储）、供应商商品、平台商品（绑定供应商商品、按运营商的默认售价）
- 风控：号段查询（识别运营商和省份，并列出每个商品的选路结果）
- 新接一家供应商：在 `app/Supplier/Driver/` 写驱动类，登记到 `App\Supplier\SupplierDriverRegistry::DRIVERS`
- 已有驱动：`mock` 模拟供应商（只在 `SUPPLIER_MOCK_ENABLED=true` 时可用，线上不开）；`open_platform` 开放平台话费（上游文档 [docs/open-api-integration.md](docs/open-api-integration.md)，对接规则见 [docs/project.md](docs/project.md) 7.1）；`shangteng` 商腾科技话费（上游文档 [docs/API接口.md](docs/API接口.md)，对接规则见 [docs/project.md](docs/project.md) 7.2）；`zhongkong` 中控话费（上游文档 [docs/中控API接口.md](docs/中控API接口.md)，对接规则见 [docs/project.md](docs/project.md) 7.3）；`dayuanren` 大猿人话费（上游文档 [docs/大猿人API接口.md](docs/大猿人API接口.md)，对接规则见 [docs/project.md](docs/project.md) 7.4）；`pikoudai` 皮口袋话费，产品编码下单或任意充（上游文档 [docs/皮口袋.md](docs/皮口袋.md)，完整版 [docs/皮口袋虚拟商品分销平台接口文档.md](docs/皮口袋虚拟商品分销平台接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.5）；`liuhao` 刘浩话费（上游文档 [docs/充值API.md](docs/充值API.md)，对接规则见 [docs/project.md](docs/project.md) 7.6）；`yingyeting` 营业厅话费（上游文档 [docs/营业厅.md](docs/营业厅.md)，对接规则见 [docs/project.md](docs/project.md) 7.7）；`chongyida` 充易达话费（上游文档 [docs/充易达.md](docs/充易达.md)，对接规则见 [docs/project.md](docs/project.md) 7.8）；`xuanjie` 炫捷话费（上游文档 [docs/炫捷.md](docs/炫捷.md)，对接规则见 [docs/project.md](docs/project.md) 7.9）；`zhixin` 智信科技话费（上游文档 [docs/智信科技平台API接口文档.md](docs/智信科技平台API接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.10）；`linxian` 邻显科技话费（上游文档 [docs/邻显科技.md](docs/邻显科技.md)，对接规则见 [docs/project.md](docs/project.md) 7.11）；`turbo` Turbo TOPUP 话费（上游文档 [docs/Turbo-TOPUP-API.md](docs/Turbo-TOPUP-API.md)，对接规则见 [docs/project.md](docs/project.md) 7.12）；`qylm` QYLM 卡站话费（上游文档 [docs/QYLM开放接口对接文档-代理端下单-V1.0.md](docs/QYLM开放接口对接文档-代理端下单-V1.0.md)，对接规则见 [docs/project.md](docs/project.md) 7.13）；`yb` YB 话费（上游文档 [docs/YB接口文档-2026.md](docs/YB接口文档-2026.md)，对接规则见 [docs/project.md](docs/project.md) 7.14）；`jidesheng` 记得省话费（上游文档 [docs/记得省.md](docs/记得省.md)，对接规则见 [docs/project.md](docs/project.md) 7.15）；`jiedian` 节点话费（上游文档 [docs/节点.md](docs/节点.md)，对接规则见 [docs/project.md](docs/project.md) 7.16）；`kasushou2` 卡速售话费（上游文档 [docs/卡速售2.0API接口文档.md](docs/卡速售2.0API接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.17）；`zhijieyi` 智界奕话费（上游文档 [docs/智界奕.md](docs/智界奕.md)，对接规则见 [docs/project.md](docs/project.md) 7.18）；`yixinyou` 易信友话费（上游文档 [docs/易信友.md](docs/易信友.md)，对接规则见 [docs/project.md](docs/project.md) 7.19）；`phonebill` 另一套本系统（上游文档就是 [docs/api.md](docs/api.md)，对接规则见 [docs/project.md](docs/project.md) 7.20）；`yingfeng` 盈蜂核销话费（上游文档 [docs/盈蜂核销话费接口文档.md](docs/盈蜂核销话费接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.21）；`zengzhi` 增值业务话费（上游文档 [docs/增值业务接入指引文档V2.3.md](docs/增值业务接入指引文档V2.3.md)，对接规则见 [docs/project.md](docs/project.md) 7.22）；`miai` 米爱话费（上游文档 [docs/米爱接口文档.md](docs/米爱接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.23）；`yezong` 叶总订单中控话费（上游文档 [docs/叶总.md](docs/叶总.md)，对接规则见 [docs/project.md](docs/project.md) 7.24）；`duobaoyu` 多宝鱼 Turbot 话费（上游文档 [docs/多宝鱼Turbot-API接口文档.md](docs/多宝鱼Turbot-API接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.25）；`keda` 科答权益话费，和节点同一套平台（上游文档 [docs/科答权益API接口文.md](docs/科答权益API接口文.md)，对接规则见 [docs/project.md](docs/project.md) 7.26）；`huisheng` 天津惠省话费，和皮口袋同一套平台，面值 / 产品编码 / 任意充三种下单方式（上游文档 [docs/天津惠省虚拟商品分销平台接口文档.md](docs/天津惠省虚拟商品分销平台接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.27）；`zhichong` 直充接口话费（上游文档 [docs/直充接口文档.md](docs/直充接口文档.md)，对接规则见 [docs/project.md](docs/project.md) 7.28）；`lzpay` LZPAY 话单（上游文档 [docs/LZPAY-TOPUP-API.md](docs/LZPAY-TOPUP-API.md)，对接规则见 [docs/project.md](docs/project.md) 7.29）

第二阶段：

- 商户中心：商户（AppKey/AppSecret、IP 白名单、通知地址）、按运营商定价、加减款、资金流水
- 风控：号码黑名单、通道维护
- 订单：开放接口下单（商户接入文档 [docs/api.md](docs/api.md)）、扣款、提交供应商、失败换供应商、回调、查单、超时转异常、失败退款、通知商户
- 订单中心：订单列表与详情、异常订单、人工查单 / 置成功 / 置失败 / 冲正 / 手动回调 / 手动补单、导出 CSV
- 定时任务 `OrderCrontab` 每分钟查单、转异常、补推丢了的提交；日志渠道 `supplier`、`order`

第三阶段：

- 商户后台 `merchant-web/`：登录、首页（余额和今日数据）、订单记录、批量下单、资金流水、账户（接入信息和可下单商品）
- 管理端「商户」页面可以给商户开后台账号、重置密码、启用禁用

## 目录

| 目录 | 说明 |
|---|---|
| `app/` | 后端代码，分层 `Controller → Service → Dao → Model` |
| `migrations/` | 数据库迁移 |
| `test/` | 测试（`test/Cases/`） |
| `web/` | 管理后台前端（平台内部用） |
| `merchant-web/` | 商户后台前端（商户用） |
| `docs/` | 项目文档 [project.md](docs/project.md)、商户接入文档 [api.md](docs/api.md) |

## 后端本地开发

本机不装 PHP，所有 PHP 命令在 Docker 容器 `pb` 里执行。

```bash
cp .env.example .env                                   # 填数据库、Redis、ADMIN_JWT_SECRET
docker compose up -d                                   # 启动，宿主机端口 9502
docker exec pb php bin/hyperf.php migrate              # 执行数据库迁移
docker exec pb php bin/hyperf.php admin:create --username=admin --password=你的密码 --mobile=13800000000   # 手机号可选，平台启用短信后没有手机号登不上
docker exec pb php bin/hyperf.php admin:unlock --username=admin   # 解封密码连续输错 5 次被封的管理员（见 docs/project.md 8.1）
docker exec pb php bin/hyperf.php admin:set-mobile --username=admin --mobile=13800000000   # 设置管理员手机号，登录验证码发到这里（见 docs/project.md 8.2）
docker compose restart                                 # 改完代码后重启生效（Swoole 常驻内存）
docker exec pb composer test                           # 全部测试
docker exec pb composer smoke -- --password=本机管理员密码   # 开放接口下单冒烟测试（对着运行中的服务走真实请求，见 test/Smoke/open-api-smoke.php）
docker exec pb composer analyse                        # 静态分析
```

导入号段库（Navicat 导出的 `recharge_phone_prefix_info` 表，文件较大不进仓库，放在 `docs/` 下即可）：

```bash
docker exec pb php bin/hyperf.php segment:import docs/recharge_phone_prefix_info.sql --dry-run   # 先看统计
docker exec pb php bin/hyperf.php segment:import docs/recharge_phone_prefix_info.sql             # 按号段覆盖写入，可重复执行
```

拿到新的号段表 xlsx（表头含 号段 / 省区 / 城市 / 服务商，如 `t_sys_phone.xlsx`）时，只补库里没有的号段，已有的不动：

```bash
docker exec pb php bin/hyperf.php segment:import docs/t_sys_phone.xlsx --only-new --dry-run   # 先看会新增多少
docker exec pb php bin/hyperf.php segment:import docs/t_sys_phone.xlsx --only-new
```

在服务器上（不是 Docker，直接用服务器的 PHP）更新号段库用 `deploy/update-segments.sh`：先试运行显示统计，确认后按号段覆盖写入并清号段缓存；
自动用 `runtime/` 的属主执行，PHP 需要 zip、xmlreader 扩展（`PHP=/xxx/php` 指定 PHP，`PROJECT_DIR=/xxx` 指定项目目录，`-y` 跳过确认）。
会改已有号段的省份 / 运营商，执行前先备份 `mobile_segments` 表。老格式的 .xls（多个工作表、每表最多 65536 行）要先合并转成单个 xlsx。

```bash
cd /项目目录 && bash deploy/update-segments.sh /path/to/segments.xlsx
```

商品每日统计（成功率、耗时）每天 3 点自动算前一天，同时核对最近 7 天，统计里「未出结果」和订单表对不上（后来才出结果）的日子自动重算；补历史数据时手动重算：

```bash
docker exec pb php bin/hyperf.php stats:product-daily 2026-10-05 --days=7   # 2026-09-29 到 2026-10-05，覆盖原结果
```

商户对账单每天 3 点 20 分自动生成前一天的，同时核对最近 7 天，对账单里「未出结果」和订单表对不上（后来才出结果）的日子自动重新生成；补历史对账单时手动重新生成（整天覆盖）：

```bash
docker exec pb php bin/hyperf.php stats:merchant-statement 2026-11-29 --days=7
```

省份统计（按省份、运营商、最终供应商的成功率、成功金额、利润）和省份商品统计（供应商换成平台商品）每小时整点重算当天，0～3 点顺带重算前一天，3 点那次再核对最近 7 天里统计显示「未出结果」的日子，和订单表对不上（后来才出结果）的一起重算；3 点 40 分重算前一天退过售后款的订单的下单日期；手动重算（两个一起算）：

```bash
docker exec pb php bin/hyperf.php stats:province-daily                        # 默认今天
docker exec pb php bin/hyperf.php stats:province-daily 2026-10-05 --days=7    # 覆盖原结果
```

新增 `#[RequiresPermission('xxx.yyy')]` 后，把编码加进 `App\Service\Admin\AdminBootstrapService::KNOWN_PERMISSIONS`，
部署后执行 `docker exec pb php bin/hyperf.php admin:sync-permissions`，超级管理员才能拿到新权限。

编码规范见 [.claude/skills/hyperf-conventions/SKILL.md](.claude/skills/hyperf-conventions/SKILL.md)。

## 管理后台（web/）

```bash
cd web
npm install
npm run dev          # http://localhost:5175/yhylhf/ ，/api/* 代理到 http://127.0.0.1:9502 并去掉 /api 前缀
npm run type-check   # 类型检查
npm run build        # 产物在 web/dist，部署在 /yhylhf/ 路径下（入口地址，接口仍是 /api/admin/...）
```

生产环境在 nginx 里同样把 `/api/` 转发到后端并去掉 `/api` 前缀。

新增一个页面：

1. `src/api/xxx.ts` 定义接口
2. `src/views/xxx/XxxView.vue` 写页面
3. `src/router/index.ts` 加路由（`meta.title` 显示在顶栏和浏览器标题）
4. `src/layout/menus.ts` 加菜单项，`permission` 填后端对应的查看权限编码

## 商户后台（merchant-web/）

独立的前端项目，技术栈和 `web/` 一样（另外用 ECharts 画价格走势图），和管理端分开构建、分开部署（管理端可以只放内网）。

```bash
cd merchant-web
npm install
npm run dev          # http://localhost:5176/merchant/ ，/api/* 同样代理到后端
npm run build        # 产物在 merchant-web/dist，部署在 /merchant/ 路径下（或单独的子域名）
```

商户账号由平台在管理后台「商户 → 后台账号」里开通，登录体系和管理端完全分开（`MERCHANT_JWT_SECRET`），
同一账号 15 分钟内登录失败 10 次会暂时锁住。

## 接口一览

| 方法 | 路径 | 权限 |
|---|---|---|
| GET | `/` | 公开，健康检查 |
| POST | `/admin/auth/login`、`/admin/auth/login/sms-code`、`/admin/auth/login/verify`（平台启用短信时第二步验证短信） | 公开 |
| GET | `/admin/auth/me` | 登录即可 |
| PUT | `/admin/auth/password` | 登录即可 |
| GET | `/admin/admin-users`、`/admin/admin-users/role-options` | `admin_user.view` |
| POST/PUT | `/admin/admin-users`、`/{id}`（新建、编辑时手机号必填）、`/{id}/status`、`/{id}/password` | `admin_user.manage` |
| GET | `/admin/roles`、`/admin/roles/permissions` | `role.view` |
| POST/PUT/DELETE | `/admin/roles`、`/admin/roles/{id}` | `role.manage` |
| GET | `/admin/operation-logs` | `operation_log.view` |
| GET | `/admin/security-logs`（登录日志） | `operation_log.view` |
| GET | `/admin/suppliers`、`/admin/suppliers/meta`、`/admin/suppliers/{id}/balance`（实时余额） | `supplier.view` |
| POST/PUT/DELETE | `/admin/suppliers`、`/{id}`、`/{id}/status`；`DELETE /{id}` 是软删除，名下没有供应商商品、没有充值中的单才能删 | `supplier.manage` |
| GET | `/admin/supplier-products`、`/admin/supplier-products/meta`（省份）、`/admin/supplier-products/supplier-options`、`/admin/supplier-products/upstream-products`、`/admin/supplier-products/{id}/bindings`（绑定了它的平台商品） | `supplier_product.view` |
| POST/PUT/DELETE | `/admin/supplier-products`、`/{id}`、`/{id}/status`；`DELETE /{id}` 是软删除，没被平台商品绑定、没有充值中的单才能删 | `supplier_product.manage` |
| GET | `/admin/products`、`/admin/products/supplier-product-options`、`/admin/product-stats`、`/admin/product-categories` | `product.view` |
| POST/PUT/DELETE | `/admin/products`、`/{id}`、`/{id}/status`、`/batch-status`（批量上下架）、`/batch-delete`（批量删除，删不了的返回原因）；`DELETE /{id}` 是软删除，没有商户开通着、没有充值中的单才能删 | `product.manage` |
| POST/PUT/DELETE | `/admin/product-categories`、`/{id}` | `product.manage` |
| DELETE | `/admin/supplier-products/{id}/bindings`（一键解绑：从所有平台商品里去掉这个供应商商品） | `product.manage` |
| GET | `/admin/dashboard/todos`（待办提醒：待审核的付款账号、加款申请数量）、`/admin/funding/requests`、`/requests/{id}`、`/payer-accounts`、`/merchant-options`、`/online-payments`、`/online-payments/{id}`、`/admin/receiving-accounts`、`/admin/merchants/{id}/receiving-accounts`、`/admin/merchants/{id}/alipay-account` | `funding.view` |
| POST | `/admin/funding/requests/{id}/approve`、`/requests/{id}/reject`、`/payer-accounts/{id}/approve`、`/payer-accounts/{id}/reject`、`/online-payments/{id}/candidates`（查找到账记录）、`/online-payments/{id}/confirm`（确认入账） | `funding.review` |
| POST/PUT | `/admin/receiving-accounts`、`/{id}`、`/{id}/status`、`/{id}/merchants`；`PUT /admin/merchants/{id}/receiving-accounts`（按商户配置）、`PUT /admin/merchants/{id}/alipay-account`（指定支付宝转账加款账户） | `funding.config` |
| GET | `/admin/settings/public`（系统名称，登录页用） | 不用登录 |
| GET/PUT/POST | `/admin/settings/site`（系统名称）、`/admin/settings/notify`（回调域名）、`/admin/settings/order`（重复充值拦截、订单超时、售后期限）、`/admin/settings/storage`、`/admin/settings/storage/test`、`/admin/settings/sms`、`/admin/settings/sms/test`（阿里云短信）；`/admin/alipay-accounts`、`/{id}`、`/{id}/status`、`/{id}/test`、`POST /admin/alipay-accounts/qr-code`（上传收款码）（支付宝转账加款账户） | `setting.manage` |
| GET | `/admin/segments/lookup` | `risk.view` |
| GET | `/admin/risk/blacklist`、`/admin/risk/maintenances`、`/admin/risk/maintenances/options` | `risk.view` |
| POST/DELETE | `/admin/risk/blacklist`、`/admin/risk/blacklist/{id}`、`/admin/risk/maintenances`、`/{id}/finish` | `risk.manage` |
| GET | `/admin/merchants`、`/options`、`/{id}/products`、`/{id}/available-products`、`/{id}/price-plans`（定时调价）、`/{id}/price-logs`（调价记录）、`/admin/balance-logs`、`/admin/balance-logs/export` | `merchant.view` |
| POST/PUT/DELETE | `/admin/merchants`、`/{id}`、`/{id}/status`、`/{id}/secret`；`DELETE /admin/merchants/{id}`（软删除） | `merchant.manage` |
| PUT/POST | `PUT /admin/merchants/{id}/products/{productId}`（改价记调价记录）；`POST /admin/merchants/{id}/price-plans`（新建定时调价）、`/{id}/price-plans/{planId}/cancel` | `merchant.price` |
| GET/POST/PUT/DELETE | `/admin/announcements`、`/merchant-options`、`/{id}`、`/{id}/status`（发布 / 下线）、`/{id}/reads`（已读情况）；`DELETE /{id}` 是软删除 | `announcement.manage` |
| POST | `/admin/merchants/{id}/balance` | `merchant.balance` |
| PUT | `/admin/merchants/{id}/credit-limit`（授信额度） | `merchant.credit` |
| GET | `/admin/orders`（`cancel=1` 只看申请过撤单的，撤单订单页）、`/summary`（列表汇总，筛选参数和列表一样）、`/filter-options`、`/export`、`/{id}`；`/admin/dashboard`（首页汇总，含销售额和利润）、`/admin/dashboard/order-todos`（异常订单数、等待处理订单数）、`/admin/dashboard/stats`（经营统计，按日期范围汇总省份统计、省份商品统计）；`/admin/product-stats/provinces`、`/province-products`（省份统计、省份商品统计，含成功金额和利润） | `order.view` |
| GET/POST | `/admin/orders/{id}/query`、`/{id}/success`、`/{id}/fail`、`/{id}/notify`（手动回调，选成功 / 失败，订单按选的结果改；成功改失败还要 `order.reverse`）、`/batch-query`（批量向供应商查单，一次最多 50 笔）、`/batch-notify`（批量手动回调）、`/{id}/resupply-options`、`/{id}/resupply`（手动补单，等待处理订单的重新提交也走这个）、`/resubmit-options`（重新提交可选的全部启用中的供应商商品）、`/batch-resupply`（批量重新提交等待处理订单，同一个供应商商品、同一面值）、`/{id}/cancel`（撤单，不受商品分类撤单开关限制） | `order.manage` |
| POST | `/admin/orders/{id}/reverse` | `order.reverse` |
| GET | `/admin/after-sales`、`/refund-orders`（退款订单）、`/filter-options`、`/{id}`；`/admin/after-sale-categories`；`/admin/dashboard/after-sale-todos`（待处理售后数） | `after_sale.view` |
| POST | `/admin/after-sales/{id}/reply`、`/{id}/note`（内部备注）、`/{id}/close`；`/admin/after-sales/images`（传图） | `after_sale.manage` |
| POST | `/admin/after-sales/{id}/refund`（售后退款，立即入账） | `after_sale.refund` |
| POST/PUT/DELETE | `/admin/after-sale-categories`、`/{id}`；`DELETE` 是软删除 | `after_sale.category` |
| GET/POST | `/open/v1/recharge`、`/order`、`/cancel`（撤单）、`/balance`、`/products` | 商户签名，见 [docs/api.md](docs/api.md) |
| GET/POST | `/notify/supplier/{供应商编码}` | 供应商回调，由驱动验签 |
| GET | `/admin/merchants/{id}/users` | `merchant.view` |
| POST/DELETE | `/admin/merchants/{id}/users`、`/{id}/users/{userId}/status`、`/{id}/users/{userId}/password`、`/{id}/users/{userId}/unbind-mobile`；`DELETE /admin/merchants/{id}/users/{userId}`（软删除） | `merchant.manage` |
| POST | `/merchant/auth/login`、`/merchant/auth/login/sms-code`、`/merchant/auth/login/verify`（开启了登录短信验证时第二步验证短信） | 公开（商户后台） |
| GET/PUT/POST | `/merchant/auth/me`、`/merchant/auth/password`、`/merchant/auth/mobile/code`、`PUT /merchant/auth/mobile`（绑定 / 修改手机，要登录密码 + 验证码）、`PUT /merchant/auth/sms-login`（开关登录短信验证，要登录密码）、`PUT /merchant/account/balance-alert`（余额提醒阈值） | 商户登录 |
| GET | `/merchant/dashboard`、`/orders`、`/orders/summary`（列表汇总，筛选参数和列表一样）、`/order-filter-options`、`/orders/{id}`、`/balance-logs`、`/products`（可下单商品和近 7 天统计、号码限制、待生效调价）、`/products/price-trend`（价格走势）、`/account`、`/statements`、`/statements/{日期}`（对账单和加款 / 售后退款 / 下单明细）、`/announcements`、`/announcements/unread`；`POST /announcements/{id}/read`（记已读） | 商户登录，只能看自己的数据 |
| PUT/POST | `/merchant/account/ip-whitelist`、`/merchant/account/reset-secret`（平台启用短信时还要验证码，`POST /merchant/account/reset-secret/code` 发到绑定手机） | 商户登录，要再输一次登录密码 |
| — | 平台启用短信后，没绑定手机的商户账号只能调 `/merchant/auth/me`、`/password`、`/mobile/code`、`/mobile`，其他商户后台接口 403，必须先绑定手机 | — |
| GET/POST | `/merchant/exports`（导出订单记录 / 资金流水，异步生成 CSV，保留 7 天）、`/merchant/exports/{id}/download` | 商户登录，只能看、下载自己的 |
| POST | `/merchant/batch-orders/preview`（预览）、`/merchant/batch-orders`（提交） | 商户登录，商户停用时不能下单 |
| GET/POST | `/merchant/after-sale-categories`；`/merchant/after-sale-images`（传图）；`/merchant/after-sales`（列表 / 发起）、`/unread-count`、`/{id}`、`/{id}/messages`（补充说明）、`/{id}/read`、`/{id}/close` | 商户登录，只能对自己的成功订单发起、看自己的 |
| POST | `/merchant/orders/{id}/cancel`（撤单，商品分类开了撤单才能撤） | 商户登录，只能撤自己的 |
| GET/POST/PUT/DELETE | `/merchant/payer-accounts`、`/{id}`；`/merchant/receiving-accounts`；`/merchant/funding-vouchers`（上传凭证）；`/merchant/funding-requests`、`/{id}`；`/merchant/online-payments/options`、`/merchant/online-payments`（提交支付宝订单号和金额）、`/{id}`、`/{id}/check`（重新查询）、`/{id}/cancel`（支付宝转账加款） | 商户登录，只能看、改自己的 |

## 部署要点

- `.env` 必须配置 `ADMIN_JWT_SECRET`、`MERCHANT_JWT_SECRET`（两个不要相同）、`APP_ENCRYPTION_KEY`（上线后不能更换），`DB_CHARSET=utf8mb4`
- 部署在反向代理后面时配置 `TRUSTED_PROXIES`，操作日志、登录日志才能记到真实 IP，短信验证码的按 IP 限频才生效（没配时 IP 都是 127.0.0.1，不按 IP 限，见 docs/project.md 8.3）
- 线上不要配 `SUPPLIER_MOCK_ENABLED`（默认关）：开着时后台能建「固定返回成功」的模拟供应商
- 确认容器里有 `crontab-dispatcher`、`async-queue`（默认 2 个）、`async-queue-notify` 这几个进程，否则定时任务和异步队列不执行
- 平台启用了短信时管理员登录要短信验证码，没有手机号的管理员登不上：上线前先在「管理员账号」里给每个管理员补上手机号，或用 `admin:set-mobile` 设置
- 新增了权限 `announcement.manage`（商户公告），部署后执行 `admin:sync-permissions` 超级管理员才有；其他角色要在「角色权限」里勾上
- 售后（2026-12-03）：迁移给 `orders` 加列，放低峰执行；部署后执行 `admin:sync-permissions`，给其他角色勾上售后权限，再到「售后分类」建分类（没有启用的分类商户不能发起售后）
- 部署后执行 `admin:sync-permissions`；这次加了登录态的 aud 校验，已登录的管理员需要重新登录一次

## 清理订单和商品（上线前清测试数据）

```bash
docker exec -it pb php bin/hyperf.php data:clean-orders-products --dry-run   # 只列出每张表要删多少行
docker exec -it pb php bin/hyperf.php data:clean-orders-products             # 要输入数据库名确认；--force 跳过确认
```

- **删除**：订单、供应商提交记录、通知商户记录、售后单和消息、商品每日统计、商户每日对账单；平台商品、绑定、默认售价、商品分类、商户开通的商品和价格、供应商商品（含运营商、省份）；**所有资金流水**，并把**所有商户余额归零**。已入账的加款申请保留，只去掉和流水的关联。
- **保留**：供应商、商户和后台账号、管理员和权限、号段、黑名单、通道维护、收款配置、付款账号、加款申请、售后分类、系统配置、操作日志。
- 不可恢复：先备份数据库，并在没有下单流量时执行（最好先停掉商户的下单）。全部在一个事务里删，出错整体回滚；删完自动清掉选路和商户价格缓存。逻辑见 `App\Service\Maintenance\DataCleanupService`。

## 容量与调优

按每天几十万单（高峰每秒 30～50 单）设计，相关配置都在 `.env`：

| 配置 | 默认 | 说明 |
|---|---|---|
| `QUEUE_PROCESSES` × `QUEUE_CONCURRENCY` | 2 × 50 | 同时在提交供应商的订单数。处理吞吐 ≈ 这个数 ÷ 供应商平均耗时（秒） |
| `NOTIFY_QUEUE_CONCURRENCY` | 30 | 通知商户单独一个队列，商户接口慢不影响充值 |
| `DB_MAX_CONNECTIONS` | 64 | 每个进程的连接池上限，必须 ≥ `QUEUE_CONCURRENCY`（提交任务等供应商时一直占着连接）；MySQL 的 `max_connections` 要大于各进程实际用到的总和 |
| `DB_SQL_LOG` | false | 全量 SQL 日志（`runtime/logs`，渠道 sql），量很大，只在排查问题时临时打开 |
| `DB_SLOW_QUERY_MS` | 500 | 超过这个毫秒数的慢查询始终记一条 warning，不受 `DB_SQL_LOG` 影响；0 表示不记 |
| `REDIS_MAX_CONNECTIONS` | 32 | 每个进程的 Redis 连接池上限 |

缓存（Redis，`c:` 前缀）：

- 号段：按号段缓存 1 天，号段保存 / 删除时自动清；`segment:import` 导入完会整体清掉
- 商户（按 AppKey，不含余额）：5 分钟，商户保存时自动清
- 商户的商品价格：5 分钟，平台商品增改 / 上下架、商户开通或改价后整体清掉
- 选路（候选供应商）：配置部分按「商品 + 运营商 + 省份」缓存 1 小时，平台商品 / 供应商商品 / 供应商改动后整体清掉；
  通道维护单独缓存「还没结束的维护」，每次按当前时间判断，到点自动生效和恢复，新增或提前结束维护时清掉

- 号码黑名单：整个黑名单放在 Redis 集合 `blacklist:mobiles` 里，下单只查 Redis；加入 / 移出时版本号 +1，下一次查询从数据库重建，Redis 被清空也会自动重建，每小时还会整体重建一次

下单接口除了建单扣款、重复充值检查、商户订单号查重这几处，其余配置都从缓存读。

订单、资金流水列表在没指定日期、也不是按单号 / 手机号精确查找时，默认只查最近 7 天；未完成的订单（含异常订单）不受这个限制。

本地压测（MySQL 在局域网另一台机器，单次往返约 8 ms；模拟供应商每单耗时 1 秒）：

| 场景 | 下单接口 | 订单处理 |
|---|---|---|
| 10 个商户，5000 单，100 并发 | 224 单/秒，p50 389 ms，p99 1.2 s，全部成功 | 50 单/秒，余额全部对得上 |
| 1 个商户，3000 单，100 并发 | 36 单/秒（同一商户扣款要锁余额行，受数据库往返耗时限制） | 跟得上下单速度 |

生产环境数据库在同机房时单次往返通常 0.2～0.5 ms，单个商户的扣款上限会高一个数量级。
