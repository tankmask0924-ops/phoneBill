<script setup lang="ts">
import { LineChart } from 'echarts/charts'
import { GridComponent, LegendComponent, TooltipComponent } from 'echarts/components'
import { use } from 'echarts/core'
import { CanvasRenderer } from 'echarts/renderers'
import { computed, ref, watch } from 'vue'
import VChart from 'vue-echarts'
import { portalApi, type PriceTrend } from '@/api/portal'
import { labelOf, operatorLabels } from '@/utils/labels'

use([CanvasRenderer, LineChart, GridComponent, TooltipComponent, LegendComponent])

/** 可下单商品某个运营商最近 90 天的价格走势（阶梯线：价格在调价那一刻跳变），有待生效的定时调价时用虚线接上 */
const props = defineProps<{ productId: number | null; productName: string; operator: string | null }>()
const visible = defineModel<boolean>({ required: true })

const DAYS = 90
const loading = ref(false)
const trend = ref<PriceTrend | null>(null)

watch(visible, async (open) => {
  if (!open || props.productId === null || props.operator === null) {
    return
  }
  trend.value = null
  loading.value = true
  try {
    trend.value = await portalApi.priceTrend(props.productId, props.operator, DAYS)
  } finally {
    loading.value = false
  }
})

function now(): string {
  const d = new Date()
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`
}

const current = computed(() => trend.value?.points.at(-1)?.price ?? null)

const option = computed(() => {
  const points = trend.value?.points ?? []
  const history: [string, number | null][] = points.map((p) => [p.time, p.price === null ? null : Number(p.price)])
  // 最后一个价格一直持续到现在
  if (points.length > 0) {
    history.push([now(), current.value === null ? null : Number(current.value)])
  }
  const upcoming = trend.value?.upcoming
  const series: Record<string, unknown>[] = [
    { name: '价格', type: 'line', step: 'end', data: history, showSymbol: true, symbolSize: 6, connectNulls: false, lineStyle: { width: 2 } },
  ]
  if (upcoming && current.value !== null) {
    series.push({
      name: '即将生效',
      type: 'line',
      step: 'end',
      data: [
        [now(), Number(current.value)],
        [upcoming.effective_at, Number(upcoming.price)],
      ],
      lineStyle: { type: 'dashed', width: 2 },
      itemStyle: { color: '#e6a23c' },
    })
  }
  return {
    grid: { left: 56, right: 24, top: 36, bottom: 32 },
    legend: { show: series.length > 1, top: 0 },
    tooltip: { trigger: 'axis', valueFormatter: (v: number | null) => (v === null || v === undefined ? '不卖' : `${Number(v).toFixed(2)} 元`) },
    xAxis: { type: 'time' },
    yAxis: { type: 'value', scale: true, axisLabel: { formatter: (v: number) => v.toFixed(2) } },
    series,
  }
})
</script>

<template>
  <el-dialog v-model="visible" :title="`价格走势 - ${productName} ${labelOf(operatorLabels, operator)}`" width="760px">
    <div v-loading="loading" class="body">
      <template v-if="trend">
        <p class="summary">
          现在 <b>{{ current ?? '不卖' }}</b> 元
          <span v-if="trend.upcoming" class="upcoming">
            ，{{ trend.upcoming.effective_at.slice(0, 16) }} 起调整为 <b>{{ trend.upcoming.price }}</b> 元
          </span>
        </p>
        <v-chart v-if="trend.points.length > 0" :option="option" autoresize class="chart" />
        <el-empty v-else description="最近 90 天没有价格记录" />
        <p class="tip">最近 {{ DAYS }} 天的价格，按调价时间画；之前的价格作为起点。</p>
      </template>
    </div>
  </el-dialog>
</template>

<style scoped>
.body {
  min-height: 200px;
}

.chart {
  height: 320px;
}

.summary {
  margin: 0 0 8px;
}

.upcoming {
  color: #e6a23c;
}

.tip {
  margin: 8px 0 0;
  color: #909399;
  font-size: 12px;
}
</style>
