<script setup lang="ts">
import AfterSaleCreateDialog from '@/components/AfterSaleCreateDialog.vue'
import AfterSaleDetailDialog from '@/components/AfterSaleDetailDialog.vue'
import StatusTag from '@/components/StatusTag.vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowDown, DocumentCopy, Download } from '@element-plus/icons-vue'
import { writeClipboard } from '@/utils/clipboard'
import { formatDuration, recentDays } from '@/utils/date'
import { cleanParams, submitExport } from '@/utils/export'
import { usePagedList } from '@/utils/paged'
import { onMounted, ref } from 'vue'
import { type Order, type OrderDetail, type OrderFilterOptions, type OrderSummary, portalApi } from '@/api/portal'
import { balanceTypeLabels, labelOf, operatorLabels, orderSourceLabels, orderStatusLabels, toOptions } from '@/utils/labels'

type Filters = {
  keyword: string
  batch_no: string
  source: string
  mobile: string
  status: string
  operator: string
  province: string
  face_value: number | ''
  category_id: number | ''
  dates: [string, string] | null
}

/** 日期范围拆成 created_from / created_to */
function toParams(params: Record<string, unknown>): Record<string, unknown> {
  const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] | null }
  return dates ? { ...rest, created_from: dates[0], created_to: dates[1] } : rest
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
  if (!force && key === summaryKey) {
    return
  }
  summaryKey = key
  const seq = ++summarySeq
  summaryLoading.value = true
  try {
    const result = await portalApi.orderSummary(conditions)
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

/** 点查询、撤单后：条件没变也要重新算汇总 */
let refreshSummary = true

const STATUS_TIPS: Record<string, string> = {
  abnormal: '订单处理异常，平台正在人工核实，结果出来后会回调通知',
  timeout: '超时未出结果，上游出结果后自动更新并回调通知',
  held: '订单等待平台处理，处理完成后会回调通知',
  cancelling: '已申请撤单，等上游结果：撤单成功订单失败退款，上游已经充上的照常成功，都会回调通知',
}

/** 还没出结果、没在撤单中的订单可以点撤单；能不能撤（商品没开撤单、通道不支持等）由服务端判断 */
function cancellable(o: Order): boolean {
  return !['success', 'failed', 'cancelling'].includes(o.status)
}

const cancelling = ref(false)

async function cancelOrder(o: Order) {
  try {
    await ElMessageBox.confirm(
      `撤单 ${o.order_no}（${o.mobile}，${o.face_value} 元）？撤单只是向上游申请：撤单成功订单失败并退款，上游已经充上的照常成功，结果都会回调通知。`,
      '撤单',
      { type: 'warning', confirmButtonText: '确认撤单' },
    )
  } catch {
    return
  }
  cancelling.value = true
  try {
    const result = await portalApi.cancelOrder(o.id)
    ElMessage.success(result.message)
    if (detail.value?.id === o.id) {
      detail.value = await portalApi.order(o.id)
    }
    refreshSummary = true
    await list.load()
  } finally {
    cancelling.value = false
  }
}

/** 筛选「充值中」时包含异常、超时、等待处理、撤单中的订单（都还没有结果） */
const statusOptions = toOptions(orderStatusLabels)
  .filter((o) => !['abnormal', 'timeout', 'held', 'cancelling'].includes(o.value))
  .map((o) => (o.value === 'processing' ? { ...o, label: '充值中（含异常、超时、等待处理、撤单中）' } : o))

const list = usePagedList<Order, Filters>(
  (params) => {
    const query = toParams(params)
    loadSummary(query, refreshSummary)
    refreshSummary = false
    return portalApi.orders(query)
  },
  { keyword: '', batch_no: '', source: '', mobile: '', status: '', operator: '', province: '', face_value: '', category_id: '', dates: recentDays() },
  20,
)
const { rows, total, page, perPage, loading, filters } = list

async function search() {
  refreshSummary = true
  await list.search()
}

const exporting = ref(false)

async function exportOrders() {
  exporting.value = true
  try {
    await submitExport('orders', toParams(cleanParams({ ...filters })))
  } finally {
    exporting.value = false
  }
}

/** 点列表里的批次号：只看这一批（按批次查不限时间） */
function filterBatch(batchNo: string) {
  filters.batch_no = batchNo
  filters.dates = null
  detailVisible.value = false
  search()
}

const detailVisible = ref(false)
const detail = ref<OrderDetail | null>(null)

async function openDetail(row: Order) {
  detail.value = null
  detailVisible.value = true
  detail.value = await portalApi.order(row.id)
}

// ---- 售后 ----
const createVisible = ref(false)
const createOrder = ref<Order | null>(null)
const afterSaleVisible = ref(false)
const afterSaleId = ref<number | null>(null)

/** 有未关闭的售后单就打开它，没有就发起；能不能发起（期限等）由服务端判断 */
function openAfterSale(o: Order) {
  if (o.after_sale_id !== null) {
    showAfterSale(o.after_sale_id)
    return
  }
  createOrder.value = o
  createVisible.value = true
}

function showAfterSale(id: number) {
  afterSaleId.value = id
  afterSaleVisible.value = true
}

/** 售后单状态有变化：刷新列表和打开着的订单详情 */
async function refreshAfterSale() {
  await list.load()
  if (detailVisible.value && detail.value) {
    detail.value = await portalApi.order(detail.value.id)
  }
}

// ---- 列表勾选、复制（和管理端一样） ----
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

const options = ref<OrderFilterOptions>({ provinces: [], face_values: [], categories: [] })

onMounted(async () => {
  list.load()
  options.value = await portalApi.orderFilterOptions()
})
</script>

<template>
  <el-card shadow="never">
    <el-form inline @submit.prevent="search">
      <el-form-item>
        <el-input v-model="filters.keyword" placeholder="平台 / 商户订单号" clearable style="width: 200px" />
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
        <el-select v-model="filters.operator" placeholder="运营商" clearable style="width: 100px">
          <el-option v-for="o in toOptions(operatorLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.province" placeholder="地区" clearable filterable style="width: 110px">
          <el-option v-for="p in options.provinces" :key="p" :label="p" :value="p" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.face_value" placeholder="面值" clearable style="width: 100px">
          <el-option v-for="v in options.face_values" :key="v" :label="`${v} 元`" :value="v" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.category_id" placeholder="分类" clearable style="width: 120px">
          <el-option v-for="c in options.categories" :key="c.id" :label="c.name" :value="c.id" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 130px">
          <el-option v-for="o in statusOptions" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          start-placeholder="默认最近 7 天"
          end-placeholder="下单结束"
          style="width: 240px"
        />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
        <el-button :icon="Download" :loading="exporting" @click="exportOrders">导出</el-button>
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
      </el-form-item>
    </el-form>

    <div v-loading="summaryLoading" class="summary">
      <div class="summary-item">
        <div class="summary-label">订单数</div>
        <div class="summary-value">{{ summary?.order_count ?? '-' }}</div>
        <div class="summary-sub">成功 {{ summary?.success_count ?? '-' }} · 失败 {{ summary?.failed_count ?? '-' }} · 充值中 {{ summary?.processing_count ?? '-' }}</div>
      </div>
      <div class="summary-item">
        <div class="summary-label">成功率</div>
        <div class="summary-value">{{ summary?.success_rate ? `${summary.success_rate}%` : '-' }}</div>
        <div class="summary-sub">成功 /（成功 + 失败）</div>
      </div>
      <div class="summary-item">
        <div class="summary-label">消费金额（元）</div>
        <div class="summary-value">{{ summary?.amount ?? '-' }}</div>
        <div class="summary-sub">成功订单的扣款合计</div>
      </div>
      <div class="summary-item">
        <div class="summary-label">平均耗时</div>
        <div class="summary-value">{{ formatDuration(summary?.avg_duration) }}</div>
        <div class="summary-sub">成功订单：下单到成功</div>
      </div>
    </div>

    <el-table v-loading="loading" :data="rows" border @selection-change="(items: Order[]) => (selected = items)">
      <el-table-column type="selection" width="44" fixed="left" />
      <el-table-column prop="order_no" label="平台订单号" width="210" />
      <el-table-column prop="merchant_order_no" label="商户订单号" min-width="160" />
      <el-table-column label="来源" width="200">
        <template #default="{ row }">
          <StatusTag :map="orderSourceLabels" :value="row.source" />
          <el-button v-if="row.batch_no" link type="primary" class="batch-no" @click="filterBatch(row.batch_no)">{{ row.batch_no }}</el-button>
        </template>
      </el-table-column>
      <el-table-column prop="product_name" label="商品" min-width="110" />
      <el-table-column label="号码" width="180">
        <template #default="{ row }">
          {{ row.mobile }}
          <span class="muted">{{ labelOf(operatorLabels, row.operator) }} {{ row.province }}</span>
        </template>
      </el-table-column>
      <el-table-column label="面值 / 扣款" width="120" align="right">
        <template #default="{ row }">
          {{ row.face_value }} / {{ row.amount }}
          <div v-if="Number(row.after_sale_refund) > 0" class="muted">售后已退 {{ row.after_sale_refund }}</div>
        </template>
      </el-table-column>
      <el-table-column label="状态" width="150">
        <template #default="{ row }">
          <el-tooltip :disabled="!STATUS_TIPS[row.status]" :content="STATUS_TIPS[row.status] ?? ''" placement="top">
            <span><StatusTag :map="orderStatusLabels" :value="row.status" /></span>
          </el-tooltip>
        </template>
      </el-table-column>
      <el-table-column prop="created_at" label="下单时间" width="170" />
      <el-table-column label="完成时间" width="170">
        <template #default="{ row }">{{ row.finished_at ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="耗时" width="100" align="right">
        <template #default="{ row }">{{ formatDuration(row.duration) }}</template>
      </el-table-column>
      <el-table-column label="操作" width="150" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openDetail(row as Order)">详情</el-button>
          <el-button v-if="row.status === 'success'" link type="primary" @click="openAfterSale(row as Order)">
            {{ row.after_sale_id !== null ? '查看售后' : '售后' }}
          </el-button>
          <el-button v-if="cancellable(row as Order)" link type="warning" :disabled="cancelling" @click="cancelOrder(row as Order)">撤单</el-button>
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

  <el-dialog v-model="detailVisible" title="订单详情" width="680px">
    <div v-loading="!detail">
      <template v-if="detail">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="平台订单号">{{ detail.order_no }}</el-descriptions-item>
          <el-descriptions-item label="商户订单号">{{ detail.merchant_order_no }}</el-descriptions-item>
          <el-descriptions-item label="来源"><StatusTag :map="orderSourceLabels" :value="detail.source" /></el-descriptions-item>
          <el-descriptions-item label="批次号">
            <el-button v-if="detail.batch_no" link type="primary" @click="filterBatch(detail.batch_no)">{{ detail.batch_no }}</el-button>
            <template v-else>-</template>
          </el-descriptions-item>
          <el-descriptions-item label="商品">{{ detail.product_name }}（{{ detail.product_code }}）</el-descriptions-item>
          <el-descriptions-item label="号码">
            {{ detail.mobile }}
            <el-button link type="primary" :icon="DocumentCopy" class="copy-mobile" @click="copyMobile">复制</el-button>
            {{ labelOf(operatorLabels, detail.operator) }} {{ detail.province }}
          </el-descriptions-item>
          <el-descriptions-item label="面值">{{ detail.face_value }} 元</el-descriptions-item>
          <el-descriptions-item label="扣款">{{ detail.amount }} 元</el-descriptions-item>
          <el-descriptions-item v-if="Number(detail.after_sale_refund) > 0" label="售后退款" :span="2">{{ detail.after_sale_refund }} 元</el-descriptions-item>
          <el-descriptions-item label="状态">
            <StatusTag :map="orderStatusLabels" :value="detail.status" />
            <div v-if="STATUS_TIPS[detail.status]" class="muted">{{ STATUS_TIPS[detail.status] }}</div>
          </el-descriptions-item>
          <el-descriptions-item label="完成时间">{{ detail.finished_at ?? '-' }}</el-descriptions-item>
          <el-descriptions-item label="耗时">{{ formatDuration(detail.duration) }}</el-descriptions-item>
          <el-descriptions-item v-if="detail.fail_reason" label="失败原因" :span="2">{{ detail.fail_reason }}</el-descriptions-item>
        </el-descriptions>
        <h4>资金变动</h4>
        <el-table :data="detail.balance_logs" border size="small">
          <el-table-column label="类型" width="120">
            <template #default="{ row }">{{ labelOf(balanceTypeLabels, row.type) }}</template>
          </el-table-column>
          <el-table-column prop="amount" label="金额（元）" width="120" align="right" />
          <el-table-column prop="balance_after" label="变动后余额" width="120" align="right" />
          <el-table-column prop="created_at" label="时间" />
        </el-table>
      </template>
    </div>
    <template v-if="detail && (cancellable(detail) || detail.status === 'success')" #footer>
      <el-button v-if="cancellable(detail)" type="warning" plain :loading="cancelling" @click="cancelOrder(detail)">撤单</el-button>
      <el-button v-else type="primary" plain @click="openAfterSale(detail)">{{ detail.after_sale_id !== null ? '查看售后' : '发起售后' }}</el-button>
    </template>
  </el-dialog>

  <AfterSaleCreateDialog v-model="createVisible" :order="createOrder" @opened="(id) => (showAfterSale(id), refreshAfterSale())" />
  <AfterSaleDetailDialog :id="afterSaleId" v-model="afterSaleVisible" @changed="refreshAfterSale" />
</template>

<style scoped>
.summary {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 16px;
}

.summary-item {
  padding: 12px 16px;
  background: #f5f7fa;
  border-radius: 4px;
}

.summary-label {
  color: #909399;
  font-size: 13px;
}

.summary-value {
  margin: 4px 0;
  font-size: 22px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.summary-sub {
  color: #909399;
  font-size: 12px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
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

h4 {
  margin: 20px 0 8px;
}
</style>
