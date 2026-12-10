<script setup lang="ts">
import StatusTag from '@/components/StatusTag.vue'
import { formatDuration, recentDays } from '@/utils/date'
import { usePagedList } from '@/utils/paged'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowDown, DocumentCopy, Download } from '@element-plus/icons-vue'
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import {
  type BatchQueryResult,
  downloadOrders,
  MAX_BATCH_QUERY,
  type NotifyResult,
  type Order,
  orderApi,
  type OrderDetail,
  type OrderFilterOptions,
  type OrderSummary,
  type QueryAttemptResult,
  type ResubmitSupplier,
  type ResupplyOption,
} from '@/api/order'
import type { OperatorCode } from '@/api/product'
import {
  attemptStatusLabels,
  balanceTypeLabels,
  cancelRecordStatusLabels,
  cancelSourceLabels,
  cancelStatusLabels,
  httpCallLabel,
  type LabelItem,
  labelOf,
  notifyStatusLabels,
  operatorLabels,
  orderSourceLabels,
  orderStatusLabels,
  queryOutcomeLabel,
  toOptions,
} from '@/utils/labels'
import { usePermissionStore } from '@/stores/permission'
import { useTodoStore } from '@/stores/todo'

/** 异常订单页固定只看 abnormal，等待处理页固定只看 held，撤单订单页只看申请过撤单的 */
const props = defineProps<{ abnormal?: boolean; held?: boolean; cancelled?: boolean }>()
const fixedStatus = computed(() => (props.abnormal ? 'abnormal' : props.held ? 'held' : null))
/** 这几个页面不限下单时间：不管多久都要能看到 */
const unlimitedDates = computed(() => !!fixedStatus.value || !!props.cancelled)

const route = useRoute()
const permission = usePermissionStore()
const canManage = computed(() => permission.can('order.manage'))
const canViewAfterSales = computed(() => permission.can('after_sale.view'))
const canReverse = computed(() => permission.can('order.reverse'))

type Filters = {
  keyword: string
  batch_no: string
  source: string
  mobile: string
  merchant_id: number | ''
  supplier_id: number | ''
  status: string
  operator: string
  province: string
  face_value: number | ''
  /** 撤单订单页按撤单状态筛 */
  cancel_status: string
  dates: [string, string] | null
}

/** 默认只看当天；异常、等待处理、撤单订单页不限时间：不管多久都要处理 */
function defaultDates(): [string, string] | null {
  return unlimitedDates.value ? null : recentDays(1)
}

/**
 * 没改过的默认日期：按单号、批次号、手机号查时不带，交给后端按不限日期查（见 OrderAdminService::filtered()）。
 * 按状态查照样只查日期框里的范围，和统计一致；要看以前的就改日期或清空日期框（清空后查未完成状态不限日期）。
 */
const initialDates = ref(defaultDates())

function ignoresDefaultDates(params: Record<string, unknown>, dates: [string, string]): boolean {
  const untouched = initialDates.value !== null && dates[0] === initialDates.value[0] && dates[1] === initialDates.value[1]
  const filled = (key: string) => String(params[key] ?? '').trim() !== ''
  return untouched && (filled('keyword') || filled('batch_no') || filled('mobile'))
}

/** 日期范围拆成 created_from / created_to；异常、等待处理页固定状态 */
function toParams(params: Record<string, unknown>): Record<string, unknown> {
  const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] | null }
  const result: Record<string, unknown> = dates && !ignoresDefaultDates(rest, dates) ? { ...rest, created_from: dates[0], created_to: dates[1] } : rest
  if (fixedStatus.value) {
    result.status = fixedStatus.value
  }
  if (props.cancelled) {
    result.cancel = 1
  } else {
    delete result.cancel_status
  }
  return result
}

/** 当前筛选条件下全部订单的汇总：比列表慢，单独加载，不挡列表 */
const summary = ref<OrderSummary | null>(null)
const summaryLoading = ref(false)
/** 上次汇总用的筛选条件，只翻页时条件没变，不重新算 */
let summaryKey = ''
let summarySeq = 0

async function loadSummary(params: Record<string, unknown>, force: boolean) {
  const { page: _page, per_page: _perPage, ...conditions } = params
  const key = JSON.stringify(conditions)
  if (fixedStatus.value || (!force && key === summaryKey)) {
    return
  }
  summaryKey = key
  const seq = ++summarySeq
  summaryLoading.value = true
  try {
    const result = await orderApi.summary(conditions)
    if (seq === summarySeq) {
      summary.value = result
    }
  } catch {
    // 请求层已经提示过；旧的数字对不上新条件，清掉
    if (seq === summarySeq) {
      summary.value = null
      summaryKey = ''
    }
  } finally {
    if (seq === summarySeq) {
      summaryLoading.value = false
    }
  }
}

/** 点查询、重置、处理过订单后：条件没变也要重新算汇总 */
let refreshSummary = true

const list = usePagedList<Order, Filters>(
  (params) => {
    const query = toParams(params)
    loadSummary(query, refreshSummary)
    refreshSummary = false
    return orderApi.list(query)
  },
  {
    keyword: '',
    batch_no: '',
    source: '',
    mobile: '',
    merchant_id: '',
    supplier_id: '',
    status: '',
    operator: '',
    province: '',
    face_value: '',
    cancel_status: '',
    dates: initialDates.value,
  },
  20,
)
const { rows, total, page, perPage, loading, filters } = list

async function search() {
  refreshSummary = true
  await list.search()
}

/** 页面开着过了零点，重置后的「当天」是新的一天 */
async function reset() {
  refreshSummary = true
  initialDates.value = defaultDates()
  await list.reset({ dates: initialDates.value } as Partial<Filters>)
}

const options = ref<OrderFilterOptions>({ merchants: [], suppliers: [], provinces: [], face_values: [] })
const exporting = ref(false)

async function exportCsv() {
  exporting.value = true
  try {
    await downloadOrders(toParams({ ...filters }))
  } catch (e) {
    ElMessage.error((e as Error).message)
  } finally {
    exporting.value = false
  }
}

// ---- 详情与人工处理 ----
/** 点列表里的批次号：只看这一批（按批次查不限时间） */
function filterBatch(batchNo: string) {
  filters.batch_no = batchNo
  filters.dates = null
  detailVisible.value = false
  search()
}

const detailVisible = ref(false)
const detail = ref<OrderDetail | null>(null)
const detailLoading = ref(false)
const acting = ref(false)

async function openDetail(row: Pick<Order, 'id'>) {
  detailVisible.value = true
  detail.value = null
  detailLoading.value = true
  try {
    detail.value = await orderApi.detail(row.id)
  } finally {
    detailLoading.value = false
  }
}

const todoStore = useTodoStore()

/** 处理过订单后刷新列表，异常订单角标也马上跟着变 */
async function reload() {
  refreshSummary = true
  await list.load()
  todoStore.refreshOrders(true).catch(() => {})
}

/** 执行一个人工操作，成功后刷新详情和列表 */
async function act(run: () => Promise<OrderDetail>, success: string) {
  acting.value = true
  try {
    detail.value = await run()
    ElMessage.success(success)
    await reload()
  } finally {
    acting.value = false
  }
}

async function askRemark(title: string, message: string): Promise<string | null> {
  try {
    const result = await ElMessageBox.prompt(message, title, {
      type: 'warning',
      inputPlaceholder: '必填，例如供应商的核实结果',
      inputValidator: (v) => (!!v && v.trim() !== '') || '请填写备注',
    })
    return result.value.trim()
  } catch {
    return null
  }
}

// ---- 单笔向供应商查单（详情里点）----
const queryResultVisible = ref(false)
const queryResult = ref<{
  orderNo: string
  statusBefore: string
  statusAfter: string
  next: string
  rows: (QueryAttemptResult & {
    supplier_name: string | null
    call: LabelItem | null
    outcome: LabelItem
    /** 这次查单发给上游的请求和上游的返回（查单后记在提交上） */
    request: string | null
    response: string | null
  })[]
} | null>(null)

