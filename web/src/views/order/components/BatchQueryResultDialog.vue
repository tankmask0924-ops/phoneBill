<script setup lang="ts">
import StatusTag from '@/components/StatusTag.vue'
import type { BatchQueryResult } from '@/api/order'
import { orderStatusLabels, queryOutcomeLabel } from '@/utils/labels'

defineProps<{ result: BatchQueryResult | null }>()
const visible = defineModel<boolean>({ required: true })

/** 接口通不通：和详情里的查单弹窗一样 */
function httpLabel(status: number | null): string {
  if (status === null) {
    return ''
  }
  return status === 0 ? '接口不通' : status >= 200 && status < 300 ? '' : `HTTP ${status}`
}
</script>

<template>
  <el-dialog v-model="visible" title="批量查单结果" width="960px">
    <template v-if="result">
      <p class="summary">
        共 {{ result.total }} 笔，查了 {{ result.queried }} 笔，其中 {{ result.changed }} 笔状态有变化
        <span v-if="result.total > result.queried">，{{ result.total - result.queried }} 笔没查</span>
      </p>
      <el-table :data="result.items" border size="small" max-height="520">
        <el-table-column label="平台订单号" width="190">
          <template #default="{ row }">{{ row.order_no ?? `#${row.id}` }}</template>
        </el-table-column>
        <el-table-column prop="mobile" label="手机号" width="115" />
        <el-table-column label="订单状态" width="190">
          <template #default="{ row }">
            <template v-if="row.status_before">
              <StatusTag :map="orderStatusLabels" :value="row.status_before" />
              <template v-if="row.status_after && row.status_after !== row.status_before">
                → <StatusTag :map="orderStatusLabels" :value="row.status_after" />
              </template>
            </template>
            <span v-else class="muted">-</span>
          </template>
        </el-table-column>
        <el-table-column label="供应商查单结果" min-width="380">
          <template #default="{ row }">
            <span v-if="row.error" :class="row.skipped ? 'muted' : 'loss'">{{ row.error }}</span>
            <div v-for="r in row.results" :key="r.attempt_no">
              {{ r.supplier_name ?? '-' }}：
              <el-tag :type="queryOutcomeLabel(r).type" size="small" disable-transitions>{{ queryOutcomeLabel(r).label }}</el-tag>
              <span v-if="r.message" class="muted"> {{ r.message }}</span>
              <span v-if="httpLabel(r.http_status)" class="loss"> {{ httpLabel(r.http_status) }}</span>
              <span v-if="!r.applied" class="muted">（已有结果，只记录）</span>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </template>
    <template #footer>
      <el-button type="primary" @click="visible = false">知道了</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.summary {
  margin: 0 0 8px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.loss {
  color: #f56c6c;
}
</style>
