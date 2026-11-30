<script setup lang="ts">
import StatusTag from '@/components/StatusTag.vue'
import { formatDuration } from '@/utils/date'
import { usePagedList } from '@/utils/paged'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { Plus, WarningFilled } from '@element-plus/icons-vue'
import { computed, onMounted, reactive, ref } from 'vue'
import {
  type OperatorCode,
  type Product,
  type ProductCategory,
  productApi,
  productCategoryApi,
  type SupplierProduct,
} from '@/api/product'
import { labelOf, operatorLabels, provincesLabel, shelfStatusLabels, toOptions } from '@/utils/labels'
import { usePermissionStore } from '@/stores/permission'

const permission = usePermissionStore()
const canManage = computed(() => permission.can('product.manage'))

const list = usePagedList<Product, { keyword: string; category_id: string; face_value: string; status: string }>(productApi.list, {
  keyword: '',
  category_id: '',
  face_value: '',
  status: '',
})
const { rows, total, page, perPage, loading, filters } = list

const operatorOrder = Object.keys(operatorLabels) as OperatorCode[]

/** 商品分类，筛选和表单里选 */
const categories = ref<ProductCategory[]>([])

interface RouteRow {
  supplier_product_id: number
  priority: number
  supplier_product: SupplierProduct
}

const dialogVisible = ref(false)
const editing = ref<Product | null>(null)
const saving = ref(false)
const formRef = ref<FormInstance>()
const form = reactive({
  category_id: undefined as number | undefined,
  code: '',
  name: '',
  face_value: undefined as number | undefined,
  remark: '',
  routes: [] as RouteRow[],
  prices: {} as Partial<Record<OperatorCode, string>>,
})

/** 同面值的供应商商品，绑定时从这里选 */
const options = ref<SupplierProduct[]>([])
const optionsLoading = ref(false)
const unboundOptions = computed(() =>
  options.value.filter((o) => !form.routes.some((r) => r.supplier_product_id === o.id)),
)

/** 能参与选路的：供应商启用、供应商商品上架 */
function usable(o: SupplierProduct): boolean {
  return o.status === 'active' && o.supplier_status === 'active'
}

/**
 * 已下架 / 供应商已停用的默认不出现在选择列表里（绑了也不参与选路），勾选「显示已下架」后排在最后、灰色标出。
 * 已经绑着的照常留在下面的绑定表里。
 */
const showUnavailable = ref(false)
const hiddenCount = computed(() => unboundOptions.value.filter((o) => !usable(o)).length)
const pickableOptions = computed(() => (showUnavailable.value ? unboundOptions.value : unboundOptions.value.filter(usable)))

// 绑定时三级选择：先选供应商，再选运营商，最后选商品（选中即加入下表）
const pickSupplier = ref<number | undefined>()
const pickOperator = ref<OperatorCode | undefined>()
const pickProduct = ref<number | undefined>()
const supplierChoices = computed(() => {
  const seen = new Map<number, { id: number; name: string; disabled: boolean; usableCount: number }>()
  for (const o of pickableOptions.value) {
    let s = seen.get(o.supplier_id)
    if (!s) {
      s = { id: o.supplier_id, name: o.supplier_name ?? `#${o.supplier_id}`, disabled: o.supplier_status !== 'active', usableCount: 0 }
      seen.set(o.supplier_id, s)
    }
    if (usable(o)) {
      s.usableCount++
    }
  }
  // 有能用的商品的供应商排前面
  return [...seen.values()].sort((a, b) => Number(b.usableCount > 0) - Number(a.usableCount > 0))
})
const operatorChoices = computed(() => {
  const set = new Set(pickableOptions.value.filter((o) => o.supplier_id === pickSupplier.value).flatMap((o) => o.operators))
  return operatorOrder.filter((op) => set.has(op))
})
/** 能用的在前，再按成本价从低到高 */
const productChoices = computed(() =>
  pickableOptions.value
    .filter((o) => o.supplier_id === pickSupplier.value && pickOperator.value !== undefined && o.operators.includes(pickOperator.value))
    .sort((a, b) => Number(usable(b)) - Number(usable(a)) || Number(a.cost_price) - Number(b.cost_price)),
)