/** 报文是 JSON 的按缩进排好，方便看；不是 JSON 的原样显示 */
function prettyPayload(raw: string | null): string {
  if (raw === null || raw === '') {
    return '（无）'
  }
  try {
    const parsed: unknown = JSON.parse(raw)
    return typeof parsed === 'object' && parsed !== null ? JSON.stringify(parsed, null, 2) : raw
  } catch {
    return raw
  }
}

/** 查单后告诉管理员供应商返回了什么、订单接下来怎么处理 */
async function query() {
  acting.value = true
  const statusBefore = detail.value!.status
  let result
  try {
    result = await orderApi.query(detail.value!.id)
    detail.value = result
    await reload()
  } finally {
    acting.value = false
  }
  const attempts = new Map(result.attempts.map((a) => [a.attempt_no, a]))
  let next = ''
  if (!result.query_results.some((r) => r.applied)) {
    next = '订单已经有结果，这次查单只用来核对上游，不改订单。'
  } else if (result.manual_only) {
    next = '这是人工处理单，上游还没有明确结果，可以稍后再查；也可以到上游核实后置为成功 / 失败（会自动回调商户），确认上游没有充上也可以手动补单。'
  } else if (result.status === 'success') {
    next = '订单已改为成功，会通知商户。'
  } else if (result.status === 'failed' && result.query_results.some((r) => r.applied && r.not_found)) {
    next = '供应商查不到这笔订单，订单已置为失败并退款，会通知商户。'
  } else if (result.status === 'failed') {
    next = '订单已失败并退款，会通知商户。'
  } else if (result.status === 'timeout') {
    next = '订单仍是超时，上游出结果后会自动处理，也可以到供应商后台核实后人工处理。'
  } else if (result.status === 'held') {
    next = '订单在等待处理（压单）：供应商明确失败后没有换下一家、没有退款。可以「重新提交」给供应商，或「置为失败并退款」。'
  } else if (result.status === 'processing' && result.query_results.some((r) => r.applied && r.status === 'failed')) {
    next = '上游确认失败，已在排队换下一个供应商重新提交，稍后点「刷新」看结果；没有其他供应商可换时会失败退款并通知商户。'
  } else if (result.status === 'abnormal') {
    next = '订单仍是异常，可以稍后再查，或到供应商后台核实后人工处理。'
  } else if (result.status === 'processing') {
    next = '订单还在充值中，上游出结果后会自动处理（回调或定时查单），也可以稍后再查。'
  }
  queryResult.value = {
    orderNo: result.order_no,
    statusBefore,
    statusAfter: result.status,
    next,
    rows: result.query_results.map((r) => ({
      ...r,
      supplier_name: attempts.get(r.attempt_no)?.supplier_name ?? null,
      request: attempts.get(r.attempt_no)?.query_request ?? null,
      response: attempts.get(r.attempt_no)?.query_response ?? null,
      call: httpCallLabel(r.http_status),
      outcome: queryOutcomeLabel(r),
    })),
  }
  queryResultVisible.value = true
}

/** 查单结果「下一步」提示的颜色 */
function queryNextType(status: string): 'success' | 'warning' | 'info' | 'error' {
  if (status === 'success') {
    return 'success'
  }
  return status === 'failed' ? 'error' : status === 'abnormal' || status === 'held' ? 'warning' : 'info'
}

/** 改失败实际退多少：售后退过的不重复退 */
function refundHint(): string {
  const d = detail.value!
  return Number(d.after_sale_refund) > 0
    ? `退给商户 ${d.refundable_amount} 元（扣款 ${d.sale_price} 元，售后已退 ${d.after_sale_refund} 元）`
    : `退给商户 ${d.sale_price} 元`
}

/** 人工处理单置成功 / 失败后服务端不通知商户，页面接着自动手动回调；冲正不会自动回调 */
function notifyHint(autoNotify = false): string {
  if (!detail.value!.manual_only) {
    return '并通知商户。'
  }
  return autoNotify ? '这是人工处理单，会接着按同样的结果和备注自动「手动回调」商户。' : '这是人工处理单，不会自动通知商户，处理完请点「手动回调」。'
}

/**
 * 置为成功 / 失败。人工处理单成功后接着按同样的结果和备注手动回调，省得再点一次「手动回调」；
 * 普通订单服务端已经会通知商户，不再回调，否则商户会收到两次推送。
 */
async function confirmAndNotify(result: NotifyResult, remark: string) {
  const id = detail.value!.id
  const manualOnly = detail.value!.manual_only
  const label = result === 'success' ? '已置为成功' : '已置为失败并退款'
  acting.value = true
  try {
    detail.value = await (result === 'success' ? orderApi.confirmSuccess(id, remark) : orderApi.confirmFailed(id, remark))
    if (!manualOnly) {
      ElMessage.success(label)
      return
    }
    try {
      detail.value = await orderApi.manualNotify(id, result, remark)
      ElMessage.success(`${label}，已回调商户`)
    } catch {
      ElMessage.warning(`${label}，但自动回调商户没成功，请点「手动回调」重试`)
      detail.value = await orderApi.detail(id)
    }
  } finally {
    acting.value = false
    await reload()
  }
}

async function confirmSuccess() {
  const remark = await askRemark('置为成功', `确认供应商已经充值到账？订单将改为成功，不退款，${notifyHint(true)}`)
  if (remark) {
    await confirmAndNotify('success', remark)
  }
}

async function confirmFailed() {
  const remark = await askRemark('置为失败', `确认没有充值到账？订单将改为失败，${refundHint()}，${notifyHint(true)}`)
  if (remark) {
    await confirmAndNotify('failed', remark)
  }
}

/** 撤单：向上游申请撤单，没提交出去的直接失败退款；结果仍以上游为准 */
async function cancelOrder() {
  let remark: string
  try {
    const result = await ElMessageBox.prompt(
      '会向上游申请撤掉这笔订单（还没提交出去、等待处理的直接失败退款）。撤单只是申请：上游失败会直接失败退款并通知商户（不换下一家），上游已经充上的照常成功。不受商品分类撤单开关限制。',
      '撤单',
      { type: 'warning', inputPlaceholder: '选填，撤单原因', inputValidator: (v) => !v || v.length <= 200 || '最多 200 字' },
    )
    remark = (result.value ?? '').trim()
  } catch {
    return
  }
  acting.value = true
  try {
    const result = await orderApi.cancel(detail.value!.id, remark)
    detail.value = result.order
    ElMessage.success(result.message)
    await reload()
  } catch {
    // 撤单被拒：请求层已经提示了原因，刷新看撤单记录
    detail.value = await orderApi.detail(detail.value!.id)
  } finally {
    acting.value = false
  }
}

async function reverse() {
  const remark = await askRemark('冲正', `成功的订单将改为失败，${refundHint()}，${notifyHint()}请填写冲正原因：`)
  if (remark) {
    await act(() => orderApi.reverse(detail.value!.id, remark), '已冲正并退款')
  }
}

// ---- 批量向供应商查单（列表勾选）----
const batchQuerying = ref(false)
const batchQueryVisible = ref(false)
const batchQueryResult = ref<BatchQueryResult | null>(null)

async function batchQuery() {
  if (selected.value.length > MAX_BATCH_QUERY) {
    ElMessage.warning(`一次最多查 ${MAX_BATCH_QUERY} 笔，现在勾了 ${selected.value.length} 笔`)
    return
  }
  try {
    await ElMessageBox.confirm(
      `向供应商查询选中的 ${selected.value.length} 笔订单？还在处理中的会按查到的结果处理（成功改成功并通知商户、失败换下一个供应商，异常订单上游查不到的置失败退款），已经有结果的只记录。同时查 5 笔，笔数多时要等一两分钟。`,
      '批量查单',
      { type: 'warning', confirmButtonText: '开始查单' },
    )
  } catch {
    return
  }
  batchQuerying.value = true
  try {
    batchQueryResult.value = await orderApi.batchQuery(selected.value.map((o) => o.id))
    batchQueryVisible.value = true
    await reload()
  } finally {
    batchQuerying.value = false
  }
}

