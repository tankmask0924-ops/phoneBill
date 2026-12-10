import type { Paged } from '@/utils/paged'
import type { OperatorCode } from './product'
import { downloadCsv, http } from './http'

type Query = Record<string, unknown>

/** 订单：App\Controller\Admin\OrderController */
export interface Order {
  id: number
  order_no: string
  merchant_id: number
  merchant_name: string | null
  merchant_order_no: string
  /** 下单来源：api 开放接口 / batch 商户后台批量下单 */
  source: 'api' | 'batch'
  /** 批量下单的批次号，其他来源为 null */
  batch_no: string | null
  product_id: number
  product_code: string
  product_name: string
  mobile: string
  operator: OperatorCode
  province: string
  /** 号码归属的市，号段库查不到的为 null */
  city: string | null
  face_value: number
  sale_price: string
  cost_price: string | null
  /** 利润 = 扣款 - 成本 - 售后退款，成功时写入；失败（含冲正）为空 */
  profit: string | null
  /** 累计售后退款，没退过是 0.00 */
  after_sale_refund: string
  /** 还没退给商户的扣款：置失败、冲正退这么多，失败改回成功扣这么多 */
  refundable_amount: string
  supplier_id: number | null
  supplier_name: string | null
  supplier_product_id: number | null
  supplier_product_name: string | null
  /** pending / processing / abnormal / timeout / held（等待处理，压单）/ success / failed */
  status: string
  /** 列表标「异常」：已转异常，或还在充值中但上游返回不明确 */
  abnormal: boolean
  /** 为什么标异常，没标时为 null */
  abnormal_reason: string | null
  fail_reason: string | null
  /** 撤单：cancelling 撤单中 / cancelled 已撤单 / rejected 撤单失败，没申请过为 null；订单状态本身不因撤单改变 */
  cancel_status: string | null
  /** 最近一次申请撤单的时间 */
  cancel_requested_at: string | null
  notify_status: string
  notified_at: string | null
  /** 人工处理单：提交时接口异常，查单结果只记录；上游回调明确成功 / 失败时交回正常流程 */
  manual_only: boolean
  /** 最近一次手动回调；回调过之后上游结果不再推给商户 */
  manual_notified_at: string | null
  created_at: string | null
  finished_at: string | null
  /** 下单受理到出结果的秒数，还没结果时为 null */
  duration: number | null
}

/** 订单列表汇总：成功率 = 成功 /（成功 + 失败）；扣款、成本、利润、平均耗时只算成功的订单 */
export interface OrderSummary {
  order_count: number
  success_count: number
  failed_count: number
  /** 充值中、等待中、异常、超时、等待处理 */
  processing_count: number
  /** 其中已转异常的 */
  abnormal_count: number
  /** 其中超时的 */
  timeout_count: number
  /** 其中等待处理（压单）的 */
  held_count: number
  success_rate: string | null
  amount: string
  cost: string
  /** 已减去售后退款 */
  profit: string
  /** 成功订单的售后退款合计 */
  after_sale_refund: string
  /** 秒 */
  avg_duration: number | null
}

export interface OrderAttempt {
  id: number
  attempt_no: string
  supplier_id: number
  supplier_name: string | null
  supplier_product_name: string | null
  cost_price: string
  supplier_order_no: string | null
  status: string
  message: string | null
  request: string | null
  response: string | null
  submitted_at: string | null
  last_queried_at: string | null
  /** 最后一次查单的结果、说明和原始报文（定时和人工查单都会记） */
  query_status: string | null
  query_message: string | null
  query_request: string | null
  query_response: string | null
  /** 最后一次查单时接口通不通：HTTP 状态码，0 = 没拿到响应（连不上、超时），null = 没记录 */
  query_http_status: number | null
  finished_at: string | null
  /** 提交给供应商到出结果（回调或查单）的秒数 */
  duration: number | null
}

export interface OrderDetail extends Order {
  /** 标红提醒：上游结果和订单矛盾、人工处理单待办 */
  warnings: string[]
  attempts: OrderAttempt[]
  notify_logs: {
    attempt_no: number
    http_status: number | null
    response: string | null
    success: boolean
    created_at: string | null
  }[]
  balance_logs: { type: string; amount: string; balance_after: string; created_at: string | null }[]
  /** 每次撤单请求的记录（含发给上游的请求和返回） */
  cancels: OrderCancelRecord[]
}

/** 一次撤单请求：source 谁撤的，status accepted 上游受理 / rejected 被拒绝 / unclear 没拿到明确答复 / local 没提交出去，本地直接失败退款 */
export interface OrderCancelRecord {
  id: number
  attempt_no: string | null
  source: string
  reason: string | null
  status: string
  message: string | null
  request: string | null
  response: string | null
  created_at: string | null
}

/** 手动补单可选的供应商商品 */
export interface ResupplyOption {
  supplier_product_id: number
  supplier_product_name: string
  supplier_name: string
  cost_price: string
  priority: number
  /** 这笔订单之前提交过 */
  tried: boolean
}

/** 等待处理订单重新提交可选的供应商商品：全部启用中的，按供应商分组 */
export interface ResubmitSupplier {
  supplier_id: number
  supplier_name: string
  products: { supplier_product_id: number; name: string; face_value: number; cost_price: string; operators: OperatorCode[] }[]
}

