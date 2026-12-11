<script setup lang="ts">
import StatusTag from '@/components/StatusTag.vue'
import type { OrderDetail } from '@/api/order'
import { writeClipboard } from '@/utils/clipboard'
import { formatDuration } from '@/utils/date'
import {
  attemptStatusLabels,
  balanceTypeLabels,
  cancelRecordStatusLabels,
  cancelSourceLabels,
  cancelStatusLabels,
  httpCallLabel,
  labelOf,
  notifyStatusLabels,
  operatorLabels,
  orderSourceLabels,
  orderStatusLabels,
} from '@/utils/labels'
import { DocumentCopy } from '@element-plus/icons-vue'
import { ElMessage } from 'element-plus'

/** 订单详情抽屉：只负责展示，人工处理的按钮交给页面去做（OrderListView） */
const props = defineProps<{
  detail: OrderDetail | null
  loading: boolean
  canManage: boolean
  canReverse: boolean
  canViewAfterSales: boolean
}>()
const emit = defineEmits<{
  refresh: []
  query: []
  confirmSuccess: []
  confirmFailed: []
  reverse: []
  cancel: []
  resupply: []
  resubmit: []
  notify: []
  filterBatch: [batchNo: string]
}>()
const visible = defineModel<boolean>({ required: true })

async function copyMobile() {
  const mobile = props.detail!.mobile
  try {
    await writeClipboard(mobile)
    ElMessage.success(`已复制手机号 ${mobile}`)
  } catch {
    ElMessage.warning('复制失败，请手动选中复制')
  }
}
</script>