/** 接口通不通：和详情里的查单弹窗一样 */
function httpLabel(status: number | null): string {
  if (status === null) {
    return ''
  }
  return status === 0 ? '接口不通' : status >= 200 && status < 300 ? '' : `HTTP ${status}`
}

// ---- 手动回调（单笔从详情进，批量从列表勾选进）----
const notifyVisible = ref(false)
const notifyOrders = ref<Order[]>([])
const notifyForm = ref<{ result: NotifyResult | undefined; remark: string }>({ result: undefined, remark: '' })
/** 从详情打开的单笔回调：完成后刷新详情 */
const notifyFromDetail = ref(false)

function openNotify(orders: Order[], fromDetail: boolean) {
  notifyOrders.value = orders
  notifyFromDetail.value = fromDetail
  notifyForm.value = { result: undefined, remark: '' }
  notifyVisible.value = true
}

/** 按选的结果，告诉管理员这些订单会怎么变 */
const notifyEffects = computed(() => {
  const result = notifyForm.value.result
  if (!result) {
    return []
  }
  const count = (statuses: string[]) => notifyOrders.value.filter((o) => statuses.includes(o.status)).length
  const unfinished = count(['pending', 'processing', 'abnormal', 'timeout', 'held'])
  const lines: string[] = []
  if (result === 'success') {
    if (unfinished) lines.push(`${unfinished} 笔没出结果的改为成功（按最后一次提交的供应商和成本记账），不动余额`)
    if (count(['failed'])) lines.push(`${count(['failed'])} 笔失败（已退款）的改为成功，重新扣商户的款，余额不够的会处理不了`)
  } else {
    if (unfinished) lines.push(`${unfinished} 笔没出结果的改为失败，退款给商户`)
    if (count(['success'])) lines.push(`${count(['success'])} 笔成功的改为失败（冲正），退款给商户，需要冲正权限`)
  }
  const same = count([result])
  const refunded = notifyOrders.value.filter((o) => Number(o.after_sale_refund) > 0).length
  if (refunded) lines.push(`${refunded} 笔有过售后退款，只退 / 只扣剩下的部分，不会重复退款`)
  if (same) lines.push(`${same} 笔已经是${result === 'success' ? '成功' : '失败'}，只推送，不动余额`)
  lines.push('推送给商户后没收到 success 会按间隔重试；之后上游再来的结果只记录，不会再改订单和推给商户')
  return lines
})

async function submitNotify() {
  const { result, remark } = notifyForm.value
  if (!result || !remark.trim()) {
    ElMessage.warning('请选择回调成功还是失败，并填写备注')
    return
  }
  notifyVisible.value = false
  if (notifyFromDetail.value) {
    await act(() => orderApi.manualNotify(detail.value!.id, result, remark.trim()), '已按选的结果回调商户')
    return
  }
  acting.value = true
  let outcome
  try {
    outcome = await orderApi.batchNotify(notifyOrders.value.map((o) => o.id), result, remark.trim())
    await reload()
  } finally {
    acting.value = false
  }
  if (outcome.failures.length === 0) {
    ElMessage.success(`已回调 ${outcome.succeeded} 笔`)
    return
  }
  const lines = outcome.failures.map((f) => `${f.order_no ?? f.id}：${f.message}`)
  await ElMessageBox.alert([`成功 ${outcome.succeeded} 笔，没处理成 ${outcome.failures.length} 笔：`, ...lines].join('\n'), '批量手动回调', {
    type: 'warning',
    customStyle: { whiteSpace: 'pre-line' },
  }).catch(() => undefined)
}

// ---- 列表勾选 ----
const selected = ref<Order[]>([])

type CopyField = 'order_no' | 'merchant_order_no' | 'mobile'
const copyLabels: Record<CopyField, string> = { order_no: '平台订单号', merchant_order_no: '商户订单号', mobile: '手机号' }

/** 勾选的订单按列表顺序取某一项，每行一个复制出去 */
async function copySelected(field: CopyField) {
  const text = rows.value
    .filter((row) => selected.value.includes(row))
    .map((row) => row[field])
    .join('\n')
  try {
    await writeClipboard(text)
    ElMessage.success(`已复制 ${selected.value.length} 个${copyLabels[field]}`)
  } catch {
    ElMessage.warning('复制失败，请手动选中复制')
  }
}

/** 详情里复制这笔订单的手机号 */
async function copyMobile() {
  try {
    await writeClipboard(detail.value!.mobile)
    ElMessage.success(`已复制手机号 ${detail.value!.mobile}`)
  } catch {
    ElMessage.warning('复制失败，请手动选中复制')
  }
}

/** 管理端可能用 http 内网地址访问，那里没有 navigator.clipboard，退回 execCommand */
async function writeClipboard(text: string) {
  if (navigator.clipboard && window.isSecureContext) {
    try {
      await navigator.clipboard.writeText(text)
      return
    } catch {
      // 浏览器没给剪贴板权限：退回 execCommand
    }
  }
  const textarea = document.createElement('textarea')
  textarea.value = text
  textarea.style.position = 'fixed'
  textarea.style.opacity = '0'
  document.body.appendChild(textarea)
  textarea.select()
  const ok = document.execCommand('copy')
  document.body.removeChild(textarea)
  if (!ok) {
    throw new Error('copy failed')
  }
}

/** 异常的行整行标红底 */
function rowClass({ row }: { row: Order }): string {
  return row.abnormal ? 'abnormal-row' : ''
}

// ---- 手动补单（异常、超时订单）----
const resupplyVisible = ref(false)
const resupplyOptions = ref<ResupplyOption[]>([])
const resupplyForm = ref<{ supplier_product_id: number | undefined; remark: string }>({ supplier_product_id: undefined, remark: '' })

async function openResupply() {
  resupplyOptions.value = await orderApi.resupplyOptions(detail.value!.id)
  if (resupplyOptions.value.length === 0) {
    ElMessage.warning('这笔订单现在没有能走的供应商商品（可能都下架、停用或在维护）')
    return
  }
  // 默认选还没试过的第一个，都试过就选第一个
  const first = resupplyOptions.value.find((o) => !o.tried) ?? resupplyOptions.value[0]
  resupplyForm.value = { supplier_product_id: first.supplier_product_id, remark: '' }
  resupplyVisible.value = true
}

async function resupply() {
  const { supplier_product_id: spId, remark } = resupplyForm.value
  if (!spId || !remark.trim()) {
    ElMessage.warning('请选择供应商商品并填写备注')
    return
  }
  resupplyVisible.value = false
  await act(() => orderApi.resupply(detail.value!.id, spId, remark.trim()), '已补单，正在提交给供应商，稍后点「刷新」看结果')
}

// ---- 等待处理订单重新提交（单笔从详情进，批量从列表勾选进）：先选供应商、再选运营商、再选商品，提交前二次确认差额 ----
const resubmitVisible = ref(false)
const resubmitOrders = ref<Order[]>([])
const resubmitFromDetail = ref(false)
const resubmitSuppliers = ref<ResubmitSupplier[]>([])
const resubmitForm = ref<{ supplier_id: number | undefined; operator: string; supplier_product_id: number | undefined; remark: string }>({
  supplier_id: undefined,
  operator: '',
  supplier_product_id: undefined,
  remark: '',
})

/** 金额字符串按分算，避免浮点误差 */
const cents = (v: string | number) => Math.round(Number(v) * 100)
const yuan = (c: number) => (c / 100).toFixed(2)

async function openResubmit(orders: Order[], fromDetail: boolean) {
  if (orders.some((o) => o.status !== 'held')) {
    ElMessage.warning('只能重新提交等待处理的订单，请只勾选等待处理订单')
    return
  }
  const faceValues = [...new Set(orders.map((o) => o.face_value))].sort((a, b) => a - b)
  if (faceValues.length > 1) {
    ElMessage.warning(`只能批量重新提交同一面值的订单，勾选的订单有 ${faceValues.join('、')} 元几种面值`)
    return
  }
  resubmitSuppliers.value = await orderApi.resubmitOptions()
  if (resubmitSuppliers.value.length === 0) {
    ElMessage.warning('现在没有启用中的供应商商品')
    return
  }
  const operators = [...new Set(orders.map((o) => o.operator))]
  resubmitOrders.value = orders
  resubmitFromDetail.value = fromDetail
  resubmitForm.value = { supplier_id: undefined, operator: operators.length === 1 ? operators[0] : '', supplier_product_id: undefined, remark: '' }
  resubmitVisible.value = true
}

