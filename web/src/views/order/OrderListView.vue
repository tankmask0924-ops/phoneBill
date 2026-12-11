<script setup lang="ts">
import StatusTag from '@/components/StatusTag.vue'
import { writeClipboard } from '@/utils/clipboard'
import { formatDuration, recentDays } from '@/utils/date'
import { usePagedList } from '@/utils/paged'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowDown, DocumentCopy, Download } from '@element-plus/icons-vue'
import { computed, onMounted, ref } from 'vue'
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
  type ResubmitSupplier,
  type ResupplyOption,
} from '@/api/order'
import {
  cancelStatusLabels,
  httpCallLabel,
  labelOf,
  operatorLabels,
  orderSourceLabels,
  orderStatusLabels,
  queryOutcomeLabel,
  toOptions,
} from '@/utils/labels'
import { usePermissionStore } from '@/stores/permission'
import { useTodoStore } from '@/stores/todo'
import BatchQueryResultDialog from './components/BatchQueryResultDialog.vue'
import ManualNotifyDialog from './components/ManualNotifyDialog.vue'
import OrderDetailDrawer from './components/OrderDetailDrawer.vue'
import QueryResultDialog, { type QueryResultView } from './components/QueryResultDialog.vue'
import ResubmitDialog from './components/ResubmitDialog.vue'
import ResupplyDialog from './components/ResupplyDialog.vue'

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
const queryResult = ref<QueryResultView | null>(null)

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

// ---- 手动回调（单笔从详情进，批量从列表勾选进）----
const notifyVisible = ref(false)
const notifyOrders = ref<Order[]>([])
/** 从详情打开的单笔回调：完成后刷新详情 */
const notifyFromDetail = ref(false)

function openNotify(orders: Order[], fromDetail: boolean) {
  notifyOrders.value = orders
  notifyFromDetail.value = fromDetail
  notifyVisible.value = true
}

async function submitNotify(result: NotifyResult, remark: string) {
  if (notifyFromDetail.value) {
    await act(() => orderApi.manualNotify(detail.value!.id, result, remark), '已按选的结果回调商户')
    return
  }
  acting.value = true
  let outcome
  try {
    outcome = await orderApi.batchNotify(notifyOrders.value.map((o) => o.id), result, remark)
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

/** 异常的行整行标红底 */
function rowClass({ row }: { row: Order }): string {
  return row.abnormal ? 'abnormal-row' : ''
}

// ---- 手动补单（异常、超时订单）----
const resupplyVisible = ref(false)
const resupplyOptions = ref<ResupplyOption[]>([])
async function openResupply() {
  resupplyOptions.value = await orderApi.resupplyOptions(detail.value!.id)
  if (resupplyOptions.value.length === 0) {
    ElMessage.warning('这笔订单现在没有能走的供应商商品（可能都下架、停用或在维护）')
    return
  }
  resupplyVisible.value = true
}

async function resupply(supplierProductId: number, remark: string) {
  await act(() => orderApi.resupply(detail.value!.id, supplierProductId, remark), '已补单，正在提交给供应商，稍后点「刷新」看结果')
}

// ---- 等待处理订单重新提交（单笔从详情进，批量从列表勾选进）：先选供应商、再选运营商、再选商品，提交前二次确认差额 ----
const resubmitVisible = ref(false)
const resubmitOrders = ref<Order[]>([])
const resubmitFromDetail = ref(false)
const resubmitSuppliers = ref<ResubmitSupplier[]>([])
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
  resubmitOrders.value = orders
  resubmitFromDetail.value = fromDetail
  resubmitVisible.value = true
}

async function submitResubmit(supplierProductId: number, remark: string) {
  if (resubmitFromDetail.value) {
    await act(() => orderApi.resupply(detail.value!.id, supplierProductId, remark), '已重新提交，正在提交给供应商，稍后点「刷新」看结果')
    return
  }
  acting.value = true
  let outcome
  try {
    outcome = await orderApi.batchResupply(resubmitOrders.value.map((o) => o.id), supplierProductId, remark)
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

  <OrderDetailDrawer
    v-model="detailVisible"
    :detail="detail"
    :loading="detailLoading || acting"
    :can-manage="canManage"
    :can-reverse="canReverse"
    :can-view-after-sales="canViewAfterSales"
    @refresh="refreshDetail"
    @query="query"
    @confirm-success="confirmSuccess"
    @confirm-failed="confirmFailed"
    @reverse="reverse"
    @cancel="cancelOrder"
    @resupply="openResupply"
    @resubmit="openResubmit([detail!], true)"
    @notify="openNotify([detail!], true)"
    @filter-batch="filterBatch"
  />
  <QueryResultDialog v-model="queryResultVisible" :result="queryResult" />
  <BatchQueryResultDialog v-model="batchQueryVisible" :result="batchQueryResult" />
  <ManualNotifyDialog v-model="notifyVisible" :orders="notifyOrders" :from-detail="notifyFromDetail" @confirm="submitNotify" />
  <ResupplyDialog v-model="resupplyVisible" :options="resupplyOptions" @confirm="resupply" />
  <ResubmitDialog
    v-model="resubmitVisible"
    :orders="resubmitOrders"
    :from-detail="resubmitFromDetail"
    :suppliers="resubmitSuppliers"
    :last-cost="resubmitFromDetail ? detail?.attempts.at(-1)?.cost_price : undefined"
    @confirm="submitResubmit"
  />
</template>

<style scoped>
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

.manual-tag {
  margin-left: 4px;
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

.loss {
  color: #f56c6c;
}

.warn {
  color: #e6a23c;
}

.copy-dropdown {
  margin: 0 12px;
}

.batch-no {
  margin-left: 6px;
  font-size: 12px;
}

</style>
