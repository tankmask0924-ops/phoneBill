<script setup lang="ts">
import StatusTag from '@/components/StatusTag.vue'
import type { QueryAttemptResult } from '@/api/order'
import { type LabelItem, orderStatusLabels } from '@/utils/labels'

/** 详情里「向供应商查单」后的结果：订单状态变化、下一步提示、每次提交的查单请求和上游返回 */
export interface QueryResultView {
  orderNo: string
  statusBefore: string
  statusAfter: string
  next: string
  rows: (QueryAttemptResult & {
    supplier_name: string | null
    call: LabelItem | null
    outcome: LabelItem
    /** 这次查单发给上游的请求和上游的返回（查单后记在提交上） */
    request: string | null
    response: string | null
  })[]
}

defineProps<{ result: QueryResultView | null }>()
const visible = defineModel<boolean>({ required: true })

/** 报文是 JSON 的按缩进排好，方便看；不是 JSON 的原样显示 */
function prettyPayload(raw: string | null): string {
  if (raw === null || raw === '') {
    return '（无）'
  }
  try {
    const parsed: unknown = JSON.parse(raw)
    return typeof parsed === 'object' && parsed !== null ? JSON.stringify(parsed, null, 2) : raw
  } catch {
    return raw
  }
}

/** 「下一步」提示的颜色 */
function nextType(status: string): 'success' | 'warning' | 'info' | 'error' {
  if (status === 'success') {
    return 'success'
  }
  return status === 'failed' ? 'error' : status === 'abnormal' || status === 'held' ? 'warning' : 'info'
}
</script>

<template>
  <el-dialog v-model="visible" title="查单结果" width="980px">
    <template v-if="result">
      <div class="head">
        <span class="muted">订单 {{ result.orderNo }}</span>
        <span>
          订单状态：<StatusTag :map="orderStatusLabels" :value="result.statusBefore" />
          <template v-if="result.statusAfter !== result.statusBefore">
            → <StatusTag :map="orderStatusLabels" :value="result.statusAfter" />
          </template>
          <span v-else class="muted">（没变）</span>
        </span>
      </div>
      <el-alert v-if="result.next" :title="result.next" :type="nextType(result.statusAfter)" :closable="false" show-icon class="next" />
      <el-table :data="result.rows" border size="small" row-key="attempt_no" default-expand-all>
        <el-table-column type="expand" width="36">
          <template #default="{ row }">
            <div class="payloads">
              <div class="payload">
                <div class="payload-title">查单请求</div>
                <pre>{{ prettyPayload(row.request) }}</pre>
              </div>
              <div class="payload">
                <div class="payload-title">上游返回</div>
                <pre>{{ prettyPayload(row.response) }}</pre>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="供应商" min-width="100">
          <template #default="{ row }">{{ row.supplier_name ?? '-' }}</template>
        </el-table-column>
        <el-table-column prop="attempt_no" label="提交单号" width="195" />
        <el-table-column label="接口" width="155">
          <template #default="{ row }">
            <el-tag v-if="row.call" :type="row.call.type" size="small" disable-transitions>{{ row.call.label }}</el-tag>
            <span v-else class="muted">-</span>
          </template>
        </el-table-column>
        <el-table-column label="上游结果" width="140">
          <template #default="{ row }">
            <el-tag :type="row.outcome.type" size="small" disable-transitions>{{ row.outcome.label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="说明" min-width="165">
          <template #default="{ row }">
            <span v-if="row.message" class="message">{{ row.message }}</span>
            <span v-else class="muted">-</span>
          </template>
        </el-table-column>
        <el-table-column label="处理" width="115">
          <template #default="{ row }">
            <span v-if="row.applied">已按结果处理</span>
            <span v-else class="muted">已有结果，只记录</span>
          </template>
        </el-table-column>
      </el-table>
      <p class="muted tip">每行下面是这次查单的请求和上游返回，点左边的箭头可以收起；之后也可以在详情的「供应商提交」里点开查看。</p>
    </template>
    <template #footer>
      <el-button type="primary" @click="visible = false">知道了</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}

.next {
  margin-bottom: 12px;
}

.message {
  word-break: break-all;
}

.payloads {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
  padding: 4px 12px;
}

.payload {
  min-width: 0;
}

.payload-title {
  margin-bottom: 4px;
  font-size: 12px;
  font-weight: 600;
}

.payload pre {
  margin: 0;
  max-height: 220px;
  overflow: auto;
  padding: 8px 10px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
  font-size: 12px;
  line-height: 18px;
  white-space: pre-wrap;
  word-break: break-all;
}

.tip {
  margin: 10px 0 0;
  font-size: 12px;
}

.muted {
  color: #909399;
  font-size: 12px;
}
</style>