const resubmitSupplier = computed(() => resubmitSuppliers.value.find((s) => s.supplier_id === resubmitForm.value.supplier_id))

/** 选中供应商的商品支持的运营商 */
const resubmitOperators = computed(() => {
  const codes = new Set(resubmitSupplier.value?.products.flatMap((p) => p.operators) ?? [])
  return Object.keys(operatorLabels).filter((code) => codes.has(code as OperatorCode))
})

/** 选中供应商、运营商下的商品，和订单同面值的排在前面 */
const resubmitProducts = computed(() => {
  const face = resubmitOrders.value[0]?.face_value
  return (resubmitSupplier.value?.products ?? [])
    .filter((p) => p.operators.includes(resubmitForm.value.operator as OperatorCode))
    .slice()
    .sort((a, b) => Number(b.face_value === face) - Number(a.face_value === face))
})

const resubmitProduct = computed(() => resubmitProducts.value.find((p) => p.supplier_product_id === resubmitForm.value.supplier_product_id))

watch(
  () => resubmitForm.value.supplier_id,
  (supplierId) => {
    // 打开弹窗时整个表单重置，supplier_id 变回空：保留默认的运营商（订单的运营商）
    if (supplierId === undefined) {
      return
    }
    // 换了供应商：优先选订单号码的运营商（批量时都一样才有），这家没有就保留当前的，再不行只有一个就选上
    const available = resubmitOperators.value
    const own = [...new Set(resubmitOrders.value.map((o) => o.operator as string))]
    if (own.length === 1 && available.includes(own[0])) {
      resubmitForm.value.operator = own[0]
    } else if (!available.includes(resubmitForm.value.operator)) {
      resubmitForm.value.operator = available.length === 1 ? available[0] : ''
    }
    resubmitForm.value.supplier_product_id = undefined
  },
)
watch(
  () => resubmitForm.value.operator,
  () => {
    resubmitForm.value.supplier_product_id = undefined
  },
)

/** 选好商品后的金额对比和要提醒的差异 */
const resubmitCheck = computed(() => {
  const product = resubmitProduct.value
  const orders = resubmitOrders.value
  if (!product || orders.length === 0) {
    return null
  }
  const sale = orders.reduce((sum, o) => sum + cents(o.sale_price), 0)
  const cost = cents(product.cost_price) * orders.length
  const diff = sale - cost
  const warnings: string[] = []
  const face = orders[0].face_value
  if (product.face_value !== face) {
    warnings.push(`商品面值 ${product.face_value} 元和订单面值 ${face} 元不一致，可能充错金额`)
  }
  if (diff < 0) {
    warnings.push(`成本高于扣款，${orders.length > 1 ? '合计' : ''}亏损 ${yuan(-diff)} 元`)
  }
  const unsupported = orders.filter((o) => !product.operators.includes(o.operator)).length
  if (unsupported) {
    warnings.push(`${unsupported} 笔订单的号码运营商这个商品不支持，会提交不了`)
  }
  // 单笔：和上次提交的成本比
  const lastCost = resubmitFromDetail.value ? detail.value?.attempts.at(-1)?.cost_price : undefined
  if (lastCost !== undefined && cents(lastCost) !== cents(product.cost_price)) {
    const change = cents(product.cost_price) - cents(lastCost)
    warnings.push(`成本比上次提交（${lastCost} 元）${change > 0 ? '高' : '低'} ${yuan(Math.abs(change))} 元`)
  }
  return { sale: yuan(sale), cost: yuan(cost), diff: yuan(diff), loss: diff < 0, warnings }
})

async function submitResubmit() {
  const { supplier_product_id: spId, remark } = resubmitForm.value
  const product = resubmitProduct.value
  const check = resubmitCheck.value
  if (!spId || !product || !check) {
    ElMessage.warning('请选择供应商、运营商和商品')
    return
  }
  const count = resubmitOrders.value.length
  const lines = [
    `${count > 1 ? `${count} 笔订单都` : '这笔订单'}会提交给：${resubmitSupplier.value!.supplier_name} · ${product.name}（面值 ${product.face_value} 元）`,
    `扣款${count > 1 ? '合计' : ''} ${check.sale} 元，成本${count > 1 ? '合计' : ''} ${check.cost} 元，差额 ${check.diff} 元`,
    ...check.warnings.map((w) => `⚠ ${w}`),
    '同一笔订单、不重复扣款，再失败会继续等待处理。确定提交吗？',
  ]
  try {
    await ElMessageBox.confirm(lines.join('\n'), '确认重新提交', {
      type: check.warnings.length ? 'warning' : 'info',
      confirmButtonText: '确定提交',
      customStyle: { whiteSpace: 'pre-line' },
    })
  } catch {
    return
  }
  resubmitVisible.value = false
  if (resubmitFromDetail.value) {
    await act(() => orderApi.resupply(detail.value!.id, spId, remark.trim()), '已重新提交，正在提交给供应商，稍后点「刷新」看结果')
    return
  }
  acting.value = true
  let outcome
  try {
    outcome = await orderApi.batchResupply(resubmitOrders.value.map((o) => o.id), spId, remark.trim())
    await reload()
  } finally {
    acting.value = false
  }
  if (outcome.failures.length === 0) {
    ElMessage.success(`已重新提交 ${outcome.succeeded} 笔，稍后刷新看结果`)
    return
  }
  const failed = outcome.failures.map((f) => `${f.order_no ?? f.id}：${f.message}`)
  await ElMessageBox.alert([`已提交 ${outcome.succeeded} 笔，没提交成 ${outcome.failures.length} 笔：`, ...failed].join('\n'), '批量重新提交', {
    type: 'warning',
    customStyle: { whiteSpace: 'pre-line' },
  }).catch(() => undefined)
}

/** 只重新读取详情，看处理进度和耗时 */
async function refreshDetail() {
  detailLoading.value = true
  try {
    detail.value = await orderApi.detail(detail.value!.id)
  } finally {
    detailLoading.value = false
  }
}

onMounted(async () => {
  await permission.load()
  list.load()
  // 售后单里点「查看订单」带 ?id= 进来：直接打开这笔订单的详情
  const id = Number(route.query.id)
  if (Number.isInteger(id) && id > 0) {
    openDetail({ id })
  }
  options.value = await orderApi.filterOptions()
})
</script>

