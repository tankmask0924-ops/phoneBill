<script setup lang="ts">
import { ElMessage, ElMessageBox, type UploadRequestOptions, type UploadUserFile } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { type AfterSaleDetail, type AfterSaleMessage, afterSaleApi } from '@/api/afterSale'
import StatusTag from '@/components/StatusTag.vue'
import { usePermissionStore } from '@/stores/permission'
import { afterSaleStatusLabels, labelOf, operatorLabels, orderStatusLabels } from '@/utils/labels'

/** 售后单详情：对话、回复、内部备注、退款、关闭 */
const visible = defineModel<boolean>({ required: true })
const props = defineProps<{ id: number | null }>()
/** 处理过：列表和待办数要刷新 */
const emit = defineEmits<{ changed: [] }>()

const permission = usePermissionStore()
const router = useRouter()
const canManage = computed(() => permission.can('after_sale.manage'))
const canRefund = computed(() => permission.can('after_sale.refund'))
const canViewOrder = computed(() => permission.can('order.view'))

const detail = ref<AfterSaleDetail | null>(null)
const loading = ref(false)
const acting = ref(false)
const closed = computed(() => detail.value?.status === 'closed')
const messagesRef = ref<HTMLElement>()

async function show(result: AfterSaleDetail) {
  // 切到别的售后单后，之前的请求才返回就不要了
  if (!visible.value || props.id !== result.id) {
    return
  }
  detail.value = result
  await nextTick()
  messagesRef.value?.scrollTo({ top: messagesRef.value.scrollHeight })
}

async function load() {
  if (props.id === null) {
    return
  }
  loading.value = true
  try {
    await show(await afterSaleApi.detail(props.id))
  } finally {
    loading.value = false
  }
}

watch([visible, () => props.id], ([open]) => {
  if (open) {
    detail.value = null
    resetForm()
    load()
  }
})

/** 执行一个操作；失败（商户刚补充了内容、已退金额变了等）时刷新详情，输入的内容留着 */
async function act(run: () => Promise<AfterSaleDetail>, success: string): Promise<boolean> {
  acting.value = true
  try {
    const result = await run()
    ElMessage.success(success)
    await show(result)
    emit('changed')
    return true
  } catch {
    // 请求层已经提示过原因
    load().catch(() => {})
    return false
  } finally {
    acting.value = false
  }
}

// ---- 回复 / 内部备注 ----
const MAX_IMAGES = 5
const mode = ref<'reply' | 'note'>('reply')
const content = ref('')
/** 已上传的图片，response 里是后端返回的 key */
const fileList = ref<UploadUserFile[]>([])
const uploading = ref(0)
/** 关闭后只能记内部备注 */
const formMode = computed(() => (closed.value ? 'note' : mode.value))

function resetForm() {
  mode.value = 'reply'
  content.value = ''
  fileList.value = []
}

async function upload(options: UploadRequestOptions) {
  uploading.value++
  try {
    return (await afterSaleApi.uploadImage(options.file)).key
  } finally {
    uploading.value--
  }
}

function beforeUpload(file: File): boolean {
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
    ElMessage.warning('只支持 JPG、PNG、WebP 图片')
    return false
  }
  if (file.size > 5 * 1024 * 1024) {
    ElMessage.warning('图片不能超过 5MB')
    return false
  }
  return true
}

function onExceed() {
  ElMessage.warning(`最多上传 ${MAX_IMAGES} 张`)
}

async function submit() {
  const s = detail.value
  if (!s) {
    return
  }
  if (uploading.value > 0) {
    ElMessage.warning('图片还在上传，请稍等')
    return
  }
  const images = fileList.value.filter((f) => f.status === 'success' && typeof f.response === 'string').map((f) => f.response as string)
  if (!content.value.trim() && images.length === 0) {
    ElMessage.warning('请填写内容或上传图片')
    return
  }
  const data = { content: content.value, images }
  const done =
    formMode.value === 'note'
      ? await act(() => afterSaleApi.note(s.id, data), '已记内部备注')
      : await act(() => afterSaleApi.reply(s.id, { ...data, last_merchant_message_id: s.last_merchant_message_id }), '已回复商户')
  if (done) {
    content.value = ''
    fileList.value = []
  }
}

