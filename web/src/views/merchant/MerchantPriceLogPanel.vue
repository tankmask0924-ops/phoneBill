<script setup lang="ts">
import { ref, watch } from 'vue'
import { merchantApi, type MerchantProduct, type PriceLog } from '@/api/merchant'
import { labelOf, operatorLabels, toOptions } from '@/utils/labels'

/** 商户「商品与价格」抽屉里的「调价记录」：手动改价、商品调价，每个变了的运营商一条，新的在前 */
const props = defineProps<{ merchantId: number; products: MerchantProduct[] }>()

const sourceLabels: Record<string, string> = { initial: '上线时的价格', manual: '手动改价', schedule: '商品调价' }

const logs = ref<PriceLog[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const productId = ref<number | undefined>()
const operator = ref<string | undefined>()

async function load() {
  loading.value = true
  try {
    const result = await merchantApi.priceLogs(props.merchantId, { page: page.value, per_page: 20, product_id: productId.value, operator: operator.value })
    logs.value = result.data
    total.value = result.total
  } finally {
    loading.value = false
  }
}

watch([productId, operator], () => {
  page.value = 1
  load()
})
watch(
  () => props.merchantId,
  () => {
    productId.value = undefined
    operator.value = undefined
    page.value = 1
    load()
  },
  { immediate: true },
)

defineExpose({ load })

function diff(log: PriceLog): { text: string; cls: string } {
  if (log.old_price === null || log.new_price === null) {
    return { text: '', cls: '' }
  }
  const d = Math.round((Number(log.new_price) - Number(log.old_price)) * 100) / 100
  return d > 0 ? { text: `+${d.toFixed(2)}`, cls: 'up' } : { text: d.toFixed(2), cls: 'down' }
}
</script>

<template>
  <div class="toolbar">
    <el-select v-model="productId" placeholder="全部商品" clearable filterable style="width: 220px">
      <el-option v-for="p in products" :key="p.product_id" :label="`${p.product_name}（${p.product_code}）`" :value="p.product_id" />
    </el-select>
    <el-select v-model="operator" placeholder="全部运营商" clearable style="width: 120px">
      <el-option v-for="o in toOptions(operatorLabels)" :key="o.value" v-bind="o" />
    </el-select>
  </div>
  <el-table v-loading="loading" :data="logs" border empty-text="还没有调价记录">
    <el-table-column prop="created_at" label="时间" width="170" />
    <el-table-column label="商品" min-width="170">
      <template #default="{ row }">
        {{ row.product_name ?? `#${row.product_id}` }} <span class="muted">{{ row.product_code }}</span>
      </template>
    </el-table-column>
    <el-table-column label="运营商" width="80">
      <template #default="{ row }">{{ labelOf(operatorLabels, row.operator) }}</template>
    </el-table-column>
    <el-table-column label="价格（元）" min-width="200">
      <template #default="{ row }">
        <template v-if="row.source === 'initial'">{{ row.new_price }}</template>
        <template v-else>
          {{ row.old_price ?? '未设' }} → {{ row.new_price ?? '不卖' }}
          <span :class="diff(row as PriceLog).cls">{{ diff(row as PriceLog).text }}</span>
        </template>
      </template>
    </el-table-column>
    <el-table-column label="来源" width="120">
      <template #default="{ row }">
        {{ sourceLabels[row.source] ?? row.source }}
        <span v-if="row.plan_id" class="muted">#{{ row.plan_id }}</span>
      </template>
    </el-table-column>
    <el-table-column label="操作人" width="110">
      <template #default="{ row }">{{ row.admin_name ?? '-' }}</template>
    </el-table-column>
  </el-table>
  <el-pagination v-model:current-page="page" class="pagination" layout="total, prev, pager, next" :page-size="20" :total="total" @current-change="load" />
</template>

<style scoped>
.toolbar {
  display: flex;
  gap: 8px;
  margin-bottom: 12px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.up {
  color: #f56c6c;
  margin-left: 4px;
}

.down {
  color: #67c23a;
  margin-left: 4px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
