<script setup lang="ts">
import { ElMessage, ElMessageBox } from 'element-plus'
import { Refresh } from '@element-plus/icons-vue'
import { nextTick, ref, watch } from 'vue'
import { type AfterSaleDetail, afterSaleApi } from '@/api/portal'
import { useAfterSaleStore } from '@/stores/afterSale'
import { afterSaleStatusLabels } from '@/utils/labels'
import AfterSaleImages from './AfterSaleImages.vue'
import StatusTag from './StatusTag.vue'

const visible = defineModel<boolean>({ required: true })
const props = defineProps<{ id: number | null }>()
/** 状态、未读有变化，列表需要刷新 */
const emit = defineEmits<{ changed: [] }>()

const store = useAfterSaleStore()
const detail = ref<AfterSaleDetail | null>(null)
const loading = ref(false)
const content = ref('')
const images = ref<InstanceType<typeof AfterSaleImages>>()
const submitting = ref(false)
const messagesRef = ref<HTMLElement>()

/** 打开另一张或关掉后，之前的请求才返回就不要了 */
async function show(id: number, load: () => Promise<AfterSaleDetail>) {
  const result = await load()
  if (!visible.value || props.id !== id) {
    return
  }
  detail.value = result
  await nextTick()
  messagesRef.value?.scrollTo({ top: messagesRef.value.scrollHeight })
  if (result.unread && result.last_message_id !== null) {
    store.set((await afterSaleApi.markRead(id, result.last_message_id)).count)
    emit('changed')
  }
}

async function load() {
  const id = props.id
  if (id === null) {
    return
  }
  loading.value = true
  try {
    await show(id, () => afterSaleApi.detail(id))
  } finally {
    loading.value = false
  }
}

watch([visible, () => props.id], ([show]) => {
  if (show) {
    detail.value = null
    content.value = ''
    images.value?.clear()
    load()
  }
})

async function reply() {
  const id = props.id
  const keys = images.value?.collect()
  if (id === null || !keys) {
    return
  }
  if (!content.value.trim() && keys.length === 0) {
    ElMessage.warning('请填写内容或上传图片')
    return
  }
  submitting.value = true
  try {
    await show(id, () => afterSaleApi.reply(id, { content: content.value, images: keys }))
    content.value = ''
    images.value?.clear()
    emit('changed')
  } finally {
    submitting.value = false
  }
}

async function close() {
  const id = props.id
  if (id === null) {
    return
  }
  try {
    await ElMessageBox.confirm('确认问题已解决并关闭这张售后单？关闭后双方都不能再发消息，需要的话可以对订单重新发起售后。', '问题已解决', {
      type: 'warning',
      confirmButtonText: '确认关闭',
    })
  } catch {
    return
  }
  submitting.value = true
  try {
    await show(id, () => afterSaleApi.close(id))
    emit('changed')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <el-dialog v-model="visible" :title="`售后单 #${id ?? ''}`" width="720px" top="6vh">
    <div v-loading="loading && !detail" class="body">
      <template v-if="detail">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="状态">
            <StatusTag :map="afterSaleStatusLabels" :value="detail.status" />
            <el-button link type="primary" :icon="Refresh" :loading="loading" class="refresh" @click="load">刷新</el-button>
          </el-descriptions-item>
          <el-descriptions-item label="售后分类">{{ detail.category_name }}</el-descriptions-item>
          <el-descriptions-item label="平台订单号">{{ detail.order_no }}</el-descriptions-item>
          <el-descriptions-item label="商户订单号">{{ detail.merchant_order_no }}</el-descriptions-item>
          <el-descriptions-item label="号码">{{ detail.mobile }}</el-descriptions-item>
          <el-descriptions-item label="商品">{{ detail.product_name }}（{{ detail.face_value }} 元）</el-descriptions-item>
          <template v-if="detail.order">
            <el-descriptions-item label="扣款">{{ detail.order.amount }} 元</el-descriptions-item>
            <el-descriptions-item label="售后退款">{{ detail.order.after_sale_refund }} 元</el-descriptions-item>
          </template>
        </el-descriptions>

        <div ref="messagesRef" class="messages">
          <template v-for="m in detail.messages" :key="m.id">
            <div v-if="m.type === 'refund' || m.type === 'close'" class="event">
              <div>
                <template v-if="m.type === 'refund'">平台退款 <b class="amount">+{{ m.amount }}</b> 元</template>
                <template v-else>{{ m.sender_type === 'admin' ? '平台关闭了售后单' : '你关闭了售后单（问题已解决）' }}</template>
                <span class="time">{{ m.created_at }}</span>
              </div>
              <div v-if="m.content" class="event-content">{{ m.content }}</div>
            </div>
            <div v-else class="message" :class="{ mine: m.sender_type === 'merchant' }">
              <div class="time">{{ m.sender_type === 'merchant' ? '我方' : '平台客服' }} {{ m.created_at }}</div>
              <div class="bubble">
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
                <div v-else-if="m.image_count" class="time">图片暂时无法显示（{{ m.image_count }} 张）</div>
              </div>
            </div>
          </template>
        </div>

        <div v-if="detail.status !== 'closed'" class="reply">
          <el-input v-model="content" type="textarea" :rows="3" maxlength="1000" show-word-limit placeholder="补充说明" />
          <AfterSaleImages ref="images" />
        </div>
        <p v-else class="closed">售后单已关闭。还有问题可以在订单记录里对这笔订单重新发起售后。</p>
      </template>
    </div>
    <template #footer>
      <template v-if="detail && detail.status !== 'closed'">
        <el-button :disabled="submitting" @click="close">问题已解决</el-button>
        <el-button type="primary" :loading="submitting" @click="reply">发送</el-button>
      </template>
      <el-button v-else @click="visible = false">关闭</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.body {
  min-height: 160px;
}

.refresh {
  margin-left: 8px;
}

.messages {
  max-height: 340px;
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
}

.mine .bubble {
  background: #d9ecff;
}

.content {
  white-space: pre-wrap;
  word-break: break-word;
  line-height: 22px;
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

.event {
  margin-bottom: 14px;
  color: #606266;
  font-size: 13px;
  line-height: 22px;
  text-align: center;
}

.event-content {
  white-space: pre-wrap;
  word-break: break-word;
}

.amount {
  color: #67c23a;
}

.time {
  margin-left: 4px;
  color: #909399;
  font-size: 12px;
}

.reply > * + * {
  margin-top: 8px;
}

.closed {
  margin: 0;
  color: #909399;
  text-align: center;
}
</style>