async function close() {
  const s = detail.value!
  let conclusion: string
  try {
    const result = await ElMessageBox.prompt('请填写处理结论，商户能看到。关闭后双方都不能再发消息，也不能再退款。', '关闭售后单', {
      type: 'warning',
      inputType: 'textarea',
      inputPlaceholder: '如：已核实到账 / 已退款处理完毕',
      inputValidator: (v) => (!!v && v.trim() !== '' && v.length <= 1000) || '请填写处理结论，最多 1000 字',
      confirmButtonText: '确认关闭',
    })
    conclusion = result.value.trim()
  } catch {
    return
  }
  await act(() => afterSaleApi.close(s.id, { conclusion, last_merchant_message_id: s.last_merchant_message_id }), '售后单已关闭')
}

// ---- 退款 ----
/** 金额字符串按分算，避免浮点误差 */
const cents = (v: string) => Math.round(Number(v) * 100)
const yuan = (c: number) => (c / 100).toFixed(2)

const refundVisible = ref(false)
const refundForm = reactive({ amount: '', remark: '' })
const refundable = computed(() => !closed.value && detail.value?.order?.status === 'success' && cents(detail.value.order.refundable_amount) > 0)

function openRefund() {
  Object.assign(refundForm, { amount: detail.value!.order!.refundable_amount, remark: '' })
  refundVisible.value = true
}

/** 金额填对了才算得出退款后的已退、利润 */
const refundCheck = computed(() => {
  const order = detail.value?.order
  if (!order || !/^\d{1,8}(\.\d{1,2})?$/.test(refundForm.amount)) {
    return null
  }
  const amount = cents(refundForm.amount)
  if (amount <= 0 || amount > cents(order.refundable_amount)) {
    return null
  }
  const profit = order.profit === null || order.profit === undefined ? null : cents(order.profit) - amount
  return {
    amount: yuan(amount),
    refunded: yuan(cents(order.after_sale_refund) + amount),
    profit: profit === null ? null : yuan(profit),
    loss: profit !== null && profit < 0,
  }
})

async function refund() {
  const s = detail.value!
  const order = s.order!
  const check = refundCheck.value
  if (!check) {
    ElMessage.warning(`退款金额要大于 0、最多两位小数，且不超过剩余可退 ${order.refundable_amount} 元`)
    return
  }
  const remark = refundForm.remark.trim()
  if (!remark) {
    ElMessage.warning('请填写退款说明')
    return
  }
  try {
    await ElMessageBox.confirm(
      [
        `退给「${s.merchant_name ?? '-'}」${check.amount} 元，立即入账，不能撤回。`,
        `订单扣款 ${order.sale_price} 元，已退 ${order.after_sale_refund} 元，退后累计已退 ${check.refunded} 元`,
        check.profit === null ? '' : `退后利润 ${check.profit} 元${check.loss ? '（亏损）' : ''}`,
        '订单仍是成功，不会回调商户。确定退款吗？',
      ]
        .filter(Boolean)
        .join('\n'),
      '确认退款',
      { type: 'warning', confirmButtonText: '确定退款', customStyle: { whiteSpace: 'pre-line' } },
    )
  } catch {
    return
  }
  refundVisible.value = false
  await act(() => afterSaleApi.refund(s.id, { amount: check.amount, remark, refunded: order.after_sale_refund }), `已退款 ${check.amount} 元`)
}

function viewOrder() {
  window.open(router.resolve({ path: '/order/orders', query: { id: String(detail.value!.order_id) } }).href, '_blank')
}

function senderText(m: AfterSaleMessage): string {
  const name = m.sender_name ?? '-'
  return m.sender_type === 'merchant' ? `商户 ${name}` : m.type === 'note' ? `内部备注 · ${name}` : `平台 ${name}`
}
</script>

