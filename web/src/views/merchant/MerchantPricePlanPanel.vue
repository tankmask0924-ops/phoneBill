<script setup lang="ts">
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { computed, reactive, ref, watch } from 'vue'
import { merchantApi, type MerchantProduct, type PricePlan } from '@/api/merchant'
import type { OperatorCode } from '@/api/product'
import { labelOf, operatorLabels } from '@/utils/labels'

/**
 * 商户「商品与价格」抽屉里的「商品调价」（以前叫「定时调价」）：给这个商户的多个商品 / 运营商一起定一个生效时间调价，
 * 到点后一分钟内自动生效（MerchantPricePlanCrontab）。待生效的可以取消。
 */
const props = defineProps<{ merchantId: number; products: MerchantProduct[]; canPrice: boolean }>()

const statusLabels: Record<PricePlan['status'], { label: string; type: 'warning' | 'success' | 'info' }> = {
  pending: { label: '待生效', type: 'warning' },
  applied: { label: '已生效', type: 'success' },
  cancelled: { label: '已取消', type: 'info' },
}

const plans = ref<PricePlan[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const statusFilter = ref<'' | PricePlan['status']>('')

async function load() {
  loading.value = true
  try {
    const result = await merchantApi.pricePlans(props.merchantId, { page: page.value, per_page: 20, status: statusFilter.value || undefined })
    plans.value = result.data
    total.value = result.total
  } finally {
    loading.value = false
  }
}

watch(statusFilter, () => {
  page.value = 1
  load()
})
watch(
  () => props.merchantId,
  () => {
    page.value = 1
    statusFilter.value = ''
    load()
  },
  { immediate: true },
)

async function cancel(plan: PricePlan) {
  try {
    await ElMessageBox.confirm(`取消 ${plan.effective_at} 生效的调价（${plan.items.length} 项）吗？`, '取消商品调价', { type: 'warning' })
  } catch {
    return
  }
  await merchantApi.cancelPricePlan(props.merchantId, plan.id)
  ElMessage.success('已取消')
  await load()
}

function priceDiff(from: string | null, to: string): string {
  if (from === null) {
    return ''
  }
  const diff = Math.round((Number(to) - Number(from)) * 100) / 100
  return diff === 0 ? '不变' : diff > 0 ? `+${diff.toFixed(2)}` : diff.toFixed(2)
}

// ---- 新建 ----
interface DraftItem {
  key: string
  product_id: number
  product_name: string | null
  product_code: string | null
  face_value: number | null
  /** 商品分类，没分类的为 null */
  category_id: number | null
  operator: OperatorCode
  current: string | null
  price: string
}

const dialogVisible = ref(false)
const saving = ref(false)
const form = reactive({ effective_at: '', remark: '' })
const draftItems = ref<DraftItem[]>([])
const keyword = ref('')
/** 按商品分类筛选：'' 全部分类，0 未分类，其他是分类 id */
const categoryFilter = ref<number | ''>('')
const selected = ref<DraftItem[]>([])
const delta = ref<number | undefined>()

/** 这个商户已开通商品的分类（下拉选项），按名称排；有没分类的商品时最后加一个「未分类」 */
const categoryOptions = computed(() => {
  const names = new Map<number, string>()
  let uncategorized = false
  for (const p of props.products) {
    if (p.category_id === null) {
      uncategorized = true
    } else {
      names.set(p.category_id, p.category_name ?? `#${p.category_id}`)
    }
  }
  const options = [...names].map(([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label, 'zh-CN'))
  return uncategorized ? [...options, { value: 0, label: '未分类' }] : options
})

const visibleDraft = computed(() => {
  const k = keyword.value.trim().toLowerCase()
  const category = categoryFilter.value
  return draftItems.value.filter(
    (i) =>
      (category === '' || (i.category_id ?? 0) === category) &&
      (k === '' || (i.product_name ?? '').toLowerCase().includes(k) || (i.product_code ?? '').toLowerCase().includes(k)),
  )
})
const filledCount = computed(() => draftItems.value.filter((i) => i.price.trim() !== '').length)

function openCreate() {
  draftItems.value = props.products.flatMap((p) =>
    p.operators.map((op) => ({
      key: `${p.product_id}|${op}`,
      product_id: p.product_id,
      product_name: p.product_name,
      product_code: p.product_code,
      face_value: p.face_value,
      category_id: p.category_id,
      operator: op,
      current: p.prices[op] ?? null,
      price: '',
    })),
  )
  form.effective_at = ''
  form.remark = ''
  keyword.value = ''
  categoryFilter.value = ''
  delta.value = undefined
  dialogVisible.value = true
}

/** 勾选的行：新价格 = 现价 + 调整额（没有现价的跳过） */
function applyDelta() {
  if (delta.value === undefined || selected.value.length === 0) {
    ElMessage.warning('先勾选商品，再填调整金额')
    return
  }
  let count = 0
  for (const item of selected.value) {
    if (item.current !== null) {
      const next = Math.round((Number(item.current) + delta.value) * 100) / 100
      if (next > 0) {
        item.price = next.toFixed(2)
        count++
      }
    }
  }
  ElMessage.success(`已填入 ${count} 项的新价格`)
}

function disabledDate(date: Date): boolean {
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  return date < today
}

async function save() {
  if (!form.effective_at) {
    ElMessage.error('请选择生效时间')
    return
  }
  const items = draftItems.value.filter((i) => i.price.trim() !== '')
  if (items.length === 0) {
    ElMessage.error('至少填一个新价格')
    return
  }
  const bad = items.find((i) => !/^\d{1,9}(\.\d{1,2})?$/.test(i.price.trim()) || Number(i.price) <= 0)
  if (bad) {
    ElMessage.error(`「${bad.product_name}」${labelOf(operatorLabels, bad.operator)}价格格式不对，最多两位小数`)
    return
  }
  saving.value = true
  try {
    await merchantApi.createPricePlan(props.merchantId, {
      effective_at: form.effective_at,
      remark: form.remark,
      items: items.map((i) => ({ product_id: i.product_id, operator: i.operator, price: i.price.trim() })),
    })
    ElMessage.success(`已建好，${form.effective_at} 自动调价 ${items.length} 项`)
    dialogVisible.value = false
    statusFilter.value = ''
    page.value = 1
    await load()
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="toolbar">
    <el-radio-group v-model="statusFilter">
      <el-radio-button value="">全部</el-radio-button>
      <el-radio-button value="pending">待生效</el-radio-button>
      <el-radio-button value="applied">已生效</el-radio-button>
      <el-radio-button value="cancelled">已取消</el-radio-button>
    </el-radio-group>
    <span class="muted">到生效时间后一分钟内自动改价，只影响之后的订单；改价记在「调价记录」里，商户在「可下单商品」能看到即将生效的价格。</span>
    <el-button v-if="canPrice" type="primary" :icon="Plus" :disabled="products.length === 0" @click="openCreate">新建商品调价</el-button>
  </div>

  <el-table v-loading="loading" :data="plans" border row-key="id" empty-text="还没有商品调价">
    <el-table-column type="expand">
      <template #default="{ row }">
        <el-table :data="row.items" size="small" border class="items">
          <el-table-column label="商品" min-width="160">
            <template #default="{ row: item }">
              {{ item.product_name ?? `#${item.product_id}` }} <span class="muted">{{ item.product_code }}</span>
            </template>
          </el-table-column>
          <el-table-column label="运营商" width="80">
            <template #default="{ row: item }">{{ labelOf(operatorLabels, item.operator) }}</template>
          </el-table-column>
          <el-table-column label="调整为（元）" width="110" align="right" prop="price" />
          <el-table-column label="原价 / 现价" width="130" align="right">
            <template #default="{ row: item }">
              <template v-if="row.status === 'applied'">{{ item.old_price ?? '未设' }}</template>
              <template v-else>{{ item.current_price ?? '未设' }}</template>
              <span class="muted"> {{ priceDiff(row.status === 'applied' ? item.old_price : item.current_price, item.price) }}</span>
            </template>
          </el-table-column>
          <el-table-column label="执行结果" min-width="160">
            <template #default="{ row: item }">
              <el-tag v-if="item.result === 'applied'" type="success" size="small">已调</el-tag>
              <template v-else-if="item.result === 'skipped'">
                <el-tag type="danger" size="small">跳过</el-tag> <span class="muted">{{ item.result_message }}</span>
              </template>
              <span v-else class="muted">-</span>
            </template>
          </el-table-column>
        </el-table>
      </template>
    </el-table-column>
    <el-table-column prop="effective_at" label="生效时间" width="150" />
    <el-table-column label="状态" width="90">
      <template #default="{ row }">
        <el-tag :type="statusLabels[row.status as PricePlan['status']].type" size="small">{{ statusLabels[row.status as PricePlan['status']].label }}</el-tag>
      </template>
    </el-table-column>
    <el-table-column label="调价项" width="90" align="center">
      <template #default="{ row }">{{ row.items.length }} 项</template>
    </el-table-column>
    <el-table-column label="备注" min-width="160">
      <template #default="{ row }">{{ row.remark ?? '-' }}</template>
    </el-table-column>
    <el-table-column label="创建" min-width="170">
      <template #default="{ row }">
        {{ row.admin_name ?? '-' }} <span class="muted">{{ row.created_at }}</span>
      </template>
    </el-table-column>
    <el-table-column label="执行 / 取消" min-width="170">
      <template #default="{ row }">
        <span v-if="row.applied_at">{{ row.applied_at }}</span>
        <span v-else-if="row.cancelled_at">{{ row.cancelled_by_name ?? '-' }} <span class="muted">{{ row.cancelled_at }}</span></span>
        <span v-else class="muted">-</span>
      </template>
    </el-table-column>
    <el-table-column v-if="canPrice" label="操作" width="80">
      <template #default="{ row }">
        <el-button v-if="row.status === 'pending'" link type="danger" @click="cancel(row as PricePlan)">取消</el-button>
      </template>
    </el-table-column>
  </el-table>
  <el-pagination v-model:current-page="page" class="pagination" layout="total, prev, pager, next" :page-size="20" :total="total" @current-change="load" />

  <el-dialog v-model="dialogVisible" title="新建商品调价" width="900px" append-to-body>
    <el-form label-width="80px">
      <el-form-item label="生效时间" required>
        <el-date-picker
          v-model="form.effective_at"
          type="datetime"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DD HH:mm"
          :disabled-date="disabledDate"
          placeholder="选择生效时间"
          style="width: 220px"
        />
        <span class="muted tip">到点后一分钟内生效</span>
      </el-form-item>
      <el-form-item label="备注">
        <el-input v-model="form.remark" maxlength="255" placeholder="选填，只给平台看" />
      </el-form-item>
    </el-form>
    <div class="draft-toolbar">
      <el-select v-model="categoryFilter" placeholder="全部分类" clearable filterable style="width: 150px">
        <el-option v-for="c in categoryOptions" :key="c.value" :label="c.label" :value="c.value" />
      </el-select>
      <el-input v-model="keyword" placeholder="按商品名称 / 编码筛选" clearable style="width: 200px" />
      <span class="muted">勾选的统一</span>
      <el-input-number v-model="delta" :step="0.1" :precision="2" controls-position="right" placeholder="±金额" style="width: 130px" />
      <span class="muted">元</span>
      <el-button @click="applyDelta">填入新价格</el-button>
      <span class="muted">已填 {{ filledCount }} 项，新价格留空的不调</span>
    </div>
    <el-table
      :data="visibleDraft"
      border
      size="small"
      max-height="420"
      row-key="key"
      :empty-text="draftItems.length === 0 ? '这个商户还没有开通商品' : '没有符合筛选条件的商品'"
      @selection-change="(rows: DraftItem[]) => (selected = rows)"
    >
      <el-table-column type="selection" width="40" reserve-selection />
      <el-table-column label="商品" min-width="180">
        <template #default="{ row }">
          {{ row.product_name }} <span class="muted">{{ row.product_code }} · {{ row.face_value }} 元</span>
        </template>
      </el-table-column>
      <el-table-column label="运营商" width="80">
        <template #default="{ row }">{{ labelOf(operatorLabels, row.operator) }}</template>
      </el-table-column>
      <el-table-column label="现价（元）" width="100" align="right">
        <template #default="{ row }">{{ row.current ?? '未设' }}</template>
      </el-table-column>
      <el-table-column label="新价格（元）" width="150">
        <template #default="{ row }">
          <el-input v-model="row.price" size="small" placeholder="不调留空" style="width: 110px" />
        </template>
      </el-table-column>
      <el-table-column label="变化" width="80" align="right">
        <template #default="{ row }">
          <span v-if="row.price && row.current" class="muted">{{ priceDiff(row.current, row.price) }}</span>
        </template>
      </el-table-column>
    </el-table>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.toolbar,
.draft-toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}

.toolbar .muted {
  flex: 1;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.tip {
  margin-left: 8px;
}

.items {
  margin: 4px 16px;
  width: calc(100% - 32px);
}

.pagination {
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