function supplierLabel(s: { name: string; disabled: boolean; usableCount: number }): string {
  if (s.disabled) {
    return `${s.name}（已停用）`
  }
  return s.usableCount === 0 ? `${s.name}（商品都已下架）` : s.name
}

/** 取消「显示已下架」后，已选的供应商 / 运营商不在列表里了就清掉 */
function onToggleUnavailable() {
  if (pickSupplier.value !== undefined && !supplierChoices.value.some((s) => s.id === pickSupplier.value)) {
    pickSupplier.value = undefined
    pickOperator.value = undefined
  } else if (pickOperator.value !== undefined && !operatorChoices.value.includes(pickOperator.value)) {
    pickOperator.value = undefined
  }
  pickProduct.value = undefined
}

function onPickSupplier() {
  pickOperator.value = operatorChoices.value.length === 1 ? operatorChoices.value[0] : undefined
  pickProduct.value = undefined
}

function onPickOperator() {
  pickProduct.value = undefined
}

/** 覆盖的运营商：绑定的供应商商品支持的运营商合起来 */
const covered = computed(() => {
  const set = new Set(form.routes.flatMap((r) => r.supplier_product.operators))
  return operatorOrder.filter((op) => set.has(op))
})

const rules = computed<FormRules>(() => ({
  category_id: [{ required: true, message: '请选择商品分类', trigger: 'change' }],
  name: [{ required: true, message: '请输入商品名称', trigger: 'blur' }],
  face_value: [{ required: true, message: '请输入面值', trigger: 'blur' }],
}))

async function loadOptions() {
  options.value = []
  showUnavailable.value = false
  pickSupplier.value = undefined
  pickOperator.value = undefined
  pickProduct.value = undefined
  if (!form.face_value) {
    return
  }
  optionsLoading.value = true
  try {
    options.value = await productApi.supplierProductOptions(form.face_value)
  } finally {
    optionsLoading.value = false
  }
}

function onFaceValueChange() {
  // 面值变了，已选的绑定都不再匹配
  form.routes = []
  form.prices = {}
  loadOptions()
}

function addRoute() {
  const option = options.value.find((o) => o.id === pickProduct.value)
  if (!option) {
    return
  }
  const maxPriority = Math.max(0, ...form.routes.map((r) => r.priority))
  form.routes.push({ supplier_product_id: option.id, priority: maxPriority + 1, supplier_product: option })
  // 保留供应商、运营商，方便接着加同一家的其他商品
  pickProduct.value = undefined
}

function removeRoute(index: number) {
  form.routes.splice(index, 1)
}

/** 按成本价从低到高重排优先级（1、2、3…），成本相同的保持原来的先后；只改表单，保存后生效 */
function sortByCost() {
  const sorted = form.routes
    .map((r, index) => ({ r, index }))
    .sort((a, b) => Number(a.r.supplier_product.cost_price) - Number(b.r.supplier_product.cost_price) || a.r.priority - b.r.priority || a.index - b.index)
    .map(({ r }, i) => ({ ...r, priority: i + 1 }))
  form.routes = sorted
  ElMessage.success('已按成本价从低到高重排优先级，点「保存」后生效')
}

/** 第三级商品选项：把选商品要看的信息写清楚 */
function optionLabel(o: SupplierProduct): string {
  const ops = o.operators.map((op) => labelOf(operatorLabels, op)).join('、')
  return `商品名称：${o.name} — 成本价：${o.cost_price} 元 — 面值：${o.face_value} 元 — 运营商：${ops} — 省份：${provincesLabel(o.provinces)}`
}

function unusableReason(o: SupplierProduct): string {
  return o.supplier_status !== 'active' ? '供应商已停用' : o.status !== 'active' ? '已下架' : ''
}

function openCreate() {
  editing.value = null
  Object.assign(form, { category_id: undefined, code: '', name: '', face_value: undefined, remark: '', routes: [], prices: {} })
  options.value = []
  dialogVisible.value = true
}

