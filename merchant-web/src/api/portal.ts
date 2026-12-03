import { ElMessage } from 'element-plus'
import type { Paged } from '@/utils/paged'
import { useAuthStore } from '@/stores/auth'
import { http } from './http'

type Query = Record<string, unknown>

/** 商户后台：App\Controller\Merchant\PortalController */
export interface Dashboard {
  /** 有授信时可以是负数 */
  balance: string
  /** 授信额度：余额最低可以扣到它的负数 */
  credit_limit: string
  /** 可用额度 = 余额 + 授信额度 */
  available_balance: string
  merchant_status: string
  today: {
    order_count: number
    processing_count: number
    success_count: number
    failed_count: number
    success_amount: string
  }
}

export interface Order {
  id: number
  order_no: string
  merchant_order_no: string
  /** 下单来源：api 开放接口 / batch 商户后台批量下单 */
  source: 'api' | 'batch'
  /** 批量下单的批次号，其他来源为 null */
  batch_no: string | null
  product_code: string
  product_name: string
  mobile: string
  operator: string
  province: string
  face_value: number
  amount: string
  /** processing 充值中 / abnormal 异常（平台正在人工核实）/ timeout 超时（上游出结果后自动更新）/ held 等待处理（平台人工处理）/ cancelling 撤单中（已向上游申请撤单，等结果），这几个只在商户后台的订单记录里有 / success 成功 / failed 失败（已退款） */
  status: string
  fail_reason: string | null
  created_at: string | null
  finished_at: string | null
  /** 耗时（秒）：下单到出结果，还没出结果时为 null */
  duration: number | null
  /** 未关闭的售后单，没有为 null */
  after_sale_id: number | null
  /** 累计售后退款，没退过是 0.00 */
  after_sale_refund: string
}

/** 当前筛选条件下全部订单（不只这一页）的汇总；成功、失败按你看到的状态算 */
export interface OrderSummary {
  order_count: number
  success_count: number
  failed_count: number
  processing_count: number
  /** 成功 /（成功 + 失败）的百分比，没有出结果的单时为 null */
  success_rate: string | null
  /** 成功订单的扣款合计 */
  amount: string
  /** 成功订单的平均耗时（秒） */
  avg_duration: number | null
}

export interface OrderFilterOptions {
  provinces: string[]
  /** 已开通商品的面值（元） */
  face_values: number[]
  /** 已开通商品的分类 */
  categories: { id: number; name: string }[]
}

export interface OrderDetail extends Order {
  balance_logs: { type: string; amount: string; balance_after: string; created_at: string | null }[]
}

export interface BalanceLog {
  id: number
  type: string
  amount: string
  balance_after: string
  order_id: number | null
  order_no: string | null
  merchant_order_no: string | null
  /** 关联订单的手机号，平台加款 / 扣款没有 */
  mobile: string | null
  remark: string | null
  created_at: string | null
}

export interface Account {
  name: string
  status: string
  app_key: string
  notify_url: string | null
  ip_whitelist: string[]
  /** 余额低于这个数发短信提醒充值，null 表示不提醒 */
  balance_alert_threshold: string | null
  /** 会收到余额提醒的手机号（本商户启用中的账号绑定的，已打码） */
  alert_mobiles: string[]
}

/** 可下单商品：按运营商的价格和平台整体近 7 天的统计 */
export interface CatalogProduct {
  product_code: string
  name: string
  face_value: number
  /** 老商品可能没有分类 */
  category_id: number | null
  category_name: string | null
  /** 分类备注，页面上叫「商品说明」，没有时为 null */
  category_remark: string | null
  /** 分类的号码限制，0 表示不限；没有分类时为 null */
  mobile_limit: { days: number; orders: number; processing: number } | null
  product_id: number
  operators: {
    operator: string
    price: string
    /** 待生效的定时调价（最早的那次），没有为 null */
    upcoming: UpcomingPrice | null
    /** 折扣 = 售价 / 面值 × 100（2 位小数），页面加 % 显示 */
    discount: string | null
    order_count: number
    /** 成功 /（成功 + 失败）的百分比，没有出结果的单时为 null */
    success_rate: string | null
    /** 成功订单平均耗时（秒） */
    avg_duration: number | null
  }[]
}

