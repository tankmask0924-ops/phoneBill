<script setup lang="ts">
import { recentDays } from '@/utils/date'
import { usePagedList } from '@/utils/paged'
import { computed, onMounted, ref } from 'vue'
import { type Statement, type StatementDetail, statementApi } from '@/api/portal'
import { labelOf, operatorLabels } from '@/utils/labels'

/** 默认最近 31 天，到昨天（今天的对账单明天凌晨才生成） */
function defaultDates(): [string, string] {
  const [, yesterday] = recentDays(2)
  const [from] = recentDays(32)
  return [from, yesterday]
}

function toParams(params: Record<string, unknown>): Record<string, unknown> {
  const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] | null }
  return dates ? { ...rest, date_from: dates[0], date_to: dates[1] } : rest
}

const list = usePagedList<Statement, { dates: [string, string] | null }>(
  (params) => statementApi.list(toParams(params)),
  { dates: defaultDates() },
  31,
)
const { rows, total, page, perPage, loading, filters } = list

function successRate(s: Statement): string {
  const finished = s.success_count + s.failed_count
  return finished === 0 ? '-' : `${Math.floor((s.success_count / finished) * 10000) / 100}%`
}

/** 加款明细、售后退款、下单明细各一个弹窗，同一天的详情只查一次 */
const dialog = ref<'recharges' | 'refunds' | 'orders' | null>(null)
const detail = ref<StatementDetail | null>(null)
const detailLoading = ref(false)
const dialogVisible = computed({
  get: () => dialog.value !== null,
  set: (v: boolean) => {
    if (!v) {
      dialog.value = null
    }
  },
})

async function openDetail(row: Statement, kind: 'recharges' | 'refunds' | 'orders') {
  dialog.value = kind
  if (detail.value?.stat_date === row.stat_date) {
    return
  }
  detail.value = null
  detailLoading.value = true
  try {
    detail.value = await statementApi.detail(row.stat_date)
  } finally {
    detailLoading.value = false
  }
}

const dialogTitle = computed(() => {
  const date = detail.value?.stat_date ?? ''
  return `${date} ${{ recharges: '加款明细', refunds: '售后退款明细', orders: '下单明细' }[dialog.value ?? 'orders']}`
})

onMounted(list.load)
</script>