function openEdit(row: Product) {
  editing.value = row
  Object.assign(form, {
    category_id: row.category_id ?? undefined,
    code: row.code,
    name: row.name,
    face_value: row.face_value,
    remark: row.remark ?? '',
    routes: row.routes
      .filter((r) => r.supplier_product !== null)
      .map((r) => ({ supplier_product_id: r.supplier_product_id, priority: r.priority, supplier_product: r.supplier_product })),
    prices: { ...row.prices },
  })
  dialogVisible.value = true
  loadOptions()
}

async function save() {
  if (!(await formRef.value?.validate().catch(() => false))) {
    return
  }
  // 只提交覆盖的运营商的默认售价
  const prices: Partial<Record<OperatorCode, string>> = {}
  for (const op of covered.value) {
    const price = form.prices[op]?.trim()
    if (price) {
      if (!/^\d{1,9}(\.\d{1,2})?$/.test(price)) {
        ElMessage.error(`${labelOf(operatorLabels, op)}默认售价格式不对，最多两位小数`)
        return
      }
      prices[op] = price
    }
  }
  const data = {
    category_id: form.category_id,
    name: form.name,
    remark: form.remark,
    routes: form.routes.map((r) => ({ supplier_product_id: r.supplier_product_id, priority: r.priority })),
    prices,
  }
  saving.value = true
  try {
    const saved = editing.value
      ? await productApi.update(editing.value.id, data)
      : await productApi.create({ ...data, face_value: form.face_value })
    if (saved.warnings.length > 0) {
      ElMessage.warning({ message: `已保存，但有 ${saved.warnings.length} 条提醒，请在列表里查看`, duration: 4000 })
    } else {
      ElMessage.success('已保存')
    }
    dialogVisible.value = false
    await list.load()
  } finally {
    saving.value = false
  }
}

async function toggleStatus(row: Product) {
  const next = row.status === 'active' ? 'disabled' : 'active'
  try {
    await ElMessageBox.confirm(
      next === 'disabled' ? `下架后商户不能再买「${row.name}」，确定下架吗？` : `确定上架「${row.name}」吗？`,
      next === 'disabled' ? '下架' : '上架',
      { type: 'warning' },
    )
  } catch {
    return
  }
  await productApi.changeStatus(row.id, next)
  ElMessage.success(next === 'disabled' ? '已下架' : '已上架')
  await list.load()
}

/** 列表勾选的商品，批量上下架、删除用；翻页、查询后清空 */
const selected = ref<Product[]>([])
const batching = ref(false)

function onSelectionChange(value: Product[]) {
  selected.value = value
}

async function batchStatus(status: 'active' | 'disabled') {
  const names = selected.value.map((p) => p.name)
  const action = status === 'disabled' ? '下架' : '上架'
  try {
    await ElMessageBox.confirm(
      `${status === 'disabled' ? '下架后商户不能再买这些商品。' : ''}确定${action}选中的 ${names.length} 个商品吗？`,
      `批量${action}`,
      { type: 'warning' },
    )
  } catch {
    return
  }
  batching.value = true
  try {
    const result = await productApi.batchChangeStatus(selected.value.map((p) => p.id), status)
    ElMessage.success(result.skipped > 0 ? `已${action} ${result.changed} 个，${result.skipped} 个本来就是${action}状态` : `已${action} ${result.changed} 个`)
    await list.load()
  } finally {
    batching.value = false
  }
}

async function batchRemove() {
  try {
    await ElMessageBox.confirm(
      `删除后商户不能再买，绑定和默认售价一起清掉，历史订单仍保留名字。还有商户开通着、有充值中订单的会跳过。确定删除选中的 ${selected.value.length} 个商品吗？`,
      '批量删除',
      { type: 'warning' },
    )
  } catch {
    return
  }
  batching.value = true
  try {
    const result = await productApi.batchRemove(selected.value.map((p) => p.id))
    if (result.failed.length === 0) {
      ElMessage.success(`已删除 ${result.deleted} 个`)
    } else {
      await ElMessageBox.alert(
        `<p>已删除 ${result.deleted} 个，${result.failed.length} 个没删：</p>` +
          result.failed.map((f) => `<p>· ${escapeHtml(f.reason)}</p>`).join(''),
        '批量删除结果',
        { dangerouslyUseHTMLString: true, type: 'warning' },
      ).catch(() => undefined)
    }
    await list.load()
  } finally {
    batching.value = false
  }
}