/** 付款账号、收款账户类型：只支持支付宝、对公 */
export type PaymentAccountType = 'alipay' | 'bank'

export interface PaymentAccountInfo {
  type: PaymentAccountType
  type_label: string
  account_name: string
  account_no: string
  bank_name: string | null
}

export interface PaymentAccountForm {
  type: PaymentAccountType
  account_name: string
  account_no: string
  bank_name: string
}

/** 付款账号：新增、修改后都要平台审核，通过后才能用来提交加款申请 */
export interface PayerAccount extends PaymentAccountInfo {
  id: number
  status: string
  reject_reason: string | null
  reviewed_at: string | null
  created_at: string | null
  updated_at: string | null
}

/** 平台分配给你的收款账户（打款到这里） */
export interface ReceivingAccount extends PaymentAccountInfo {
  id: number
  remark: string | null
}

export interface FundingRequest {
  id: number
  amount: string
  paid_at: string | null
  remark: string | null
  voucher_count: number
  status: string
  review_remark: string | null
  reviewed_at: string | null
  created_at: string | null
  payer: PaymentAccountInfo & { id: number | null }
  receiving: PaymentAccountInfo & { id: number | null }
  /** 详情才有，10 分钟有效 */
  voucher_urls?: string[]
}

export interface FundingRequestForm {
  amount: string
  payer_account_id: number
  receiving_account_id: number
  /** YYYY-MM-DD HH:mm */
  paid_at: string
  remark: string
  /** 上传凭证返回的 key */
  vouchers: string[]
}

export const fundingApi = {
  payerAccounts: () => http.get<PayerAccount[]>('/merchant/payer-accounts'),
  createPayer: (data: PaymentAccountForm) => http.post<PayerAccount>('/merchant/payer-accounts', data),
  updatePayer: (id: number, data: PaymentAccountForm) => http.put<PayerAccount>(`/merchant/payer-accounts/${id}`, data),
  removePayer: (id: number) => http.delete<{ success: boolean }>(`/merchant/payer-accounts/${id}`),
  receivingAccounts: () => http.get<ReceivingAccount[]>('/merchant/receiving-accounts'),
  uploadVoucher: (file: File) => {
    const data = new FormData()
    data.append('file', file)
    return http.post<{ key: string; url: string }>('/merchant/funding-vouchers', data)
  },
  requests: (params: Query) => http.get<Paged<FundingRequest>>('/merchant/funding-requests', params),
  request: (id: number) => http.get<FundingRequest>(`/merchant/funding-requests/${id}`),
  createRequest: (data: FundingRequestForm) => http.post<FundingRequest>('/merchant/funding-requests', data),
}

/** 支付宝转账加款（固定收款码 + 提交订单号查到账）：App\Controller\Merchant\OnlinePaymentController */
export interface OnlinePayment {
  id: number
  /** 平台的支付单号 */
  order_no: string
  /** 提交的支付宝订单号 */
  alipay_order_no: string | null
  /** 填写的转账金额 */
  amount: string
  /** 入账金额 */
  pay_amount: string
  receive_account: string
  /** 收款人姓名 */
  receive_name: string
  /** pending 未到账 / paid / expired / cancelled */
  status: string
  /** 最近一次查询的时间；没到账时 check_message 是原因 */
  checked_at: string | null
  check_message: string | null
  paid_at: string | null
  created_at: string | null
}

export interface OnlinePaymentOptions {
  enabled: boolean
  min_amount: string | null
  max_amount: string | null
  /** 收款码图片的临时链接，取不到时为 null（按收款账号手动转账） */
  qr_code_url: string | null
  receive_account: string | null
  /** 收款人姓名 */
  receive_name: string | null
}