<template>
  <el-card shadow="never">
    <el-alert
      v-if="props.abnormal"
      type="warning"
      :closable="false"
      show-icon
      class="tip-bar"
      title="两种情况会进这里：① 提交给供应商时接口异常（标「人工」）：上游回调或在详情里点「向供应商查单」拿到明确成功的，自动改成功并通知商户，明确失败的自动换下一个供应商（定时查单只记录）；人工置为成功 / 失败后会按同样的结果自动「手动回调」商户；② 下单超过 2 小时还没提交出去的。上游确认没有充上的，可以「手动补单」重新提交（同一笔订单，不重复扣款）。已提交、超过 2 小时没结果的是「超时」订单，不在这里：上游成功自动改成功，失败自动退款，都会通知商户。"
    />
    <el-alert
      v-if="props.held"
      type="warning"
      :closable="false"
      show-icon
      class="tip-bar"
      title="商品分类开了「压单」的订单，供应商明确失败后会进这里：不换下一家、不退款，商户后台显示「等待处理」。可以「重新提交」给任意启用中的供应商商品（同一笔订单，不重复扣款，再失败继续等待处理；勾选同一面值的订单可以批量提交给同一个商品），或「置为失败并退款」（会通知商户）。"
    />
    <el-alert
      v-if="props.cancelled"
      type="info"
      :closable="false"
      show-icon
      class="tip-bar"
      title="申请过撤单的订单（开放接口、商户后台、管理后台）。撤单中：已向上游申请撤单，上游失败直接失败退款并通知商户（不换下一家、不压单），上游已经充上的照常成功、记为撤单失败；充值通道不支持撤单、上游拒绝的也记为撤单失败，订单照常处理。详情里能看到每次撤单请求和上游的返回。"
    />
    <el-form inline @submit.prevent="search">
      <el-form-item>
        <el-input v-model="filters.keyword" placeholder="平台 / 商户订单号、提交单号" clearable style="width: 220px" />
      </el-form-item>
      <el-form-item>
        <el-input v-model="filters.batch_no" placeholder="批次号" clearable style="width: 210px" />
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.source" placeholder="来源" clearable style="width: 110px">
          <el-option v-for="o in toOptions(orderSourceLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-input
          v-model="filters.mobile"
          type="textarea"
          :autosize="{ minRows: 1, maxRows: 6 }"
          resize="none"
          placeholder="手机号，可批量粘贴（每行一个）"
          style="width: 220px"
        />
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.merchant_id" placeholder="商户" clearable filterable style="width: 140px">
          <el-option v-for="m in options.merchants" :key="m.id" :label="m.name" :value="m.id" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.supplier_id" placeholder="成功的供应商" clearable filterable style="width: 140px">
          <el-option v-for="s in options.suppliers" :key="s.id" :label="s.name" :value="s.id" />
        </el-select>
      </el-form-item>
      <el-form-item v-if="!fixedStatus">
        <el-select v-model="filters.status" placeholder="状态" clearable style="width: 120px">
          <el-option v-for="o in toOptions(orderStatusLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item v-if="props.cancelled">
        <el-select v-model="filters.cancel_status" placeholder="撤单状态" clearable style="width: 120px">
          <el-option v-for="o in toOptions(cancelStatusLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.operator" placeholder="运营商" clearable style="width: 90px">
          <el-option v-for="o in toOptions(operatorLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.province" placeholder="省份" clearable filterable style="width: 100px">
          <el-option v-for="p in options.provinces" :key="p" :label="p" :value="p" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.face_value" placeholder="面值" clearable style="width: 100px">
          <el-option v-for="v in options.face_values" :key="v" :label="`${v} 元`" :value="v" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          :start-placeholder="unlimitedDates ? '下单开始' : '默认当天'"
          end-placeholder="下单结束"
          style="width: 240px"
        />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
        <el-button @click="reset">重置</el-button>
        <el-button :icon="Download" :loading="exporting" @click="exportCsv">导出</el-button>
        <el-dropdown trigger="click" :disabled="selected.length === 0" class="copy-dropdown" @command="copySelected">
          <el-button :icon="DocumentCopy" :disabled="selected.length === 0">
            复制{{ selected.length ? `（${selected.length}）` : '' }}<el-icon class="el-icon--right"><ArrowDown /></el-icon>
          </el-button>
          <template #dropdown>
            <el-dropdown-menu>
              <el-dropdown-item v-for="(label, field) in copyLabels" :key="field" :command="field">{{ label }}</el-dropdown-item>
            </el-dropdown-menu>
          </template>
        </el-dropdown>
        <el-button v-if="canManage" plain :disabled="selected.length === 0" :loading="batchQuerying" @click="batchQuery">
          批量查单{{ selected.length ? `（${selected.length}）` : '' }}
        </el-button>
        <el-button v-if="canManage" type="primary" plain :disabled="selected.length === 0" @click="openNotify(selected, false)">
          批量手动回调{{ selected.length ? `（${selected.length}）` : '' }}
        </el-button>
        <el-button v-if="canManage && props.held" type="warning" plain :disabled="selected.length === 0" @click="openResubmit(selected, false)">
          批量重新提交{{ selected.length ? `（${selected.length}）` : '' }}
        </el-button>
      </el-form-item>
    </el-form>

    <div v-if="!fixedStatus" v-loading="summaryLoading" class="summary">
      <div class="summary-item">
        <div class="summary-label">订单数</div>
        <div class="summary-value">{{ summary?.order_count ?? '-' }}</div>
        <div v-if="!summary" class="summary-sub">&nbsp;</div>
        <div v-else class="summary-sub">
          成功 {{ summary.success_count }} · 失败 {{ summary.failed_count }} · 处理中 {{ summary.processing_count }}
          <span v-if="summary.abnormal_count" class="loss">（异常 {{ summary.abnormal_count }}）</span>
          <span v-if="summary.timeout_count" class="warn">（超时 {{ summary.timeout_count }}）</span>
          <span v-if="summary.held_count" class="loss">（等待处理 {{ summary.held_count }}）</span>
        </div>
      </div>
      <div class="summary-item">
        <div class="summary-label">成功率</div>
        <div class="summary-value">{{ summary?.success_rate ? `${summary.success_rate}%` : '-' }}</div>
        <div class="summary-sub">成功 /（成功 + 失败）</div>
      </div>
      <div class="summary-item">
        <div class="summary-label">成功金额（元）</div>
        <div class="summary-value">{{ summary?.amount ?? '-' }}</div>
        <div class="summary-sub">成功{{ summary ? ` ${summary.success_count} 单` : '订单' }}的扣款合计</div>
      </div>
      <div class="summary-item">
        <div class="summary-label">利润（元）</div>
        <div class="summary-value" :class="{ loss: summary?.profit.startsWith('-'), gain: summary && !summary.profit.startsWith('-') }">{{ summary?.profit ?? '-' }}</div>
        <div class="summary-sub">
          成功订单的扣款 − 成本<template v-if="summary && Number(summary.after_sale_refund) > 0"> − 售后退款 {{ summary.after_sale_refund }}</template>
        </div>
      </div>
      <div class="summary-item">
        <div class="summary-label">平均耗时</div>
        <div class="summary-value">{{ formatDuration(summary?.avg_duration) }}</div>
        <div class="summary-sub">成功订单：下单到成功</div>
      </div>
    </div>

    <el-table
      v-loading="loading || acting"
      :data="rows"
      border
      :row-class-name="rowClass"
      @selection-change="(rows: Order[]) => (selected = rows)"
    >
      <el-table-column type="selection" width="44" fixed="left" />
      <el-table-column prop="order_no" label="平台订单号" width="210" />
      <el-table-column prop="merchant_name" label="商户" min-width="110" />
      <el-table-column prop="merchant_order_no" label="商户订单号" min-width="150" />
      <el-table-column label="来源" width="200">
        <template #default="{ row }">
          <StatusTag :map="orderSourceLabels" :value="row.source" />
          <el-button v-if="row.batch_no" link type="primary" class="batch-no" @click="filterBatch(row.batch_no)">{{ row.batch_no }}</el-button>
        </template>
      </el-table-column>
      <el-table-column prop="product_name" label="商品名称" min-width="140" />
      <el-table-column label="号码" width="290" class-name="nowrap-cell">
        <template #default="{ row }">
          {{ row.mobile }}
          <span class="muted">{{ labelOf(operatorLabels, row.operator) }} {{ row.province }} {{ row.city ?? '' }}</span>
        </template>
      </el-table-column>
      <el-table-column label="面值 / 扣款" width="120" align="right">
        <template #default="{ row }">
          {{ row.face_value }} / {{ row.sale_price }}
          <div v-if="Number(row.after_sale_refund) > 0" class="muted">售后已退 {{ row.after_sale_refund }}</div>
        </template>
      </el-table-column>
      <el-table-column label="成本 / 利润" width="130" align="right">
        <template #default="{ row }">
          <template v-if="row.cost_price">
            {{ row.cost_price }} /
            <span :class="row.profit && row.profit.startsWith('-') ? 'loss' : 'gain'">{{ row.profit ?? '-' }}</span>
          </template>
          <span v-else class="muted">-</span>
        </template>
      </el-table-column>
      <el-table-column label="供应商" min-width="110">
        <template #default="{ row }">{{ row.supplier_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="供应商商品" min-width="130">
        <template #default="{ row }">{{ row.supplier_product_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="状态" width="150">
        <template #default="{ row }">
          <el-tooltip :disabled="!row.abnormal_reason" :content="row.abnormal_reason ?? ''" placement="top">
            <span>
              <StatusTag :map="orderStatusLabels" :value="row.status" />
              <el-tag v-if="row.abnormal && row.status !== 'abnormal'" type="danger" effect="dark" size="small" class="manual-tag">异常</el-tag>
              <el-tag v-if="row.manual_only" type="danger" size="small" class="manual-tag">人工</el-tag>
              <StatusTag v-if="row.cancel_status" :map="cancelStatusLabels" :value="row.cancel_status" class="manual-tag" />
            </span>
          </el-tooltip>
        </template>
      </el-table-column>
      <el-table-column prop="created_at" label="下单时间" width="170" />
      <el-table-column label="耗时" width="100" align="right">
        <template #default="{ row }">{{ formatDuration(row.duration) }}</template>
      </el-table-column>
      <el-table-column label="操作" width="80" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openDetail(row as Order)">详情</el-button>
        </template>
      </el-table-column>
    </el-table>

    <el-pagination
      v-model:current-page="page"
      v-model:page-size="perPage"
      class="pagination"
      :page-sizes="[10, 20, 30, 40, 50, 100, 200]"
      layout="total, sizes, prev, pager, next"
      :total="total"
      @current-change="list.load"
      @size-change="list.search"
    />
  </el-card>

  <el-drawer v-model="detailVisible" title="订单详情" size="min(1200px, 96vw)">
    <div v-loading="detailLoading || acting">
      <template v-if="detail">
        <div class="actions">
          <el-button @click="refreshDetail">刷新</el-button>
          <el-button v-if="canManage && detail.attempts.length" @click="query">向供应商查单</el-button>
          <el-button v-if="canManage && (detail.status === 'abnormal' || detail.status === 'timeout')" type="success" @click="confirmSuccess">置为成功</el-button>
          <el-button v-if="canManage && ['abnormal', 'timeout', 'held'].includes(detail.status)" type="danger" @click="confirmFailed">置为失败并退款</el-button>
          <el-button v-if="canReverse && detail.status === 'success'" type="danger" plain @click="reverse">冲正</el-button>
          <el-button
            v-if="canManage && ['pending', 'processing', 'timeout', 'held'].includes(detail.status) && detail.cancel_status !== 'cancelling'"
            type="warning"
            plain
            @click="cancelOrder"
          >撤单</el-button>
          <el-button v-if="canManage && (detail.status === 'abnormal' || detail.status === 'timeout')" type="primary" plain @click="openResupply">手动补单</el-button>
          <el-button v-if="canManage && detail.status === 'held'" type="primary" @click="openResubmit([detail], true)">重新提交</el-button>
          <el-button v-if="canManage" type="primary" plain @click="openNotify([detail], true)">手动回调</el-button>
          <router-link v-if="canViewAfterSales && detail.status === 'success'" :to="{ path: '/after-sale/list', query: { keyword: detail.order_no } }" class="after-sale-link">
            <el-button>售后单</el-button>
          </router-link>
        </div>

        <el-alert v-for="w in detail.warnings" :key="w" type="error" :closable="false" show-icon :title="w" class="warning" />

        <el-descriptions :column="3" border size="small">
          <el-descriptions-item label="平台订单号">{{ detail.order_no }}</el-descriptions-item>
          <el-descriptions-item label="商户订单号">{{ detail.merchant_order_no }}</el-descriptions-item>
          <el-descriptions-item label="状态">
            <StatusTag :map="orderStatusLabels" :value="detail.status" />
            <el-tag v-if="detail.abnormal && detail.status !== 'abnormal'" type="danger" effect="dark" size="small" class="manual-tag">异常</el-tag>
            <el-tag v-if="detail.manual_only" type="danger" size="small" class="manual-tag">人工处理单</el-tag>
            <StatusTag v-if="detail.cancel_status" :map="cancelStatusLabels" :value="detail.cancel_status" class="manual-tag" />
            <div v-if="detail.abnormal_reason" class="muted">{{ detail.abnormal_reason }}</div>
          </el-descriptions-item>
          <el-descriptions-item label="商户">{{ detail.merchant_name }}</el-descriptions-item>
          <el-descriptions-item label="来源">
            <StatusTag :map="orderSourceLabels" :value="detail.source" />
            <el-button v-if="detail.batch_no" link type="primary" class="batch-no" @click="filterBatch(detail.batch_no)">{{ detail.batch_no }}</el-button>
          </el-descriptions-item>
          <el-descriptions-item label="商品">{{ detail.product_name }}（{{ detail.product_code }}）</el-descriptions-item>
          <el-descriptions-item label="号码">
            {{ detail.mobile }}
            <el-button link type="primary" :icon="DocumentCopy" class="copy-mobile" @click="copyMobile">复制</el-button>
            {{ labelOf(operatorLabels, detail.operator) }} {{ detail.province }} {{ detail.city ?? '' }}
          </el-descriptions-item>
          <el-descriptions-item label="面值">{{ detail.face_value }} 元</el-descriptions-item>
          <el-descriptions-item label="扣款">
            {{ detail.sale_price }} 元
            <span v-if="Number(detail.after_sale_refund) > 0" class="muted">（售后已退 {{ detail.after_sale_refund }}）</span>
          </el-descriptions-item>
          <el-descriptions-item label="成本 / 利润">
            {{ detail.cost_price ?? '-' }} /
            <span :class="detail.profit && detail.profit.startsWith('-') ? 'loss' : 'gain'">{{ detail.profit ?? '-' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="下单时间">{{ detail.created_at }}</el-descriptions-item>
          <el-descriptions-item label="完成时间">{{ detail.finished_at ?? '-' }}</el-descriptions-item>
          <el-descriptions-item label="耗时">{{ formatDuration(detail.duration) }}</el-descriptions-item>
          <el-descriptions-item label="通知">
            <StatusTag :map="notifyStatusLabels" :value="detail.notify_status" />
            <span v-if="detail.manual_notified_at" class="muted">（{{ detail.manual_notified_at }} 手动回调）</span>
          </el-descriptions-item>
          <el-descriptions-item v-if="detail.fail_reason" label="失败原因" :span="3">{{ detail.fail_reason }}</el-descriptions-item>
        </el-descriptions>

        <h4>供应商提交</h4>
        <el-table :data="detail.attempts" border size="small" empty-text="还没有提交给供应商">
          <el-table-column type="expand">
            <template #default="{ row }">
              <div class="raw">
                <div><b>请求：</b>{{ row.request ?? '-' }}</div>
                <div><b>响应：</b>{{ row.response ?? '-' }}</div>
                <div>
                  <b>最后查单：</b>{{ row.last_queried_at ?? '-' }}
                  <template v-if="row.query_status">
                    <el-tag
                      v-if="httpCallLabel(row.query_http_status)"
                      :type="httpCallLabel(row.query_http_status)!.type"
                      size="small"
                      class="manual-tag"
                    >{{ httpCallLabel(row.query_http_status)!.label }}</el-tag>
                    <StatusTag :map="attemptStatusLabels" :value="row.query_status" class="manual-tag" />
                    {{ row.query_message ?? '' }}
                  </template>
                </div>
                <div v-if="row.last_queried_at"><b>查单请求：</b>{{ row.query_request ?? '-' }}</div>
                <div v-if="row.last_queried_at"><b>查单响应：</b>{{ row.query_response ?? '-' }}</div>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="供应商 / 商品" min-width="160">
            <template #default="{ row }">{{ row.supplier_name }} · {{ row.supplier_product_name }}</template>
          </el-table-column>
          <el-table-column prop="cost_price" label="成本" width="80" align="right" />
          <el-table-column label="状态" width="90">
            <template #default="{ row }"><StatusTag :map="attemptStatusLabels" :value="row.status" /></template>
          </el-table-column>
          <el-table-column label="说明" min-width="160">
            <template #default="{ row }">{{ row.message ?? '-' }}</template>
          </el-table-column>
          <el-table-column prop="submitted_at" label="提交时间" width="160" />
          <el-table-column label="供应商耗时" width="100" align="right">
            <template #default="{ row }">{{ formatDuration(row.duration) }}</template>
          </el-table-column>
          <el-table-column prop="attempt_no" label="提交单号" width="200" />
        </el-table>

        <template v-if="detail.cancels.length">
          <h4>撤单记录</h4>
          <el-table :data="detail.cancels" border size="small">
            <el-table-column type="expand">
              <template #default="{ row }">
                <div class="raw">
                  <div><b>请求：</b>{{ row.request ?? '-' }}</div>
                  <div><b>响应：</b>{{ row.response ?? '-' }}</div>
                </div>
              </template>
            </el-table-column>
            <el-table-column prop="created_at" label="时间" width="160" />
            <el-table-column label="来源" width="100">
              <template #default="{ row }"><StatusTag :map="cancelSourceLabels" :value="row.source" /></template>
            </el-table-column>
            <el-table-column label="结果" width="150">
              <template #default="{ row }"><StatusTag :map="cancelRecordStatusLabels" :value="row.status" /></template>
            </el-table-column>
            <el-table-column label="说明" min-width="200">
              <template #default="{ row }">{{ row.message ?? '-' }}</template>
            </el-table-column>
            <el-table-column label="原因" min-width="120">
              <template #default="{ row }">{{ row.reason ?? '-' }}</template>
            </el-table-column>
            <el-table-column label="提交单号" width="200">
              <template #default="{ row }">{{ row.attempt_no ?? '-' }}</template>
            </el-table-column>
          </el-table>
        </template>

        <h4>资金变动</h4>
        <el-table :data="detail.balance_logs" border size="small">
          <el-table-column label="类型" width="120">
            <template #default="{ row }">{{ labelOf(balanceTypeLabels, row.type) }}</template>
          </el-table-column>
          <el-table-column prop="amount" label="金额" width="120" align="right" />
          <el-table-column prop="balance_after" label="变动后余额" width="120" align="right" />
          <el-table-column prop="created_at" label="时间" />
        </el-table>

        <h4>通知商户</h4>
        <el-table :data="detail.notify_logs" border size="small" empty-text="还没有通知">
          <el-table-column prop="attempt_no" label="第几次" width="70" align="center" />
          <el-table-column prop="created_at" label="时间" width="160" />
          <el-table-column label="结果" width="80">
            <template #default="{ row }">
              <el-tag :type="row.success ? 'success' : 'danger'" size="small">{{ row.success ? '送达' : '失败' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="HTTP" width="70">
            <template #default="{ row }">{{ row.http_status ?? '-' }}</template>
          </el-table-column>
          <el-table-column label="商户响应" min-width="200">
            <template #default="{ row }">{{ row.response ?? '-' }}</template>
          </el-table-column>
        </el-table>
      </template>
    </div>
  </el-drawer>

  <el-dialog v-model="queryResultVisible" title="查单结果" width="980px">
    <template v-if="queryResult">
      <div class="query-result-head">
        <span class="muted">订单 {{ queryResult.orderNo }}</span>
        <span>
          订单状态：<StatusTag :map="orderStatusLabels" :value="queryResult.statusBefore" />
          <template v-if="queryResult.statusAfter !== queryResult.statusBefore">
            → <StatusTag :map="orderStatusLabels" :value="queryResult.statusAfter" />
          </template>
          <span v-else class="muted">（没变）</span>
        </span>
      </div>
      <el-alert
        v-if="queryResult.next"
        :title="queryResult.next"
        :type="queryNextType(queryResult.statusAfter)"
        :closable="false"
        show-icon
        class="query-result-next"
      />
      <el-table :data="queryResult.rows" border size="small" row-key="attempt_no" default-expand-all>
        <el-table-column type="expand" width="36">
          <template #default="{ row }">
            <div class="query-payloads">
              <div class="query-payload">
                <div class="query-payload-title">查单请求</div>
                <pre>{{ prettyPayload(row.request) }}</pre>
              </div>
              <div class="query-payload">
                <div class="query-payload-title">上游返回</div>
                <pre>{{ prettyPayload(row.response) }}</pre>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="供应商" min-width="100">
          <template #default="{ row }">{{ row.supplier_name ?? '-' }}</template>
        </el-table-column>
        <el-table-column prop="attempt_no" label="提交单号" width="195" />
        <el-table-column label="接口" width="155">
          <template #default="{ row }">
            <el-tag v-if="row.call" :type="row.call.type" size="small" disable-transitions>{{ row.call.label }}</el-tag>
            <span v-else class="muted">-</span>
          </template>
        </el-table-column>
        <el-table-column label="上游结果" width="140">
          <template #default="{ row }">
            <el-tag :type="row.outcome.type" size="small" disable-transitions>{{ row.outcome.label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="说明" min-width="165">
          <template #default="{ row }">
            <span v-if="row.message" class="query-result-message">{{ row.message }}</span>
            <span v-else class="muted">-</span>
          </template>
        </el-table-column>
        <el-table-column label="处理" width="115">
          <template #default="{ row }">
            <span v-if="row.applied">已按结果处理</span>
            <span v-else class="muted">已有结果，只记录</span>
          </template>
        </el-table-column>
      </el-table>
      <p class="muted query-result-tip">每行下面是这次查单的请求和上游返回，点左边的箭头可以收起；之后也可以在详情的「供应商提交」里点开查看。</p>
    </template>
    <template #footer>
      <el-button type="primary" @click="queryResultVisible = false">知道了</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="batchQueryVisible" title="批量查单结果" width="960px">
    <template v-if="batchQueryResult">
      <p class="batch-query-summary">
        共 {{ batchQueryResult.total }} 笔，查了 {{ batchQueryResult.queried }} 笔，其中 {{ batchQueryResult.changed }} 笔状态有变化
        <span v-if="batchQueryResult.total > batchQueryResult.queried">，{{ batchQueryResult.total - batchQueryResult.queried }} 笔没查</span>
      </p>
      <el-table :data="batchQueryResult.items" border size="small" max-height="520">
        <el-table-column label="平台订单号" width="190">
          <template #default="{ row }">{{ row.order_no ?? `#${row.id}` }}</template>
        </el-table-column>
        <el-table-column prop="mobile" label="手机号" width="115" />
        <el-table-column label="订单状态" width="190">
          <template #default="{ row }">
            <template v-if="row.status_before">
              <StatusTag :map="orderStatusLabels" :value="row.status_before" />
              <template v-if="row.status_after && row.status_after !== row.status_before">
                → <StatusTag :map="orderStatusLabels" :value="row.status_after" />
              </template>
            </template>
            <span v-else class="muted">-</span>
          </template>
        </el-table-column>
        <el-table-column label="供应商查单结果" min-width="380">
          <template #default="{ row }">
            <span v-if="row.error" :class="row.skipped ? 'muted' : 'loss'">{{ row.error }}</span>
            <div v-for="r in row.results" :key="r.attempt_no">
              {{ r.supplier_name ?? '-' }}：
              <el-tag :type="queryOutcomeLabel(r).type" size="small" disable-transitions>{{ queryOutcomeLabel(r).label }}</el-tag>
              <span v-if="r.message" class="muted"> {{ r.message }}</span>
              <span v-if="httpLabel(r.http_status)" class="loss"> {{ httpLabel(r.http_status) }}</span>
              <span v-if="!r.applied" class="muted">（已有结果，只记录）</span>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </template>
    <template #footer>
      <el-button type="primary" @click="batchQueryVisible = false">知道了</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="notifyVisible" :title="notifyFromDetail ? '手动回调' : `批量手动回调（${notifyOrders.length} 笔）`" width="620px">
    <el-alert type="warning" :closable="false" show-icon class="warning">
      订单会按你选的结果改，再推送给商户。<b>请先到上游核实充值结果</b>，选错会造成资损。
    </el-alert>
    <el-form label-width="96px">
      <el-form-item label="回调结果" required>
        <el-radio-group v-model="notifyForm.result">
          <el-radio-button value="success">成功</el-radio-button>
          <el-radio-button value="failed">失败（退款）</el-radio-button>
        </el-radio-group>
      </el-form-item>
      <el-form-item v-if="notifyEffects.length" label="会发生什么">
        <ul class="effects">
          <li v-for="line in notifyEffects" :key="line">{{ line }}</li>
        </ul>
      </el-form-item>
      <el-form-item label="备注" required>
        <el-input v-model="notifyForm.remark" type="textarea" :rows="2" maxlength="200" placeholder="必填，如：上游后台确认已到账" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="notifyVisible = false">取消</el-button>
      <el-button type="primary" @click="submitNotify">确认回调</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="resupplyVisible" title="手动补单" width="620px">
    <el-alert type="warning" :closable="false" show-icon class="warning">
      补单会把这笔订单（同一个订单号、不重复扣款）重新提交给下面选的供应商商品。
      <b>请先到上游后台确认原来的提交确实没有充上</b>，否则会重复充值。原来还在处理中的提交会记为「人工确认上游未成功」。
    </el-alert>
    <el-form label-width="96px">
      <el-form-item label="供应商商品">
        <el-select v-model="resupplyForm.supplier_product_id" style="width: 100%">
          <el-option
            v-for="o in resupplyOptions"
            :key="o.supplier_product_id"
            :value="o.supplier_product_id"
            :label="`${o.supplier_name} · ${o.supplier_product_name} · 成本 ${o.cost_price}${o.tried ? '（这笔订单提交过）' : ''}`"
          />
        </el-select>
      </el-form-item>
      <el-form-item label="备注" required>
        <el-input v-model="resupplyForm.remark" type="textarea" :rows="2" maxlength="200" placeholder="必填，如：已在上游后台确认没有这笔单" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="resupplyVisible = false">取消</el-button>
      <el-button type="primary" @click="resupply">确认补单</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="resubmitVisible" :title="resubmitFromDetail ? '重新提交' : `批量重新提交（${resubmitOrders.length} 笔）`" width="660px">
    <el-alert type="info" :closable="false" show-icon class="warning">
      之前的提交都是供应商明确失败。可以选任意启用中的供应商商品（不限这个商品绑定的），同一笔订单、不重复扣款，再失败会继续等待处理。
    </el-alert>
    <el-form label-width="96px">
      <el-form-item label="订单">
        <span v-if="resubmitOrders.length === 1">
          {{ resubmitOrders[0].order_no }} · {{ labelOf(operatorLabels, resubmitOrders[0].operator) }} · 面值 {{ resubmitOrders[0].face_value }} 元 · 扣款 {{ resubmitOrders[0].sale_price }} 元
        </span>
        <span v-else>{{ resubmitOrders.length }} 笔，面值都是 {{ resubmitOrders[0]?.face_value }} 元</span>
      </el-form-item>
      <el-form-item label="供应商" required>
        <el-select v-model="resubmitForm.supplier_id" filterable placeholder="先选供应商" style="width: 100%">
          <el-option v-for="s in resubmitSuppliers" :key="s.supplier_id" :label="s.supplier_name" :value="s.supplier_id" />
        </el-select>
      </el-form-item>
      <el-form-item label="运营商" required>
        <el-radio-group v-model="resubmitForm.operator" :disabled="!resubmitSupplier">
          <el-radio-button v-for="code in resubmitOperators" :key="code" :value="code">{{ labelOf(operatorLabels, code) }}</el-radio-button>
        </el-radio-group>
        <span v-if="resubmitSupplier && resubmitOperators.length === 0" class="muted">这个供应商没有可用的商品</span>
      </el-form-item>
      <el-form-item label="商品" required>
        <el-select
          v-model="resubmitForm.supplier_product_id"
          filterable
          :disabled="!resubmitSupplier || !resubmitForm.operator"
          :placeholder="!resubmitSupplier ? '先选供应商' : resubmitForm.operator ? '选择供应商商品' : '先选运营商'"
          style="width: 100%"
        >
          <el-option
            v-for="p in resubmitProducts"
            :key="p.supplier_product_id"
            :value="p.supplier_product_id"
            :label="`${p.name} · 面值 ${p.face_value} 元 · 成本 ${p.cost_price} 元`"
          >
            <span>{{ p.name }}</span>
            <span class="option-meta" :class="{ loss: p.face_value !== resubmitOrders[0]?.face_value }">面值 {{ p.face_value }} 元 · 成本 {{ p.cost_price }} 元</span>
          </el-option>
        </el-select>
      </el-form-item>
      <el-form-item v-if="resubmitCheck" label="金额">
        <div>
          扣款{{ resubmitOrders.length > 1 ? '合计' : '' }} {{ resubmitCheck.sale }} 元 − 成本{{ resubmitOrders.length > 1 ? '合计' : '' }} {{ resubmitCheck.cost }} 元 =
          差额 <b :class="resubmitCheck.loss ? 'loss' : 'gain'">{{ resubmitCheck.diff }}</b> 元
        </div>
      </el-form-item>
      <el-form-item v-if="resubmitCheck?.warnings.length" label="注意">
        <ul class="effects loss">
          <li v-for="w in resubmitCheck.warnings" :key="w">{{ w }}</li>
        </ul>
      </el-form-item>
      <el-form-item label="备注">
        <el-input v-model="resubmitForm.remark" type="textarea" :rows="2" maxlength="200" placeholder="选填，如：上游补货了，换一家提交" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="resubmitVisible = false">取消</el-button>
      <el-button type="primary" @click="submitResubmit">提交</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.query-result-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}

.query-result-next {
  margin-bottom: 12px;
}

.query-result-message {
  word-break: break-all;
}

.query-payloads {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
  padding: 4px 12px;
}

.query-payload {
  min-width: 0;
}

.query-payload-title {
  margin-bottom: 4px;
  font-size: 12px;
  font-weight: 600;
}

.query-payload pre {
  margin: 0;
  max-height: 220px;
  overflow: auto;
  padding: 8px 10px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
  font-size: 12px;
  line-height: 18px;
  white-space: pre-wrap;
  word-break: break-all;
}

.query-result-tip {
  margin: 10px 0 0;
  font-size: 12px;
}

.batch-query-summary {
  margin: 0 0 8px;
}

.after-sale-link {
  margin-left: 12px;
}

/* 号码列：号码后面的运营商、省、市不换行（市名长的地区以前会折成两行） */
:deep(.nowrap-cell .cell) {
  white-space: nowrap;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.tip-bar {
  margin-bottom: 16px;
}

.actions {
  display: flex;
  gap: 8px;
  margin-bottom: 16px;
}

.warning {
  margin-bottom: 12px;
}

.manual-tag {
  margin-left: 4px;
}

.effects {
  margin: 0;
  padding-left: 18px;
  line-height: 1.8;
}

:deep(.abnormal-row) {
  --el-table-tr-bg-color: #fef0f0;
}

.gain {
  color: #67c23a;
}

.summary {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 16px;
}

.summary-item {
  padding: 12px 16px;
  background: #f5f7fa;
  border-radius: 4px;
}

.summary-label,
.summary-sub {
  color: #909399;
  font-size: 12px;
}

.summary-value {
  margin: 4px 0;
  font-size: 22px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.option-meta {
  float: right;
  margin-left: 16px;
  color: #909399;
  font-size: 12px;
}

.option-meta.loss {
  color: var(--el-color-danger);
}

.loss {
  color: #f56c6c;
}

.warn {
  color: #e6a23c;
}

.copy-mobile {
  margin: 0 6px 0 2px;
  vertical-align: baseline;
}

.copy-dropdown {
  margin: 0 12px;
}

.batch-no {
  margin-left: 6px;
  font-size: 12px;
}

.actions .el-button + .el-button {
  margin-left: 0;
}

h4 {
  margin: 20px 0 8px;
}

.raw {
  padding: 0 16px;
  font-size: 12px;
  word-break: break-all;
  line-height: 20px;
}
</style>