function escapeHtml(text: string): string {
  return text.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!)
}

async function remove(row: Product) {
  try {
    await ElMessageBox.confirm(
      `删除后商户不能再买，绑定和默认售价一起清掉，历史订单仍保留名字。还有商户开通着的要先在商户里关闭。确定删除「${row.name}」吗？`,
      '删除',
      { type: 'warning' },
    )
  } catch {
    return
  }
  await productApi.remove(row.id)
  ElMessage.success('已删除')
  await list.load()
}

onMounted(async () => {
  await permission.load()
  list.load()
  categories.value = await productCategoryApi.list()
})
</script>

<template>
  <el-card shadow="never">
    <div class="toolbar">
      <el-form inline @submit.prevent="list.search">
        <el-form-item>
          <el-input v-model="filters.keyword" placeholder="名称 / 商品编码" clearable style="width: 180px" />
        </el-form-item>
        <el-form-item>
          <el-select v-model="filters.category_id" placeholder="全部分类" clearable style="width: 130px">
            <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="String(c.id)" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-input v-model="filters.face_value" placeholder="面值" clearable style="width: 90px" />
        </el-form-item>
        <el-form-item>
          <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 100px">
            <el-option v-for="o in toOptions(shelfStatusLabels)" :key="o.value" v-bind="o" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" native-type="submit">查询</el-button>
        </el-form-item>
      </el-form>
      <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新建平台商品</el-button>
    </div>

    <div v-if="canManage" class="batch-bar">
      <span class="muted">已选 {{ selected.length }} 个</span>
      <el-button size="small" :disabled="selected.length === 0" :loading="batching" @click="batchStatus('active')">批量上架</el-button>
      <el-button size="small" :disabled="selected.length === 0" :loading="batching" @click="batchStatus('disabled')">批量下架</el-button>
      <el-button size="small" type="danger" plain :disabled="selected.length === 0" :loading="batching" @click="batchRemove">批量删除</el-button>
    </div>

    <el-table v-loading="loading" :data="rows" border @selection-change="onSelectionChange">
      <el-table-column v-if="canManage" type="selection" width="44" />
      <el-table-column prop="id" label="ID" width="70" />
      <el-table-column label="分类" min-width="100">
        <template #default="{ row }">
          <span v-if="row.category_name">{{ row.category_name }}</span>
          <span v-else class="muted">未分类</span>
        </template>
      </el-table-column>
      <el-table-column prop="code" label="商品编码" min-width="110" />
      <el-table-column label="名称" min-width="140">
        <template #default="{ row }">
          {{ row.name }}
          <el-tooltip v-if="row.warnings.length > 0" placement="top">
            <template #content>
              <div v-for="w in row.warnings" :key="w">{{ w }}</div>
            </template>
            <el-icon class="warn"><WarningFilled /></el-icon>
          </el-tooltip>
        </template>
      </el-table-column>
      <el-table-column label="面值" width="80" align="right">
        <template #default="{ row }">{{ row.face_value }} 元</template>
      </el-table-column>
      <el-table-column label="默认售价" min-width="200">
        <template #default="{ row }">
          <span v-if="row.operators.length === 0" class="muted">未绑定供应商商品</span>
          <span v-for="op in row.operators" :key="op" class="price">
            {{ labelOf(operatorLabels, op) }} {{ row.prices[op] ?? '未设' }}
          </span>
        </template>
      </el-table-column>
      <el-table-column label="绑定" width="70" align="center">
        <template #default="{ row }">{{ row.routes.length }}</template>
      </el-table-column>
      <el-table-column label="昨日订单" width="90" align="right">
        <template #default="{ row }">{{ row.yesterday_stats?.order_count ?? 0 }}</template>
      </el-table-column>
      <el-table-column label="昨日成功率" width="100" align="right">
        <template #default="{ row }">
          {{ row.yesterday_stats?.success_rate != null ? `${row.yesterday_stats.success_rate}%` : '-' }}
        </template>
      </el-table-column>
      <el-table-column label="昨日平均耗时" width="110" align="right">
        <template #default="{ row }">{{ formatDuration(row.yesterday_stats?.avg_duration) }}</template>
      </el-table-column>
      <el-table-column label="状态" width="80">
        <template #default="{ row }"><StatusTag :map="shelfStatusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column label="操作" width="170" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openEdit(row as Product)">{{ canManage ? '编辑' : '查看' }}</el-button>
          <el-button
            v-if="canManage"
            link
            :type="row.status === 'active' ? 'danger' : 'success'"
            @click="toggleStatus(row as Product)"
          >
            {{ row.status === 'active' ? '下架' : '上架' }}
          </el-button>
          <el-button v-if="canManage" link type="danger" @click="remove(row as Product)">删除</el-button>
        </template>
      </el-table-column>
    </el-table>

    <el-pagination
      v-model:current-page="page"
      v-model:page-size="perPage"
      class="pagination"
      layout="total, sizes, prev, pager, next"
      :total="total"
      @current-change="list.load"
      @size-change="list.search"
    />
  </el-card>

  <el-dialog
    v-model="dialogVisible"
    :title="editing ? (canManage ? '编辑平台商品' : '查看平台商品') : '新建平台商品'"
    width="860px"
    @closed="formRef?.clearValidate()"
  >
    <el-form ref="formRef" :model="form" :rules="rules" label-width="96px" :disabled="!canManage">
      <el-row :gutter="16">
        <el-col :span="12">
          <el-form-item label="商品编码" prop="code">
            <el-input v-model="form.code" disabled placeholder="保存后按面值自动生成，如 HF100-001" />
          </el-form-item>
        </el-col>
        <el-col :span="12">
          <el-form-item label="名称" prop="name">
            <el-input v-model="form.name" maxlength="64" placeholder="如：新话费100" />
          </el-form-item>
        </el-col>
      </el-row>
      <el-form-item label="商品分类" prop="category_id">
        <el-select v-model="form.category_id" placeholder="选择商品分类" style="width: 240px">
          <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="c.id" />
        </el-select>
        <span v-if="categories.length === 0" class="tip">还没有分类，先到「商品分类」里添加</span>
      </el-form-item>
      <el-form-item label="面值（元）" prop="face_value">
        <el-input-number
          v-model="form.face_value"
          :min="1"
          :max="100000"
          :step="10"
          :disabled="!!editing"
          @change="onFaceValueChange"
        />
        <span class="tip">只能绑定同面值的供应商商品，建好后不能改</span>
      </el-form-item>

      <el-form-item label="供应商商品">
        <div class="routes">
          <div v-if="canManage" class="pick">
            <el-select
              v-model="pickSupplier"
              :loading="optionsLoading"
              :disabled="!form.face_value"
              :placeholder="form.face_value ? '① 选择供应商' : '先填写面值'"
              filterable
              class="pick-supplier"
              @change="onPickSupplier"
            >
              <el-option v-for="s in supplierChoices" :key="s.id" :label="supplierLabel(s)" :value="s.id">
                <span :class="{ unusable: s.usableCount === 0 }">{{ supplierLabel(s) }}</span>
              </el-option>
            </el-select>
            <el-select v-model="pickOperator" :disabled="!pickSupplier" placeholder="② 运营商" class="pick-operator" @change="onPickOperator">
              <el-option v-for="op in operatorChoices" :key="op" :label="labelOf(operatorLabels, op)" :value="op" />
            </el-select>
            <el-select
              v-model="pickProduct"
              :disabled="!pickOperator"
              placeholder="③ 选择商品，选中即加入下表"
              no-data-text="这家没有这个运营商的同面值商品了"
              filterable
              class="pick-product"
              @change="addRoute"
            >
              <el-option v-for="o in productChoices" :key="o.id" :label="optionLabel(o)" :value="o.id">
                <span :class="{ unusable: !usable(o) }">{{ optionLabel(o) }}</span>
                <el-tag v-if="!usable(o)" size="small" type="info" class="unusable-tag">{{ unusableReason(o) }}</el-tag>
              </el-option>
            </el-select>
          </div>
          <div v-if="canManage && hiddenCount > 0" class="pick-hidden">
            <el-checkbox v-model="showUnavailable" size="small" @change="onToggleUnavailable">
              显示已下架 / 供应商已停用的商品（{{ hiddenCount }} 个，绑了也不参与选路）
            </el-checkbox>
          </div>
          <el-table :data="form.routes" border size="small" empty-text="还没有绑定，商户下单会被拒绝">
            <el-table-column label="供应商" min-width="110">
              <template #default="{ row }">
                {{ row.supplier_product.supplier_name }}
                <el-tag v-if="row.supplier_product.supplier_status !== 'active'" size="small" type="info">已停用</el-tag>
              </template>
            </el-table-column>
            <el-table-column label="供应商商品" min-width="120">
              <template #default="{ row }">
                {{ row.supplier_product.name }}
                <el-tag v-if="row.supplier_product.status !== 'active'" size="small" type="info">已下架</el-tag>
              </template>
            </el-table-column>
            <el-table-column label="运营商" min-width="100">
              <template #default="{ row }">
                {{ row.supplier_product.operators.map((op: string) => labelOf(operatorLabels, op)).join('、') }}
              </template>
            </el-table-column>
            <el-table-column label="省份" min-width="90">
              <template #default="{ row }">{{ provincesLabel(row.supplier_product.provinces) }}</template>
            </el-table-column>
            <el-table-column label="成本价" width="80" align="right">
              <template #default="{ row }">{{ row.supplier_product.cost_price }}</template>
            </el-table-column>
            <el-table-column label="优先级" width="130">
              <template #default="{ row }">
                <el-input-number v-model="row.priority" :min="0" :max="9999" size="small" controls-position="right" />
              </template>
            </el-table-column>
            <el-table-column v-if="canManage" label="" width="60" align="center">
              <template #default="{ $index }">
                <el-button link type="danger" @click="removeRoute($index)">移除</el-button>
              </template>
            </el-table-column>
          </el-table>
          <div class="route-footer">
            <span class="tip">优先级数字越小越先用；相同时先用成本低的。只有支持该号码运营商、覆盖该号码省份的才会参与选路。</span>
            <el-button v-if="canManage" size="small" :disabled="form.routes.length < 2" @click="sortByCost">按成本价排优先级</el-button>
          </div>
        </div>
      </el-form-item>

      <el-form-item label="默认售价">
        <div v-if="covered.length === 0" class="tip">绑定供应商商品后，按覆盖的运营商分别设置</div>
        <div v-else class="prices">
          <div v-for="op in covered" :key="op" class="price-input">
            <span class="price-label">{{ labelOf(operatorLabels, op) }}</span>
            <el-input v-model="form.prices[op]" placeholder="不设可留空" style="width: 120px" />
          </div>
          <div class="tip">只用来给商户开通商品时带出初始价格，开通时可以改</div>
        </div>
      </el-form-item>
      <el-form-item label="备注">
        <el-input v-model="form.remark" maxlength="255" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">{{ canManage ? '取消' : '关闭' }}</el-button>
      <el-button v-if="canManage" type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.toolbar {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.batch-bar {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-bottom: 8px;
}

.batch-bar .muted {
  margin-right: 8px;
}

.warn {
  color: #e6a23c;
  vertical-align: middle;
  margin-left: 4px;
}

.price {
  margin-right: 12px;
  white-space: nowrap;
}

.muted,
.tip {
  color: #909399;
  font-size: 12px;
}

.tip {
  line-height: 20px;
  margin-left: 8px;
}

.routes {
  width: 100%;
}

.routes .tip {
  margin-left: 0;
}

.route-footer {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  margin-top: 4px;
}

.pick {
  display: flex;
  gap: 8px;
  width: 100%;
  margin-bottom: 8px;
}

.pick-supplier {
  width: 180px;
  flex: none;
}

.pick-operator {
  width: 110px;
  flex: none;
}

.pick-product {
  flex: 1;
  min-width: 0;
}

.pick-hidden {
  margin: -4px 0 4px;
}

.unusable {
  color: #a8abb2;
}

.unusable-tag {
  margin-left: 6px;
}

.prices {
  width: 100%;
}

.price-input {
  display: inline-flex;
  align-items: center;
  margin: 0 16px 8px 0;
}

.price-label {
  margin-right: 8px;
}

.prices .tip {
  margin-left: 0;
}
</style>