export interface OrderFilterOptions {
  merchants: { id: number; name: string }[]
  suppliers: { id: number; name: string }[]
  provinces: string[]
  /** 平台商品用到的面值（元），从小到大 */
  face_values: number[]
}

/** 手动回调的结果 */
export type NotifyResult = 'success' | 'failed'

/**
 * 一个提交这次查单查到的结果（单笔、批量查单共用）。
 * status 是 processing 时：message 为空是上游返回了非终态（充值中等），有 message 是没看懂上游的返回（message 是原因）；
 * applied 为 false 的是已有结果的提交，只记录。
 */
export interface QueryAttemptResult {
  attempt_no: string
  status: string
  message: string | null
  /** 接口通不通：HTTP 状态码，0 = 没拿到响应（连不上、超时） */
  http_status: number | null
  /** 上游明确回复查不到这笔订单 */
  not_found: boolean
  applied: boolean
}

/** 批量查单每笔的结果：results 是这笔每个提交查到的；skipped 是没查的（没提交过、订单不存在） */
export interface BatchQueryItem {
  id: number
  order_no: string | null
  mobile: string | null
  status_before: string | null
  status_after: string | null
  results: (QueryAttemptResult & { supplier_name: string | null })[]
  error: string | null
  skipped: boolean
}

export interface BatchQueryResult {
  total: number
  /** 实际查了几笔 */
  queried: number
  /** 查完状态变了的 */
  changed: number
  items: BatchQueryItem[]
}

/** 批量查单一次最多几笔，和后端 OrderAdminService::MAX_BATCH_QUERY 一致 */
export const MAX_BATCH_QUERY = 50

export interface BatchNotifyResult {
  total: number
  succeeded: number
  failures: { id: number; order_no: string | null; message: string }[]
}

export const orderApi = {
  list: (params: Query) => http.get<Paged<Order>>('/admin/orders', params),
  /** 当前筛选条件下全部订单（不只这一页）的汇总，参数和列表一样；数据量大时比列表慢，单独加载 */
  summary: (params: Query) => http.get<OrderSummary>('/admin/orders/summary', params),
  filterOptions: () => http.get<OrderFilterOptions>('/admin/orders/filter-options'),
  detail: (id: number) => http.get<OrderDetail>(`/admin/orders/${id}`),
  /** 人工查单，query_results 是这次每个提交查到的结果；applied 为 false 的是已有结果的提交，只记录 */
  query: (id: number) =>
    http.post<OrderDetail & { query_results: QueryAttemptResult[] }>(
      `/admin/orders/${id}/query`,
    ),
  confirmSuccess: (id: number, remark: string) => http.post<OrderDetail>(`/admin/orders/${id}/success`, { remark }),
  confirmFailed: (id: number, remark: string) => http.post<OrderDetail>(`/admin/orders/${id}/fail`, { remark }),
  reverse: (id: number, remark: string) => http.post<OrderDetail>(`/admin/orders/${id}/reverse`, { remark }),
  /** 撤单：向上游申请撤单（没提交出去的直接失败退款），不受商品分类撤单开关限制；被拒绝时 422 带上游原话 */
  cancel: (id: number, remark: string) =>
    http.post<{ cancel_status: string; message: string; order: OrderDetail }>(`/admin/orders/${id}/cancel`, { remark }),
  /** 手动回调：订单按选的结果改（失败退款，失败改成功重新扣款），再推给商户 */
  manualNotify: (id: number, result: NotifyResult, remark: string) =>
    http.post<OrderDetail>(`/admin/orders/${id}/notify`, { result, remark }),
  /** 批量向供应商查单：每笔按人工查单的规则处理，同时查 5 笔，最多 50 笔，最慢要一两分钟 */
  batchQuery: (ids: number[]) => http.post<BatchQueryResult>('/admin/orders/batch-query', { ids }, 180000),
  /** 批量手动回调：逐笔处理，failures 是没处理成的 */
  batchNotify: (ids: number[], result: NotifyResult, remark: string) =>
    http.post<BatchNotifyResult>('/admin/orders/batch-notify', { ids, result, remark }),
  resupplyOptions: (id: number) => http.get<ResupplyOption[]>(`/admin/orders/${id}/resupply-options`),
  /** 手动补单：同一笔订单重新提交给指定的供应商商品 */
  resupply: (id: number, supplierProductId: number, remark: string) =>
    http.post<OrderDetail>(`/admin/orders/${id}/resupply`, { supplier_product_id: supplierProductId, remark }),
  /** 等待处理订单重新提交可选的供应商商品（全部启用中的） */
  resubmitOptions: () => http.get<ResubmitSupplier[]>('/admin/orders/resubmit-options'),
  /** 批量重新提交等待处理订单：都提交给同一个供应商商品，只能是同一面值的订单，备注选填；failures 是没提交成的 */
  batchResupply: (ids: number[], supplierProductId: number, remark: string) =>
    http.post<BatchNotifyResult>('/admin/orders/batch-resupply', { ids, supplier_product_id: supplierProductId, remark }),
}

/**
 * 按当前筛选条件下载 CSV。
 */
export function downloadOrders(params: Query): Promise<void> {
  return downloadCsv('/admin/orders/export', params, 'orders.csv')
}