export const onlinePaymentApi = {
  options: () => http.get<OnlinePaymentOptions>('/merchant/online-payments/options'),
  list: (params: Query) => http.get<Paged<OnlinePayment>>('/merchant/online-payments', params),
  submit: (data: { alipay_order_no: string; amount: string }) => http.post<OnlinePayment>('/merchant/online-payments', data),
  detail: (id: number) => http.get<OnlinePayment>(`/merchant/online-payments/${id}`),
  check: (id: number) => http.post<OnlinePayment>(`/merchant/online-payments/${id}/check`),
  cancel: (id: number) => http.post<OnlinePayment>(`/merchant/online-payments/${id}/cancel`),
}

export interface BatchPreviewItem {
  mobile: string
  ok: boolean
  /** 下单用的运营商：号段运营商和商品不一致时按商品的 */
  operator: string | null
  /** 号段识别的运营商 */
  segment_operator: string | null
  province: string | null
  price: string | null
  /** 不能下单的原因 */
  error: string | null
}

export interface BatchPreview {
  items: BatchPreviewItem[]
  valid_count: number
  total_amount: string
  balance: string | null
  credit_limit: string | null
  /** 可用额度 = 余额 + 授信额度，够不够下单看这个 */
  available_balance: string | null
}

export interface BatchResultItem {
  mobile: string
  /** 批次号-序号 */
  merchant_order_no: string
  ok: boolean
  order_no: string | null
  status: string | null
  amount: string | null
  error: string | null
}

export interface BatchResult {
  batch_no: string
  items: BatchResultItem[]
  success_count: number
  failed_count: number
  balance: string | null
  credit_limit: string | null
  available_balance: string | null
}

/** 批量下单：App\Controller\Merchant\BatchOrderController，一批最多 500 个号码 */
export const batchOrderApi = {
  preview: (productCode: string, mobiles: string[]) =>
    http.post<BatchPreview>('/merchant/batch-orders/preview', { product_code: productCode, mobiles }),
  /** 同步逐个下单，号码多时要十几秒以上，超时放宽到 2 分钟；同一个 batchNo 重复提交不会重复下单 */
  submit: (productCode: string, mobiles: string[], batchNo: string) =>
    http.post<BatchResult>('/merchant/batch-orders', { product_code: productCode, mobiles, batch_no: batchNo }, 120000),
}

/** 对账单：App\Controller\Merchant\StatementController，每天凌晨生成前一天的 */
export interface Statement {
  stat_date: string
  /** 消耗金额：成功订单扣款合计 */
  consumed_amount: string
  /** 加款金额：当日加款合计 */
  recharge_amount: string
  recharge_count: number
  /** 售后退款金额：当日售后退款合计，消耗金额不减退款 */
  refund_amount: string
  refund_count: number
  order_count: number
  success_count: number
  failed_count: number
  /** 生成对账单时还没出结果的 */
  unfinished_count: number
  generated_at: string
}

export interface StatementDetail extends Statement {
  /** 下单数量明细，按商品 + 运营商 + 面值 */
  product_details: {
    product_id: number
    product_name: string
    operator: string
    face_value: number
    order_count: number
    success_count: number
    failed_count: number
    consumed_amount: string
  }[]
  /** 当日加款明细 */
  recharges: { id: number; amount: string; balance_after: string; remark: string | null; created_at: string }[]
  /** 当日售后退款明细 */
  refunds: {
    id: number
    amount: string
    balance_after: string
    order_no: string | null
    merchant_order_no: string | null
    mobile: string | null
    remark: string | null
    created_at: string
  }[]
}

export const statementApi = {
  list: (params: Query) => http.get<Paged<Statement>>('/merchant/statements', params),
  detail: (date: string) => http.get<StatementDetail>(`/merchant/statements/${date}`),
}

