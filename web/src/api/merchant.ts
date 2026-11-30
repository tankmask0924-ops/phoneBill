import type { Paged } from '@/utils/paged'
import type { OperatorCode } from './product'
import { downloadCsv, http } from './http'

type Query = Record<string, unknown>

/** 商品调价（到点生效的调价计划）：App\Controller\Admin\MerchantPriceController */
export interface PricePlanItem {
  product_id: number
  product_code: string | null
  product_name: string | null
  face_value: number | null
  operator: OperatorCode
  price: string
  /** 执行时的原价 */
  old_price: string | null
  /** 商户现在的价格 */
  current_price: string | null
  /** applied 已调 / skipped 跳过；还没执行为 null */
  result: string | null
  result_message: string | null
}

export interface PricePlan {
  id: number
  merchant_id: number
  /** YYYY-MM-DD HH:mm */
  effective_at: string
  status: 'pending' | 'applied' | 'cancelled'
  remark: string | null
  admin_name: string | null
  applied_at: string | null
  cancelled_by_name: string | null
  cancelled_at: string | null
  created_at: string | null
  items: PricePlanItem[]
}

/** 调价记录：后台手动改价、商品调价，每个变了的运营商一条 */
export interface PriceLog {
  id: number
  product_id: number
  product_code: string | null
  product_name: string | null
  operator: OperatorCode
  old_price: string | null
  /** 价格被清掉时为 null */
  new_price: string | null
  /** initial 上线时的价格 / manual 手动改价 / schedule 商品调价 */
  source: string
  plan_id: number | null
  admin_name: string | null
  created_at: string | null
}

/** 商户：App\Controller\Admin\MerchantController */
export interface Merchant {
  id: number
  name: string
  contact: string | null
  phone: string | null
  app_key: string
  /** 有授信时可以是负数 */
  balance: string
  /** 授信额度：余额最低可以扣到它的负数，0 表示不能负数 */
  credit_limit: string
  /** 可用额度 = 余额 + 授信额度 */
  available_balance: string
  /** 下单限流：每 rate_limit_seconds 秒最多 rate_limit_orders 单，任一为 0 不限 */
  rate_limit_seconds: number
  rate_limit_orders: number
  notify_url: string | null
  /** IP 或 CIDR，空数组表示不限制 */
  ip_whitelist: string[]
  status: string
  remark: string | null
  product_count: number
  /** 今天下单的成功订单售价合计 */
  today_consumed: string
  /** 全部成功订单售价合计（每天 3 点结转历史部分，今天的实时加上） */
  total_consumed: string
  created_at: string | null
  updated_at: string | null
}

export interface MerchantForm {
  name: string
  contact: string
  phone: string
  notify_url: string
  ip_whitelist: string
  rate_limit_seconds: number
  rate_limit_orders: number
  remark: string
}

export interface MerchantOption {
  id: number
  name: string
  status: string
}

/** 商户开通的商品 */
export interface MerchantProduct {
  id: number
  merchant_id: number
  product_id: number
  product_code: string | null
  product_name: string | null
  product_status: string | null
  face_value: number | null
  /** 商品分类，老商品可能没有 */
  category_id: number | null
  category_name: string | null
  /** 商品覆盖的运营商 */
  operators: OperatorCode[]
  default_prices: Partial<Record<OperatorCode, string>>
  prices: Partial<Record<OperatorCode, string>>
  status: string
  warnings: string[]
  updated_at: string | null
}

/** 还没开通的商品 */
export interface AvailableProduct {
  id: number
  code: string
  name: string
  face_value: number
  operators: OperatorCode[]
  prices: Partial<Record<OperatorCode, string>>
}

/** 商户后台登录账号 */
export interface MerchantUser {
  id: number
  merchant_id: number
  username: string
  real_name: string | null
  /** 绑定的手机号 */
  mobile: string | null
  /** 商户自己开启了登录短信验证 */
  sms_login_enabled: boolean
  status: string
  /** 连续输错密码次数，满 LOGIN_LOCK_FAILURES 次自动封禁 */
  login_failures: number
  last_login_at: string | null
  created_at: string | null
}

