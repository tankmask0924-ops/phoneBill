import type { Paged } from '@/utils/paged'
import { http } from './http'

type Query = Record<string, unknown>

/** 售后单：App\Controller\Admin\AfterSaleController */
export interface AfterSale {
  id: number
  merchant_id: number
  merchant_name: string | null
  order_id: number
  order_no: string
  merchant_order_no: string
  mobile: string
  product_name: string
  face_value: number
  category_id: number
  category_name: string
  /** pending 待处理 / replied 已回复 / closed 已完成 */
  status: string
  /** 最后一条商户消息；回复、关闭时带上，期间商户又发了消息会被拒绝 */
  last_merchant_message_id: number | null
  last_message_at: string | null
  /** 从什么时候开始等平台处理，不是待处理为 null */
  pending_since: string | null
  /** 售后耗时（秒）：发起到完成，没完成的到现在 */
  duration: number
  /** merchant / admin，没完成为 null */
  closed_by_type: string | null
  closed_at: string | null
  created_at: string | null
}

/** 列表行里的订单当前信息，订单被归档后都是 null */
export interface AfterSaleOrderInfo {
  order_status: string | null
  order_created_at: string | null
  sale_price: string | null
  after_sale_refund: string | null
  /** 最终成功的供应商、供应商商品 */
  supplier_name: string | null
  supplier_product_name: string | null
}

export type AfterSaleRow = AfterSale & AfterSaleOrderInfo

/** 同样的筛选条件下（不含状态）每个状态的数量 */
export type AfterSaleStatusCounts = Record<'all' | 'pending' | 'replied' | 'closed', number>

/** 退款订单：一笔订单一行 */
export interface AfterSaleRefundOrder extends AfterSaleOrderInfo {
  order_id: number
  /** 最近一次退款的售后单 */
  after_sale_id: number
  merchant_id: number
  merchant_name: string | null
  order_no: string
  merchant_order_no: string
  mobile: string
  product_name: string
  face_value: number
  category_name: string
  /** 次数、金额、最近退款时间只算所选日期内的；累计已退看 after_sale_refund */
  refund_count: number
  refund_amount: string
  last_refund_at: string
  /** 有订单查看或售后退款权限才返回 */
  cost_price?: string | null
  profit?: string | null
}

export interface AfterSaleMessage {
  id: number
  /** merchant 商户消息 / admin 平台回复 / note 内部备注（商户看不到）/ refund 退款 / close 关闭 */
  type: 'merchant' | 'admin' | 'note' | 'refund' | 'close'
  sender_type: 'merchant' | 'admin'
  sender_name: string | null
  content: string | null
  image_count: number
  /** 临时链接，10 分钟有效；取不到时是空的 */
  image_urls: string[]
  /** 退款金额，只有 refund 有 */
  amount: string | null
  created_at: string | null
}

export interface AfterSaleOrder {
  id: number
  status: string
  product_code: string
  operator: string
  province: string
  sale_price: string
  /** 累计售后退款 */
  after_sale_refund: string
  /** 还能退多少：扣款 - 售后退款 */
  refundable_amount: string
  created_at: string | null
  finished_at: string | null
  /** 有订单查看或售后退款权限才返回 */
  cost_price?: string | null
  profit?: string | null
}

export interface AfterSaleDetail extends AfterSale {
  /** 订单被归档后为 null */
  order: AfterSaleOrder | null
  messages: AfterSaleMessage[]
}

export interface AfterSaleCategory {
  id: number
  name: string
  /** 商户发起时显示的提示 */
  tip: string | null
  sort: number
  status: 'active' | 'disabled'
}

export interface AfterSaleCategoryForm {
  name: string
  tip: string
  sort: number
  status: 'active' | 'disabled'
}

export const afterSaleApi = {
  list: (params: Query) => http.get<Paged<AfterSaleRow> & { status_counts: AfterSaleStatusCounts }>('/admin/after-sales', params),
  /** 退过售后款的订单，日期按退款时间筛 */
  refundOrders: (params: Query) =>
    http.get<Paged<AfterSaleRefundOrder> & { summary: { order_count: number; refund_count: number; refund_amount: string } }>(
      '/admin/after-sales/refund-orders',
      params,
    ),
  filterOptions: () => http.get<{ merchants: { id: number; name: string }[]; suppliers: { id: number; name: string }[] }>('/admin/after-sales/filter-options'),
  detail: (id: number) => http.get<AfterSaleDetail>(`/admin/after-sales/${id}`),
  uploadImage: (file: File) => {
    const data = new FormData()
    data.append('file', file)
    return http.post<{ key: string; url: string }>('/admin/after-sales/images', data)
  },
  reply: (id: number, data: { content: string; images: string[]; last_merchant_message_id: number | null }) =>
    http.post<AfterSaleDetail>(`/admin/after-sales/${id}/reply`, data),
  /** 内部备注，关闭后也能记 */
  note: (id: number, data: { content: string; images: string[] }) => http.post<AfterSaleDetail>(`/admin/after-sales/${id}/note`, data),
  close: (id: number, data: { conclusion: string; last_merchant_message_id: number | null }) =>
    http.post<AfterSaleDetail>(`/admin/after-sales/${id}/close`, data),
  /** refunded：页面看到的已退金额，跟服务端对不上（连点、别人刚退过）会被拒绝 */
  refund: (id: number, data: { amount: string; remark: string; refunded: string }) =>
    http.post<AfterSaleDetail>(`/admin/after-sales/${id}/refund`, data),
}

/** 售后分类：App\Controller\Admin\AfterSaleCategoryController */
export const afterSaleCategoryApi = {
  list: () => http.get<AfterSaleCategory[]>('/admin/after-sale-categories'),
  create: (data: AfterSaleCategoryForm) => http.post<AfterSaleCategory>('/admin/after-sale-categories', data),
  update: (id: number, data: Partial<AfterSaleCategoryForm>) => http.put<AfterSaleCategory>(`/admin/after-sale-categories/${id}`, data),
  /** 软删除，已有的售后单不受影响 */
  remove: (id: number) => http.delete<{ success: boolean }>(`/admin/after-sale-categories/${id}`),
}