/** 售后：App\Controller\Merchant\AfterSaleController */
export interface AfterSale {
  id: number
  order_id: number
  order_no: string
  merchant_order_no: string
  mobile: string
  product_name: string
  face_value: number
  category_id: number
  category_name: string
  /** pending 等平台处理 / replied 平台已回复 / closed 已完成 */
  status: string
  /** 平台回复、退款、关闭后还没看 */
  unread: boolean
  last_message_id: number | null
  last_message_at: string | null
  /** 售后耗时（秒）：发起到完成，没完成的到现在 */
  duration: number
  /** merchant / admin，没完成为 null */
  closed_by_type: string | null
  closed_at: string | null
  created_at: string | null
}

/** 同样的筛选条件下（不含状态）每个状态的数量 */
export type AfterSaleStatusCounts = Record<'all' | 'pending' | 'replied' | 'closed', number>

export interface AfterSaleMessage {
  id: number
  /** merchant 商户消息 / admin 平台回复 / refund 退款 / close 关闭 */
  type: 'merchant' | 'admin' | 'refund' | 'close'
  sender_type: 'merchant' | 'admin'
  content: string | null
  image_count: number
  /** 临时链接，10 分钟有效；取不到时是空的 */
  image_urls: string[]
  /** 退款金额，只有 refund 有 */
  amount: string | null
  created_at: string | null
}

export interface AfterSaleDetail extends AfterSale {
  /** 订单被归档后为 null */
  order: Order | null
  messages: AfterSaleMessage[]
}

export const afterSaleApi = {
  /** 能选的分类 */
  categories: () => http.get<{ id: number; name: string; tip: string | null }[]>('/merchant/after-sale-categories'),
  uploadImage: (file: File) => {
    const data = new FormData()
    data.append('file', file)
    return http.post<{ key: string; url: string }>('/merchant/after-sale-images', data)
  },
  list: (params: Query) => http.get<Paged<AfterSale> & { status_counts: AfterSaleStatusCounts }>('/merchant/after-sales', params),
  /** 未读数，后台轮询用，出错不弹提示 */
  unreadCount: () => http.get<{ count: number }>('/merchant/after-sales/unread-count', undefined, { silent: true }),
  detail: (id: number) => http.get<AfterSaleDetail>(`/merchant/after-sales/${id}`),
  /** created 为 false 表示这笔订单已经有未关闭的售后单，返回的就是那张 */
  create: (data: { order_id: number; category_id: number; content: string; images: string[] }) =>
    http.post<AfterSaleDetail & { created: boolean }>('/merchant/after-sales', data),
  reply: (id: number, data: { content: string; images: string[] }) => http.post<AfterSaleDetail>(`/merchant/after-sales/${id}/messages`, data),
  /** lastMessageId：页面上看到的最后一条消息，之后又有新消息就不清未读；返回剩余未读数 */
  markRead: (id: number, lastMessageId: number) => http.post<{ count: number }>(`/merchant/after-sales/${id}/read`, { last_message_id: lastMessageId }),
  close: (id: number) => http.post<AfterSaleDetail>(`/merchant/after-sales/${id}/close`),
}

export interface UpcomingPrice {
  price: string
  /** YYYY-MM-DD HH:mm:ss */
  effective_at: string
}

/** 价格走势：每次变价后的价格，按时间先后；价格被清掉（不卖这个运营商）时为 null */
export interface PriceTrend {
  points: { time: string; price: string | null }[]
  upcoming: UpcomingPrice | null
}

/** 公告：App\Controller\Merchant\AnnouncementController */
export interface Announcement {
  id: number
  title: string
  /** 纯文本，保留换行 */
  content: string
  published_at: string | null
}

export const announcementApi = {
  list: (params: Query) => http.get<Paged<Announcement & { read: boolean }>>('/merchant/announcements', params),
  /** 这个账号还没读过的（要弹窗的），新的在前 */
  unread: () => http.get<Announcement[]>('/merchant/announcements/unread'),
  markRead: (id: number) => http.post<{ success: boolean }>(`/merchant/announcements/${id}/read`),
}

