<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { afterSaleApi, type AfterSaleRefundOrder } from '@/api/afterSale'
import StatusTag from '@/components/StatusTag.vue'
import { usePermissionStore } from '@/stores/permission'
import { orderStatusLabels } from '@/utils/labels'
import { usePagedList } from '@/utils/paged'
import AfterSaleDetailDrawer from './AfterSaleDetailDrawer.vue'

/** 退过售后款的订单，一笔订单一行；售后退款不改订单状态，后端从退款记录联查 */
type Filters = {
  keyword: string
  mobile: string
  merchant_id: number | ''
  supplier_id: number | ''
  dates: [string, string] | null
}

const permission = usePermissionStore()
const canSeeCost = computed(() => permission.can('order.view') || permission.can('after_sale.refund'))
const canViewOrder = computed(() => permission.can('order.view'))

const summary = ref<{ order_count: number; refund_count: number; refund_amount: string } | null>(null)
const list = usePagedList<AfterSaleRefundOrder, Filters>(
  (params) => {
    const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] }
    return afterSaleApi.refundOrders(dates ? { ...rest, created_from: dates[0], created_to: dates[1] } : rest).then((result) => {
      summary.value = result.summary
      return result
    })
  },
  { keyword: '', mobile: '', merchant_id: '', supplier_id: '', dates: null },
  20,
)
const { rows, total, page, perPage, loading, filters } = list

const merchants = ref<{ id: number; name: string }[]>([])
const suppliers = ref<{ id: number; name: string }[]>([])

const detailVisible = ref(false)
const detailId = ref<number | null>(null)

function openAfterSale(row: AfterSaleRefundOrder) {
  detailId.value = row.after_sale_id
  detailVisible.value = true
}

onMounted(async () => {
  list.load()
  await permission.load()
  const options = await afterSaleApi.filterOptions()
  merchants.value = options.merchants
  suppliers.value = options.suppliers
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
        <el-select v-model="filters.supplier_id" placeholder="供应商" clearable filterable style="width: 140px">
          <el-option v-for="s in suppliers" :key="s.id" :label="s.name" :value="s.id" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          start-placeholder="退款日期"
          end-placeholder="结束日期"
          style="width: 250px"
        />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
        <el-button @click="list.reset()">重置</el-button>
      </el-form-item>
    </el-form>

    <p class="summary">
      退款订单 <b>{{ summary?.order_count ?? 0 }}</b> 笔，退款 <b>{{ summary?.refund_count ?? 0 }}</b> 次，合计 <b class="loss">{{ summary?.refund_amount ?? '0.00' }}</b> 元
    </p>

    <el-table v-loading="loading" :data="rows" border empty-text="没有退款订单">
      <el-table-column label="订单" min-width="210">
        <template #default="{ row }">
          <div>{{ row.order_no }}</div>
          <div class="muted">{{ row.merchant_order_no }}</div>
        </template>
      </el-table-column>
      <el-table-column label="商户" min-width="110">
        <template #default="{ row }">{{ row.merchant_name ?? '-' }}</template>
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
          <span v-else class="muted">已归档</span>
        </template>
      </el-table-column>
      <el-table-column label="扣款" width="100" align="right">
        <template #default="{ row }">{{ row.sale_price ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="退款金额" width="130" align="right">
        <template #default="{ row }">
          <span class="loss">{{ row.refund_amount }}</span>
          <div class="muted">
            {{ row.refund_count }} 次<template v-if="row.after_sale_refund && row.after_sale_refund !== row.refund_amount">，累计 {{ row.after_sale_refund }}</template>
          </div>
        </template>
      </el-table-column>
      <el-table-column v-if="canSeeCost" label="成本 / 利润" width="140" align="right">
        <template #default="{ row }">
          {{ row.cost_price ?? '-' }} /
          <span :class="row.profit?.startsWith('-') ? 'loss' : 'gain'">{{ row.profit ?? '-' }}</span>
        </template>
      </el-table-column>
      <el-table-column prop="category_name" label="售后分类" min-width="120" />
      <el-table-column prop="last_refund_at" label="最近退款时间" width="170" />
      <el-table-column label="下单时间" width="170">
        <template #default="{ row }">{{ row.order_created_at ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="操作" width="150" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openAfterSale(row as AfterSaleRefundOrder)">售后单</el-button>
          <router-link v-if="canViewOrder && row.order_status" :to="{ path: '/order/orders', query: { id: row.order_id } }" class="order-link">
            <el-button link type="primary">订单详情</el-button>
          </router-link>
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

  <AfterSaleDetailDrawer :id="detailId" v-model="detailVisible" @changed="list.load" />
</template>

<style scoped>
.summary {
  margin: 0 0 12px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.order-link {
  margin-left: 12px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.loss {
  color: #f56c6c;
}

.gain {
  color: #67c23a;
}
</style>