<template>
  <el-drawer v-model="visible" :title="`售后单 #${id ?? ''}`" size="min(860px, 96vw)">
    <div v-loading="(loading && !detail) || acting" class="body">
      <template v-if="detail">
        <div class="actions">
          <el-button :loading="loading" @click="load">刷新</el-button>
          <el-button v-if="canViewOrder && detail.order" @click="viewOrder">查看订单</el-button>
          <el-button v-if="canRefund && refundable" type="danger" plain @click="openRefund">退款</el-button>
          <el-button v-if="canManage && !closed" type="warning" plain @click="close">关闭售后单</el-button>
        </div>

        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="商户">{{ detail.merchant_name ?? '-' }}</el-descriptions-item>
          <el-descriptions-item label="状态">
            <StatusTag :map="afterSaleStatusLabels" :value="detail.status" />
            <span v-if="closed" class="muted">{{ detail.closed_by_type === 'merchant' ? '商户' : '平台' }}关闭于 {{ detail.closed_at }}</span>
            <span v-else-if="detail.pending_since" class="muted">等待处理自 {{ detail.pending_since }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="售后分类">{{ detail.category_name }}</el-descriptions-item>
          <el-descriptions-item label="发起时间">{{ detail.created_at }}</el-descriptions-item>
          <el-descriptions-item label="平台订单号">{{ detail.order_no }}</el-descriptions-item>
          <el-descriptions-item label="商户订单号">{{ detail.merchant_order_no }}</el-descriptions-item>
          <el-descriptions-item label="号码">
            {{ detail.mobile }}
            <template v-if="detail.order">{{ labelOf(operatorLabels, detail.order.operator) }} {{ detail.order.province }}</template>
          </el-descriptions-item>
          <el-descriptions-item label="商品">{{ detail.product_name }}（{{ detail.face_value }} 元）</el-descriptions-item>
          <template v-if="detail.order">
            <el-descriptions-item label="订单状态"><StatusTag :map="orderStatusLabels" :value="detail.order.status" /></el-descriptions-item>
            <el-descriptions-item label="完成时间">{{ detail.order.finished_at ?? '-' }}</el-descriptions-item>
            <el-descriptions-item label="扣款 / 售后已退">{{ detail.order.sale_price }} / {{ detail.order.after_sale_refund }} 元</el-descriptions-item>
            <el-descriptions-item v-if="detail.order.profit !== undefined" label="成本 / 利润">
              {{ detail.order.cost_price ?? '-' }} /
              <span :class="detail.order.profit?.startsWith('-') ? 'loss' : 'gain'">{{ detail.order.profit ?? '-' }}</span>
            </el-descriptions-item>
          </template>
          <el-descriptions-item v-else label="订单" :span="2">订单已归档，恢复后才能退款</el-descriptions-item>
        </el-descriptions>

        <div ref="messagesRef" class="messages">
          <div v-for="m in detail.messages" :key="m.id" class="message" :class="[m.type, { mine: m.sender_type === 'admin' }]">
            <div class="muted">{{ senderText(m) }} {{ m.created_at }}</div>
            <div class="bubble">
              <div v-if="m.type === 'refund'">退款 <b class="gain">{{ m.amount }}</b> 元</div>
              <div v-else-if="m.type === 'close'"><b>{{ m.sender_type === 'merchant' ? '商户关闭了售后单（问题已解决）' : '关闭了售后单' }}</b></div>
              <div v-if="m.content" class="content">{{ m.content }}</div>
              <div v-if="m.image_urls.length" class="pictures">
                <el-image
                  v-for="(url, i) in m.image_urls"
                  :key="url"
                  :src="url"
                  :preview-src-list="m.image_urls"
                  :initial-index="i"
                  fit="cover"
                  class="picture"
                  preview-teleported
                />
              </div>
              <div v-else-if="m.image_count" class="muted">图片暂时无法显示（{{ m.image_count }} 张）</div>
            </div>
          </div>
        </div>

        <div v-if="canManage" class="form">
          <el-radio-group v-if="!closed" v-model="mode" size="small">
            <el-radio-button value="reply">回复商户</el-radio-button>
            <el-radio-button value="note">内部备注</el-radio-button>
          </el-radio-group>
          <el-input
            v-model="content"
            type="textarea"
            :rows="3"
            maxlength="1000"
            show-word-limit
            :placeholder="formMode === 'note' ? '内部备注：商户看不到，如供应商的核实结果' : '回复商户（商户看到的是「平台客服」）'"
          />
          <el-upload
            v-model:file-list="fileList"
            list-type="picture-card"
            accept="image/jpeg,image/png,image/webp"
            multiple
            class="images"
            :limit="MAX_IMAGES"
            :http-request="upload"
            :before-upload="beforeUpload"
            :on-exceed="onExceed"
          >
            <el-icon><Plus /></el-icon>
          </el-upload>
          <div class="submit">
            <el-button type="primary" :loading="acting" @click="submit">{{ formMode === 'note' ? '记备注' : '发送回复' }}</el-button>
          </div>
        </div>
      </template>
    </div>
  </el-drawer>

  <el-dialog v-model="refundVisible" title="售后退款" width="560px" :close-on-click-modal="false">
    <el-alert type="warning" :closable="false" show-icon class="block">
      退款立即加到商户余额，资金流水记「售后退款」。订单仍是成功、不回调商户，利润相应减少。
    </el-alert>
    <el-form v-if="detail?.order" label-width="96px" @submit.prevent>
      <el-form-item label="订单扣款">{{ detail.order.sale_price }} 元，已退 {{ detail.order.after_sale_refund }} 元，剩余可退 {{ detail.order.refundable_amount }} 元</el-form-item>
      <el-form-item label="退款金额" required>
        <el-input v-model.trim="refundForm.amount" style="width: 180px"><template #append>元</template></el-input>
        <span v-if="refundCheck?.profit" class="profit" :class="refundCheck.loss ? 'loss' : 'gain'">退后利润 {{ refundCheck.profit }} 元{{ refundCheck.loss ? '（亏损）' : '' }}</span>
      </el-form-item>
      <el-form-item label="退款说明" required>
        <el-input v-model="refundForm.remark" type="textarea" :rows="2" maxlength="200" show-word-limit placeholder="必填，商户能看到，如：核实未到账，退还全款" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="refundVisible = false">取消</el-button>
      <el-button type="danger" @click="refund">退款</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.body {
  min-height: 160px;
}

.actions {
  margin-bottom: 16px;
}

.block {
  margin-bottom: 16px;
}

.messages {
  max-height: 420px;
  margin: 16px 0;
  padding: 12px;
  overflow-y: auto;
  background: #f5f7fa;
  border-radius: 4px;
}

.message {
  margin-bottom: 14px;
}

.message.mine {
  text-align: right;
}

.bubble {
  display: inline-block;
  max-width: 80%;
  margin-top: 4px;
  padding: 8px 12px;
  text-align: left;
  background: #fff;
  border-radius: 6px;
  line-height: 22px;
}

.mine .bubble {
  background: #d9ecff;
}

.message.note .bubble {
  background: #fdf6ec;
}

.message.refund .bubble,
.message.close .bubble {
  background: #f0f9eb;
}

.content {
  white-space: pre-wrap;
  word-break: break-word;
}

.pictures {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 4px;
}

.picture {
  width: 96px;
  height: 96px;
  border: 1px solid #ebeef5;
  border-radius: 4px;
}

.form > * + * {
  margin-top: 8px;
}

.images :deep(.el-upload--picture-card) {
  --el-upload-picture-card-size: 72px;
}

.images :deep(.el-upload-list--picture-card) {
  --el-upload-list-picture-card-size: 72px;
}

.submit {
  text-align: right;
}

.profit {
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