export const portalApi = {
  dashboard: () => http.get<Dashboard>('/merchant/dashboard'),
  /** mobile 可以是多个手机号（换行、空格、逗号分隔，最多 200 个） */
  orders: (params: Query) => http.get<Paged<Order>>('/merchant/orders', params),
  /** 当前筛选条件下全部订单（不只这一页）的汇总，参数和列表一样；数据量大时比列表慢，单独加载 */
  orderSummary: (params: Query) => http.get<OrderSummary>('/merchant/orders/summary', params),
  orderFilterOptions: () => http.get<OrderFilterOptions>('/merchant/order-filter-options'),
  order: (id: number) => http.get<OrderDetail>(`/merchant/orders/${id}`),
  /** 撤单：商品开了撤单才能撤；cancelling 已申请、等上游结果，cancelled 没提交出去，已直接失败退款；撤不了的 422 带原因 */
  cancelOrder: (id: number) =>
    http.post<{ cancel_status: 'cancelling' | 'cancelled'; message: string; order: Order }>(`/merchant/orders/${id}/cancel`),
  balanceLogs: (params: Query) => http.get<Paged<BalanceLog>>('/merchant/balance-logs', params),
  account: () => http.get<Account>('/merchant/account'),
  priceTrend: (productId: number, operator: string, days = 90) =>
    http.get<PriceTrend>('/merchant/products/price-trend', { product_id: productId, operator, days }),
  /** from / to 是统计的日期范围（近 7 天，不含今天） */
  products: () =>
    http.get<{ from: string; to: string; products: CatalogProduct[]; categories: { id: number; name: string }[] }>(
      '/merchant/products',
    ),
  /** 改 IP 白名单、重置密钥都要再输一次登录密码 */
  updateIpWhitelist: (password: string, ipWhitelist: string) =>
    http.put<{ ip_whitelist: string[] }>('/merchant/account/ip-whitelist', { password, ip_whitelist: ipWhitelist }),
  /** 重置密钥前给当前账号绑定的手机发验证码（平台启用了短信时才需要），返回打码后的手机号 */
  sendResetSecretCode: () => http.post<{ mobile: string }>('/merchant/account/reset-secret/code'),
  /** code：平台启用了短信时必填，发到当前账号绑定手机的验证码 */
  resetSecret: (password: string, code: string) =>
    http.post<{ app_key: string; app_secret: string }>('/merchant/account/reset-secret', { password, code }),
  /** 余额提醒阈值，传 null 关闭；跌破一次提醒一次，充值回到阈值以上后再跌破会再提醒，每天最多 3 条 */
  updateBalanceAlert: (threshold: string | null) =>
    http.put<{ balance_alert_threshold: string | null }>('/merchant/account/balance-alert', { threshold }),
}

export type ExportType = 'orders' | 'balance_logs'

/** 导出记录：App\Controller\Merchant\ExportController，文件保留 7 天 */
export interface ExportRecord {
  id: number
  type: ExportType
  type_label: string
  filters: Record<string, string | number>
  /** pending 生成中 / success 已完成 / failed 失败 */
  status: string
  file_name: string
  row_count: number | null
  error: string | null
  created_at: string | null
  finished_at: string | null
  expires_at: string | null
}

export const exportApi = {
  /** filters 跟对应列表接口的筛选参数一样，异步生成，到导出列表下载 */
  create: (type: ExportType, filters: Query) => http.post<ExportRecord>('/merchant/exports', { type, filters }),
  list: (params: Query) => http.get<Paged<ExportRecord>>('/merchant/exports', params),
  /** 走 fetch 而不是 http 封装，因为要拿文件流 */
  download: async (record: ExportRecord): Promise<void> => {
    const response = await fetch(`${import.meta.env.VITE_API_BASE_URL}/merchant/exports/${record.id}/download`, {
      headers: { Authorization: `Bearer ${useAuthStore().token ?? ''}` },
    })
    if (!response.ok) {
      ElMessage.error((await response.text()) || '下载失败')
      return
    }
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = record.file_name
    link.click()
    URL.revokeObjectURL(url)
  },
}