<template>
  <el-card shadow="never">
    <el-form inline @submit.prevent="list.search">
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          start-placeholder="默认最近 31 天"
          end-placeholder="结束日期"
          style="width: 240px"
        />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
      </el-form-item>
      <el-form-item>
        <span class="tip">每天凌晨生成前一天的对账单；订单按下单时间归属日期，加款、售后退款按入账时间。消耗金额 = 成功订单扣款合计（失败的已退款，不算；售后退款单独列，不从消耗里减）。</span>
      </el-form-item>
    </el-form>

    <el-table v-loading="loading" :data="rows" border empty-text="这段时间没有对账单（没有下单、加款和售后退款的日期不生成）">
      <el-table-column prop="stat_date" label="日期" width="120" />
      <el-table-column label="消耗金额（元）" min-width="130" align="right">
        <template #default="{ row }">{{ row.consumed_amount }}</template>
      </el-table-column>
      <el-table-column label="加款金额（元）" min-width="130" align="right">
        <template #default="{ row }">
          {{ row.recharge_amount }}
          <span v-if="row.recharge_count > 0" class="muted">（{{ row.recharge_count }} 笔）</span>
        </template>
      </el-table-column>
      <el-table-column label="售后退款（元）" min-width="130" align="right">
        <template #default="{ row }">
          {{ row.refund_amount }}
          <span v-if="row.refund_count > 0" class="muted">（{{ row.refund_count }} 笔）</span>
        </template>
      </el-table-column>
      <el-table-column prop="order_count" label="下单数量" width="100" align="right" />
      <el-table-column prop="success_count" label="成功数量" width="100" align="right" />
      <el-table-column label="失败 / 未出结果" width="130" align="right">
        <template #default="{ row }">{{ row.failed_count }} / {{ row.unfinished_count }}</template>
      </el-table-column>
      <el-table-column label="成功率" width="90" align="right">
        <template #default="{ row }">{{ successRate(row as Statement) }}</template>
      </el-table-column>
      <el-table-column label="明细" width="250" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openDetail(row as Statement, 'recharges')">加款明细</el-button>
          <el-button link type="primary" @click="openDetail(row as Statement, 'refunds')">售后退款</el-button>
          <el-button link type="primary" @click="openDetail(row as Statement, 'orders')">下单明细</el-button>
        </template>
      </el-table-column>
    </el-table>

    <el-pagination
      v-model:current-page="page"
      v-model:page-size="perPage"
      class="pagination"
      layout="total, sizes, prev, pager, next"
      :page-sizes="[31, 62, 100]"
      :total="total"
      @current-change="list.load"
      @size-change="list.search"
    />
  </el-card>

  <el-dialog v-model="dialogVisible" :title="dialogTitle" width="760px">
    <div v-loading="detailLoading" class="dialog-body">
      <template v-if="detail && dialog === 'recharges'">
        <p class="summary">当日加款 {{ detail.recharge_count }} 笔，合计 {{ detail.recharge_amount }} 元</p>
        <el-table :data="detail.recharges" border size="small" empty-text="当日没有加款">
          <el-table-column prop="created_at" label="入账时间" width="170" />
          <el-table-column label="金额（元）" width="120" align="right">
            <template #default="{ row }"><span class="plus">+{{ row.amount }}</span></template>
          </el-table-column>
          <el-table-column prop="balance_after" label="加款后余额" width="120" align="right" />
          <el-table-column label="备注" min-width="160">
            <template #default="{ row }">{{ row.remark ?? '-' }}</template>
          </el-table-column>
        </el-table>
      </template>
      <template v-else-if="detail && dialog === 'refunds'">
        <p class="summary">当日售后退款 {{ detail.refund_count }} 笔，合计 {{ detail.refund_amount }} 元</p>
        <el-table :data="detail.refunds" border size="small" empty-text="当日没有售后退款">
          <el-table-column prop="created_at" label="入账时间" width="160" />
          <el-table-column label="金额（元）" width="100" align="right">
            <template #default="{ row }"><span class="plus">+{{ row.amount }}</span></template>
          </el-table-column>
          <el-table-column label="订单" min-width="200">
            <template #default="{ row }">
              {{ row.order_no ?? '-' }}
              <div class="muted">{{ row.merchant_order_no }} {{ row.mobile }}</div>
            </template>
          </el-table-column>
          <el-table-column prop="remark" label="备注" min-width="160" />
        </el-table>
      </template>
      <template v-else-if="detail && dialog === 'orders'">
        <p class="summary">
          下单 {{ detail.order_count }} 笔，成功 {{ detail.success_count }} 笔，失败 {{ detail.failed_count }} 笔，未出结果
          {{ detail.unfinished_count }} 笔；消耗 {{ detail.consumed_amount }} 元
        </p>
        <el-table :data="detail.product_details" border size="small" empty-text="当日没有下单">
          <el-table-column prop="product_name" label="商品" min-width="130" />
          <el-table-column label="运营商" width="80">
            <template #default="{ row }">{{ labelOf(operatorLabels, row.operator) }}</template>
          </el-table-column>
          <el-table-column label="面值" width="80" align="right">
            <template #default="{ row }">{{ row.face_value }} 元</template>
          </el-table-column>
          <el-table-column prop="order_count" label="下单数量" width="90" align="right" />
          <el-table-column prop="success_count" label="成功数量" width="90" align="right" />
          <el-table-column prop="failed_count" label="失败" width="70" align="right" />
          <el-table-column label="消耗金额（元）" width="120" align="right">
            <template #default="{ row }">{{ row.consumed_amount }}</template>
          </el-table-column>
        </el-table>
      </template>
      <p v-if="detail" class="tip generated">对账单生成于 {{ detail.generated_at }}，之后订单状态有变动不会改这里的数据</p>
    </div>
  </el-dialog>
</template>

<style scoped>
.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted,
.tip {
  color: #909399;
  font-size: 12px;
}

.plus {
  color: #67c23a;
}

.dialog-body {
  min-height: 120px;
}

.summary {
  margin: 0 0 8px;
}

.generated {
  margin: 8px 0 0;
}
</style>
