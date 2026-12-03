<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { afterSaleApi, afterSaleCategoryApi, type AfterSaleRow, type AfterSaleStatusCounts } from '@/api/afterSale'
import StatusTag from '@/components/StatusTag.vue'
import { useTodoStore } from '@/stores/todo'
import { formatDuration } from '@/utils/date'
import { afterSaleStatusLabels, labelOf, orderStatusLabels, toOptions } from '@/utils/labels'
import { usePagedList } from '@/utils/paged'
import AfterSaleDetailDrawer from './AfterSaleDetailDrawer.vue'

type Filters = {
  keyword: string
  mobile: string
  merchant_id: number | ''
  category_id: number | ''
  status: string
  dates: [string, string] | null
}

const route = useRoute()
const todoStore = useTodoStore()

/** 默认全部状态、不限日期。右下角提醒带 ?status=pending、订单详情带 ?keyword=订单号 进来 */
function fromQuery(): Pick<Filters, 'keyword' | 'status'> {
  const { keyword, status } = route.query
  return { keyword: typeof keyword === 'string' ? keyword : '', status: typeof status === 'string' && status in afterSaleStatusLabels ? status : '' }
}

const counts = ref<AfterSaleStatusCounts | null>(null)
const statusTabs = [{ value: '', label: '全部' }, ...toOptions(afterSaleStatusLabels)]

const list = usePagedList<AfterSaleRow, Filters>(
  (params) => {
    const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] }
    return afterSaleApi.list(dates ? { ...rest, created_from: dates[0], created_to: dates[1] } : rest).then((result) => {
      counts.value = result.status_counts
      return result
    })
  },
  { keyword: '', mobile: '', merchant_id: '', category_id: '', status: '', dates: null },
  20,
)
const { rows, total, page, perPage, loading, filters } = list
Object.assign(filters, fromQuery())

// 已经在这个页面时点提醒：地址变了就按新条件查
watch(
  () => route.query,
  () => {
    if (route.name === 'after-sales') {
      Object.assign(filters, fromQuery())
      list.search()
    }
  },
)

const merchants = ref<{ id: number; name: string }[]>([])
const categories = ref<{ id: number; name: string }[]>([])

const detailVisible = ref(false)
const detailId = ref<number | null>(null)

function openDetail(row: AfterSaleRow) {
  detailId.value = row.id
  detailVisible.value = true
}

function refresh() {
  list.load()
  todoStore.refreshAfterSales(true).catch(() => {})
}

/** 轮询到待处理数变了：列表跟着刷新 */
const pendingCount = computed(() => todoStore.afterSaleCount)
watch(pendingCount, () => list.load())

onMounted(async () => {
  list.load()
  const [options, all] = await Promise.all([afterSaleApi.filterOptions(), afterSaleCategoryApi.list()])
  merchants.value = options.merchants
  categories.value = all
})
</script>

<template>
  <el-card shadow="never">
    <el-form inline @submit.prevent="list.search">
      <el-form-item>
        <el-input v-model.trim="filters.keyword" placeholder="平台 / 商户订单号、售后单号" clearable style="width: 220px" />
      </el-form-item>
      <el-form-item>
        <el-input v-model.trim="filters.mobile" placeholder="手机号" clearable style="width: 140px" />
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.merchant_id" placeholder="商户" clearable filterable style="width: 140px">
          <el-option v-for="m in merchants" :key="m.id" :label="m.name" :value="m.id" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.category_id" placeholder="分类" clearable style="width: 140px">
          <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="c.id" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          start-placeholder="发起日期"
          end-placeholder="结束日期"
          style="width: 250px"
        />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
        <el-button @click="list.reset()">重置</el-button>
      </el-form-item>
    </el-form>

    <el-radio-group v-model="filters.status" class="tabs" @change="list.search">
      <el-radio-button v-for="o in statusTabs" :key="o.value" :value="o.value">{{ o.label }}（{{ counts?.[(o.value || 'all') as keyof AfterSaleStatusCounts] ?? 0 }}）</el-radio-button>
    </el-radio-group>

    <el-table v-loading="loading" :data="rows" border empty-text="没有售后单">
      <el-table-column label="售后单" width="90">
        <template #default="{ row }">#{{ row.id }}</template>
      </el-table-column>
      <el-table-column label="商户" min-width="110">
        <template #default="{ row }">{{ row.merchant_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column prop="category_name" label="售后分类" min-width="120" />
      <el-table-column label="状态" width="100">
        <template #default="{ row }"><StatusTag :map="afterSaleStatusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column label="售后耗时" width="150" align="right">
        <template #default="{ row }">
          {{ formatDuration(row.duration) }}
          <div v-if="row.status !== 'closed'" class="muted">进行中</div>
        </template>
      </el-table-column>
      <el-table-column label="订单" min-width="210">
        <template #default="{ row }">
          <div>{{ row.order_no }}</div>
          <div class="muted">{{ row.merchant_order_no }}</div>
        </template>
      </el-table-column>
      <el-table-column label="号码 / 商品" min-width="170">
        <template #default="{ row }">
          <div>{{ row.mobile }}</div>
          <div class="muted">{{ row.product_name }}（{{ row.face_value }} 元）</div>
        </template>
      </el-table-column>
      <el-table-column label="供应商" min-width="110">
        <template #default="{ row }">{{ row.supplier_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="供应商商品" min-width="130">
        <template #default="{ row }">{{ row.supplier_product_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="订单状态" width="130">
        <template #default="{ row }">
          <StatusTag v-if="row.order_status" :map="orderStatusLabels" :value="row.order_status" />
          <span v-else class="muted">{{ labelOf(orderStatusLabels, row.order_status) }}</span>
        </template>
      </el-table-column>
      <el-table-column label="扣款 / 已退" width="130" align="right">
        <template #default="{ row }">{{ row.sale_price ?? '-' }} / {{ row.after_sale_refund ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="等待处理自" width="170">
        <template #default="{ row }">{{ row.pending_since ?? '-' }}</template>
      </el-table-column>
      <el-table-column prop="created_at" label="发起时间" width="170" />
      <el-table-column label="操作" width="80" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openDetail(row as AfterSaleRow)">{{ row.status === 'closed' ? '查看' : '处理' }}</el-button>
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

  <AfterSaleDetailDrawer :id="detailId" v-model="detailVisible" @changed="refresh" />
</template>

<style scoped>
.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.tabs {
  margin-bottom: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}
</style>