export const merchantApi = {
  list: (params: Query) => http.get<Paged<Merchant>>('/admin/merchants', params),
  options: () => http.get<MerchantOption[]>('/admin/merchants/options'),
  /** 返回值里的 app_secret 只有这一次 */
  create: (data: MerchantForm) => http.post<Merchant & { app_secret: string }>('/admin/merchants', data),
  update: (id: number, data: Partial<MerchantForm>) => http.put<Merchant>(`/admin/merchants/${id}`, data),
  changeStatus: (id: number, status: string) => http.post<Merchant>(`/admin/merchants/${id}/status`, { status }),
  /** 软删除，余额不为 0、有没出结果的订单、待审核的加款时后端会拒绝 */
  remove: (id: number) => http.delete<{ success: boolean }>(`/admin/merchants/${id}`),
  resetSecret: (id: number) => http.post<{ app_key: string; app_secret: string }>(`/admin/merchants/${id}/secret`),
  adjustBalance: (id: number, data: { type: 'recharge' | 'deduct'; amount: string; remark: string }) =>
    http.post<Merchant>(`/admin/merchants/${id}/balance`, data),
  setCreditLimit: (id: number, creditLimit: string) => http.put<Merchant>(`/admin/merchants/${id}/credit-limit`, { credit_limit: creditLimit }),
  products: (id: number) => http.get<MerchantProduct[]>(`/admin/merchants/${id}/products`),
  availableProducts: (id: number) => http.get<AvailableProduct[]>(`/admin/merchants/${id}/available-products`),
  saveProduct: (id: number, productId: number, data: { status?: string; prices: Partial<Record<OperatorCode, string>> }) =>
    http.put<MerchantProduct>(`/admin/merchants/${id}/products/${productId}`, data),
  pricePlans: (id: number, params: Query) => http.get<Paged<PricePlan>>(`/admin/merchants/${id}/price-plans`, params),
  createPricePlan: (id: number, data: { effective_at: string; remark: string; items: { product_id: number; operator: OperatorCode; price: string }[] }) =>
    http.post<PricePlan>(`/admin/merchants/${id}/price-plans`, data),
  cancelPricePlan: (id: number, planId: number) => http.post<PricePlan>(`/admin/merchants/${id}/price-plans/${planId}/cancel`),
  priceLogs: (id: number, params: Query) => http.get<Paged<PriceLog>>(`/admin/merchants/${id}/price-logs`, params),
  users: (id: number) => http.get<MerchantUser[]>(`/admin/merchants/${id}/users`),
  createUser: (id: number, data: { username: string; password: string; real_name: string }) =>
    http.post<MerchantUser>(`/admin/merchants/${id}/users`, data),
  changeUserStatus: (id: number, userId: number, status: string) =>
    http.post<MerchantUser>(`/admin/merchants/${id}/users/${userId}/status`, { status }),
  /** 软删除账号，账号名仍然占用 */
  removeUser: (id: number, userId: number) => http.delete<{ success: boolean }>(`/admin/merchants/${id}/users/${userId}`),
  resetUserPassword: (id: number, userId: number, password: string) =>
    http.post<{ success: boolean }>(`/admin/merchants/${id}/users/${userId}/password`, { password }),
  /** 解绑手机：商户换了手机收不到登录验证码时用，同时关掉登录短信验证 */
  unbindUserMobile: (id: number, userId: number) => http.post<MerchantUser>(`/admin/merchants/${id}/users/${userId}/unbind-mobile`),
}

/** 资金流水：App\Controller\Admin\BalanceLogController */
export interface BalanceLog {
  id: number
  merchant_id: number
  merchant_name: string | null
  type: string
  amount: string
  balance_after: string
  order_id: number | null
  order_no: string | null
  /** 关联订单的手机号，人工加款 / 扣款没有 */
  mobile: string | null
  remark: string | null
  admin_user_id: number | null
  admin_name: string | null
  created_at: string | null
}

export const balanceLogApi = {
  list: (params: Query) => http.get<Paged<BalanceLog>>('/admin/balance-logs', params),
  /** 按当前筛选条件下载 CSV */
  download: (params: Query) => downloadCsv('/admin/balance-logs/export', params, 'balance-logs.csv'),
}
