<script setup lang="ts">
import PriceTrendDialog from '@/components/PriceTrendDialog.vue'
import { computed, onMounted, ref } from 'vue'
import { type CatalogProduct, portalApi } from '@/api/portal'
import { formatDuration } from '@/utils/date'
import { labelOf, operatorLabels } from '@/utils/labels'

const loading = ref(false)
const products = ref<CatalogProduct[]>([])
const categories = ref<{ id: number; name: string }[]>([])
const range = ref<{ from: string; to: string } | null>(null)

/** 分类 tab：全部 + 已开通商品里出现过的分类（按平台的排序）；有没分类的老商品时再加「未分类」 */
const NO_CATEGORY = 'none'
const activeTab = ref('all')
const tabs = computed(() => {
  const result = [{ name: 'all', label: '全部', count: products.value.length }]
  for (const c of categories.value) {
    result.push({ name: String(c.id), label: c.name, count: products.value.filter((p) => p.category_id === c.id).length })
  }
  const uncategorized = products.value.filter((p) => p.category_id === null).length
  if (uncategorized > 0 && categories.value.length > 0) {
    result.push({ name: NO_CATEGORY, label: '未分类', count: uncategorized })
  }
  return result
})

const visibleProducts = computed(() => {
  if (activeTab.value === 'all') {
    return products.value
  }
  if (activeTab.value === NO_CATEGORY) {
    return products.value.filter((p) => p.category_id === null)
  }
  return products.value.filter((p) => String(p.category_id) === activeTab.value)
})

/** 每个商品按运营商拆成多行，商品编码、名称、面值、商品说明（分类备注）、号码限制合并单元格 */
const rows = computed(() =>
  visibleProducts.value.flatMap((p) =>
    p.operators.map((op, i) => ({ ...op, product: p, first: i === 0, span: p.operators.length })),
  ),
)

type Row = (typeof rows.value)[number]

function spanMethod({ row, columnIndex }: { row: Row; columnIndex: number }) {
  if (columnIndex > 4) {
    return [1, 1]
  }
  return row.first ? [row.span, 1] : [0, 0]
}

/**
 * 分类的号码限制写成一句话：同一号码在这个分类下（所有商户合计，失败的也算）周期内最多几单、同时最多几单在充值中。
 * 周期是自然日，1 表示当天。
 */
function limitLines(limit: CatalogProduct['mobile_limit']): string[] {
  if (!limit) {
    return []
  }
  const lines: string[] = []
  if (limit.days > 0 && limit.orders > 0) {
    lines.push(limit.days === 1 ? `同一号码每天最多 ${limit.orders} 单` : `同一号码 ${limit.days} 天内最多 ${limit.orders} 单`)
  }
  if (limit.processing > 0) {
    lines.push(`同一号码同时最多 ${limit.processing} 单在充值中`)
  }
  return lines
}

/** 价格走势弹窗 */
const trendVisible = ref(false)
const trendTarget = ref<{ productId: number; name: string; operator: string } | null>(null)

function openTrend(row: Row) {
  trendTarget.value = { productId: row.product.product_id, name: row.product.name, operator: row.operator }
  trendVisible.value = true
}

onMounted(async () => {
  loading.value = true
  try {
    const result = await portalApi.products()
    products.value = result.products
    categories.value = result.categories
    range.value = { from: result.from, to: result.to }
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <el-card shadow="never">
    <div class="tip">
      下单时 <code>product_code</code> 传商品编码。成功率、平均耗时是平台整体
      <template v-if="range">{{ range.from }} ~ {{ range.to }}</template>（近 7 天，不含今天）的数据，每天凌晨更新；
      成功率 = 成功 /（成功 + 失败），耗时是下单受理到充值成功；折扣 = 你的价格 / 面值 × 100%。
      号码限制按自然日算（「每天」是当天 0 点起），所有渠道的订单合计、失败的也算，超出会返回 <code>MOBILE_LIMITED</code>。
    </div>
    <el-tabs v-if="tabs.length > 1" v-model="activeTab">
      <el-tab-pane v-for="t in tabs" :key="t.name" :name="t.name" :label="`${t.label} (${t.count})`" />
    </el-tabs>
    <el-table v-loading="loading" :data="rows" :span-method="spanMethod" border empty-text="还没有开通商品，请联系平台">
      <el-table-column label="商品编码" width="150">
        <template #default="{ row }"><code>{{ row.product.product_code }}</code></template>
      </el-table-column>
      <el-table-column label="名称" min-width="140">
        <template #default="{ row }">{{ row.product.name }}</template>
      </el-table-column>
      <el-table-column label="面值" width="90" align="right">
        <template #default="{ row }">{{ row.product.face_value }} 元</template>
      </el-table-column>
      <el-table-column label="商品说明" min-width="160">
        <template #default="{ row }">
          <span v-if="row.product.category_remark" class="remark">{{ row.product.category_remark }}</span>
          <span v-else class="muted">-</span>
        </template>
      </el-table-column>
      <el-table-column label="号码限制" min-width="190">
        <template #default="{ row }">
          <template v-if="limitLines(row.product.mobile_limit).length > 0">
            <div v-for="line in limitLines(row.product.mobile_limit)" :key="line">{{ line }}</div>
          </template>
          <span v-else class="muted">不限</span>
        </template>
      </el-table-column>
      <el-table-column label="运营商" width="90">
        <template #default="{ row }">{{ labelOf(operatorLabels, row.operator) }}</template>
      </el-table-column>
      <el-table-column label="你的价格（元）" width="170" align="right">
        <template #default="{ row }">
          {{ row.price }}
          <el-button link type="primary" size="small" @click="openTrend(row as Row)">走势</el-button>
          <div v-if="row.upcoming" class="upcoming">{{ row.upcoming.effective_at.slice(5, 16) }} 起 {{ row.upcoming.price }}</div>
        </template>
      </el-table-column>
      <el-table-column label="折扣" width="90" align="right">
        <template #default="{ row }">
          <span v-if="row.discount === null" class="muted">-</span>
          <span v-else>{{ row.discount }}%</span>
        </template>
      </el-table-column>
      <el-table-column label="近 7 天成功率" width="130" align="right">
        <template #default="{ row }">
          <span v-if="row.success_rate === null" class="muted">暂无数据</span>
          <span v-else :class="Number(row.success_rate) >= 90 ? 'good' : Number(row.success_rate) >= 70 ? 'fair' : 'poor'">
            {{ row.success_rate }}%
          </span>
        </template>
      </el-table-column>
      <el-table-column label="平均耗时" width="120" align="right">
        <template #default="{ row }">
          <span v-if="row.avg_duration === null" class="muted">暂无数据</span>
          <span v-else>{{ formatDuration(row.avg_duration) }}</span>
        </template>
      </el-table-column>
    </el-table>
  </el-card>

  <PriceTrendDialog
    v-model="trendVisible"
    :product-id="trendTarget?.productId ?? null"
    :product-name="trendTarget?.name ?? ''"
    :operator="trendTarget?.operator ?? null"
  />
</template>

<style scoped>
.tip {
  margin-bottom: 12px;
  color: #909399;
  font-size: 12px;
  line-height: 20px;
}

.remark {
  white-space: pre-wrap;
}

.upcoming {
  color: #e6a23c;
  font-size: 12px;
}

.muted {
  color: #c0c4cc;
}

.good {
  color: #67c23a;
}

.fair {
  color: #e6a23c;
}

.poor {
  color: #f56c6c;
}
</style>