<template>
  <el-drawer v-model="visible" title="订单详情" size="min(1200px, 96vw)">
    <div v-loading="loading">
      <template v-if="detail">
        <div class="actions">
          <el-button @click="emit('refresh')">刷新</el-button>
          <el-button v-if="canManage && detail.attempts.length" @click="emit('query')">向供应商查单</el-button>
          <el-button v-if="canManage && (detail.status === 'abnormal' || detail.status === 'timeout')" type="success" @click="emit('confirmSuccess')">置为成功</el-button>
          <el-button v-if="canManage && ['abnormal', 'timeout', 'held'].includes(detail.status)" type="danger" @click="emit('confirmFailed')">置为失败并退款</el-button>
          <el-button v-if="canReverse && detail.status === 'success'" type="danger" plain @click="emit('reverse')">冲正</el-button>
          <el-button
            v-if="canManage && ['pending', 'processing', 'timeout', 'held'].includes(detail.status) && detail.cancel_status !== 'cancelling'"
            type="warning"
            plain
            @click="emit('cancel')"
          >撤单</el-button>
          <el-button v-if="canManage && (detail.status === 'abnormal' || detail.status === 'timeout')" type="primary" plain @click="emit('resupply')">手动补单</el-button>
          <el-button v-if="canManage && detail.status === 'held'" type="primary" @click="emit('resubmit')">重新提交</el-button>
          <el-button v-if="canManage" type="primary" plain @click="emit('notify')">手动回调</el-button>
          <router-link v-if="canViewAfterSales && detail.status === 'success'" :to="{ path: '/after-sale/list', query: { keyword: detail.order_no } }" class="after-sale-link">
            <el-button>售后单</el-button>
          </router-link>
        </div>

        <el-alert v-for="w in detail.warnings" :key="w" type="error" :closable="false" show-icon :title="w" class="warning" />

        <el-descriptions :column="3" border size="small">
          <el-descriptions-item label="平台订单号">{{ detail.order_no }}</el-descriptions-item>
          <el-descriptions-item label="商户订单号">{{ detail.merchant_order_no }}</el-descriptions-item>
          <el-descriptions-item label="状态">
            <StatusTag :map="orderStatusLabels" :value="detail.status" />
            <el-tag v-if="detail.abnormal && detail.status !== 'abnormal'" type="danger" effect="dark" size="small" class="manual-tag">异常</el-tag>
            <el-tag v-if="detail.manual_only" type="danger" size="small" class="manual-tag">人工处理单</el-tag>
            <StatusTag v-if="detail.cancel_status" :map="cancelStatusLabels" :value="detail.cancel_status" class="manual-tag" />
            <div v-if="detail.abnormal_reason" class="muted">{{ detail.abnormal_reason }}</div>
          </el-descriptions-item>
          <el-descriptions-item label="商户">{{ detail.merchant_name }}</el-descriptions-item>
          <el-descriptions-item label="来源">
            <StatusTag :map="orderSourceLabels" :value="detail.source" />
            <el-button v-if="detail.batch_no" link type="primary" class="batch-no" @click="emit('filterBatch', detail.batch_no)">{{ detail.batch_no }}</el-button>
          </el-descriptions-item>
          <el-descriptions-item label="商品">{{ detail.product_name }}（{{ detail.product_code }}）</el-descriptions-item>
          <el-descriptions-item label="号码">
            {{ detail.mobile }}
            <el-button link type="primary" :icon="DocumentCopy" class="copy-mobile" @click="copyMobile">复制</el-button>
            {{ labelOf(operatorLabels, detail.operator) }} {{ detail.province }} {{ detail.city ?? '' }}
          </el-descriptions-item>
          <el-descriptions-item label="面值">{{ detail.face_value }} 元</el-descriptions-item>
          <el-descriptions-item label="扣款">
            {{ detail.sale_price }} 元
            <span v-if="Number(detail.after_sale_refund) > 0" class="muted">（售后已退 {{ detail.after_sale_refund }}）</span>
          </el-descriptions-item>
          <el-descriptions-item label="成本 / 利润">
            {{ detail.cost_price ?? '-' }} /
            <span :class="detail.profit && detail.profit.startsWith('-') ? 'loss' : 'gain'">{{ detail.profit ?? '-' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="下单时间">{{ detail.created_at }}</el-descriptions-item>
          <el-descriptions-item label="完成时间">{{ detail.finished_at ?? '-' }}</el-descriptions-item>
          <el-descriptions-item label="耗时">{{ formatDuration(detail.duration) }}</el-descriptions-item>
          <el-descriptions-item label="通知">
            <StatusTag :map="notifyStatusLabels" :value="detail.notify_status" />
            <span v-if="detail.manual_notified_at" class="muted">（{{ detail.manual_notified_at }} 手动回调）</span>
          </el-descriptions-item>
          <el-descriptions-item v-if="detail.fail_reason" label="失败原因" :span="3">{{ detail.fail_reason }}</el-descriptions-item>
        </el-descriptions>

        <h4>供应商提交</h4>
        <el-table :data="detail.attempts" border size="small" empty-text="还没有提交给供应商">
          <el-table-column type="expand">
            <template #default="{ row }">
              <div class="raw">
                <div><b>请求：</b>{{ row.request ?? '-' }}</div>
                <div><b>响应：</b>{{ row.response ?? '-' }}</div>
                <div>
                  <b>最后查单：</b>{{ row.last_queried_at ?? '-' }}
                  <template v-if="row.query_status">
                    <el-tag v-if="httpCallLabel(row.query_http_status)" :type="httpCallLabel(row.query_http_status)!.type" size="small" class="manual-tag">{{
                      httpCallLabel(row.query_http_status)!.label
                    }}</el-tag>
                    <StatusTag :map="attemptStatusLabels" :value="row.query_status" class="manual-tag" />
                    {{ row.query_message ?? '' }}
                  </template>
                </div>
                <div v-if="row.last_queried_at"><b>查单请求：</b>{{ row.query_request ?? '-' }}</div>
                <div v-if="row.last_queried_at"><b>查单响应：</b>{{ row.query_response ?? '-' }}</div>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="供应商 / 商品" min-width="160">
            <template #default="{ row }">{{ row.supplier_name }} · {{ row.supplier_product_name }}</template>
          </el-table-column>
          <el-table-column prop="cost_price" label="成本" width="80" align="right" />
          <el-table-column label="状态" width="90">
            <template #default="{ row }"><StatusTag :map="attemptStatusLabels" :value="row.status" /></template>
          </el-table-column>
          <el-table-column label="说明" min-width="160">
            <template #default="{ row }">{{ row.message ?? '-' }}</template>
          </el-table-column>
          <el-table-column prop="submitted_at" label="提交时间" width="160" />
          <el-table-column label="供应商耗时" width="100" align="right">
            <template #default="{ row }">{{ formatDuration(row.duration) }}</template>
          </el-table-column>
          <el-table-column prop="attempt_no" label="提交单号" width="200" />
        </el-table>

        <template v-if="detail.cancels.length">
          <h4>撤单记录</h4>
          <el-table :data="detail.cancels" border size="small">
            <el-table-column type="expand">
              <template #default="{ row }">
                <div class="raw">
                  <div><b>请求：</b>{{ row.request ?? '-' }}</div>
                  <div><b>响应：</b>{{ row.response ?? '-' }}</div>
                </div>
              </template>
            </el-table-column>
            <el-table-column prop="created_at" label="时间" width="160" />
            <el-table-column label="来源" width="100">
              <template #default="{ row }"><StatusTag :map="cancelSourceLabels" :value="row.source" /></template>
            </el-table-column>
            <el-table-column label="结果" width="150">
              <template #default="{ row }"><StatusTag :map="cancelRecordStatusLabels" :value="row.status" /></template>
            </el-table-column>
            <el-table-column label="说明" min-width="200">
              <template #default="{ row }">{{ row.message ?? '-' }}</template>
            </el-table-column>
            <el-table-column label="原因" min-width="120">
              <template #default="{ row }">{{ row.reason ?? '-' }}</template>
            </el-table-column>
            <el-table-column label="提交单号" width="200">
              <template #default="{ row }">{{ row.attempt_no ?? '-' }}</template>
            </el-table-column>
          </el-table>
        </template>

        <h4>资金变动</h4>
        <el-table :data="detail.balance_logs" border size="small">
          <el-table-column label="类型" width="120">
            <template #default="{ row }">{{ labelOf(balanceTypeLabels, row.type) }}</template>
          </el-table-column>
          <el-table-column prop="amount" label="金额" width="120" align="right" />
          <el-table-column prop="balance_after" label="变动后余额" width="120" align="right" />
          <el-table-column prop="created_at" label="时间" />
        </el-table>

        <h4>通知商户</h4>
        <el-table :data="detail.notify_logs" border size="small" empty-text="还没有通知">
          <el-table-column prop="attempt_no" label="第几次" width="70" align="center" />
          <el-table-column prop="created_at" label="时间" width="160" />
          <el-table-column label="结果" width="80">
            <template #default="{ row }">
              <el-tag :type="row.success ? 'success' : 'danger'" size="small">{{ row.success ? '送达' : '失败' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="HTTP" width="70">
            <template #default="{ row }">{{ row.http_status ?? '-' }}</template>
          </el-table-column>
          <el-table-column label="商户响应" min-width="200">
            <template #default="{ row }">{{ row.response ?? '-' }}</template>
          </el-table-column>
        </el-table>
      </template>
    </div>
  </el-drawer>
</template>

<style scoped>
.actions {
  display: flex;
  gap: 8px;
  margin-bottom: 16px;
}

.actions .el-button + .el-button {
  margin-left: 0;
}

.after-sale-link {
  margin-left: 12px;
}

.warning {
  margin-bottom: 12px;
}

.manual-tag {
  margin-left: 4px;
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

.copy-mobile {
  margin: 0 6px 0 2px;
  vertical-align: baseline;
}

.batch-no {
  margin-left: 6px;
  font-size: 12px;
}

h4 {
  margin: 20px 0 8px;
}

.raw {
  padding: 0 16px;
  font-size: 12px;
  word-break: break-all;
  line-height: 20px;
}
</style>
