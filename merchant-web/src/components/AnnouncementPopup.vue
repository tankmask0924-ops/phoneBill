<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { type Announcement, announcementApi } from '@/api/portal'

/**
 * 未读公告弹窗：进后台时查一次，之后每 5 分钟、切回页面时再查。多条时一条一条看，点「我知道了」记为已读，读过的不再弹。
 * 关掉弹窗（没点「我知道了」）的这次登录不再弹，下次进来还会弹。
 */
const POLL_MS = 5 * 60 * 1000

const queue = ref<Announcement[]>([])
const visible = ref(false)
const marking = ref(false)
/** 这次打开页面里关掉没读的，不再重复弹 */
const dismissed = new Set<number>()
let timer: ReturnType<typeof setInterval> | undefined
let checking = false

const current = computed(() => queue.value[0] ?? null)

async function check() {
  if (checking || visible.value) {
    return
  }
  checking = true
  try {
    const unread = (await announcementApi.unread()).filter((a) => !dismissed.has(a.id))
    if (unread.length > 0) {
      queue.value = unread
      visible.value = true
    }
  } catch {
    // 拦截器已经提示过，下次再查
  } finally {
    checking = false
  }
}

async function acknowledge() {
  const item = current.value
  if (!item) {
    return
  }
  marking.value = true
  try {
    await announcementApi.markRead(item.id)
    queue.value = queue.value.slice(1)
    if (queue.value.length === 0) {
      visible.value = false
    }
  } finally {
    marking.value = false
  }
}

function onClosed() {
  for (const a of queue.value) {
    dismissed.add(a.id)
  }
  queue.value = []
}

function onVisibility() {
  if (document.visibilityState === 'visible') {
    check()
  }
}

/** 公告页读完后通知这里，避免刚读过的又弹出来 */
defineExpose({ check })

onMounted(() => {
  check()
  timer = setInterval(check, POLL_MS)
  document.addEventListener('visibilitychange', onVisibility)
})

onBeforeUnmount(() => {
  clearInterval(timer)
  document.removeEventListener('visibilitychange', onVisibility)
})
</script>

<template>
  <el-dialog v-model="visible" :title="current?.title ?? '公告'" width="600px" :close-on-click-modal="false" @closed="onClosed">
    <template v-if="current">
      <div class="meta">
        <span>{{ current.published_at }}</span>
        <span v-if="queue.length > 1">还有 {{ queue.length - 1 }} 条未读</span>
      </div>
      <div class="content">{{ current.content }}</div>
    </template>
    <template #footer>
      <el-button type="primary" :loading="marking" @click="acknowledge">{{ queue.length > 1 ? '我知道了，看下一条' : '我知道了' }}</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.meta {
  display: flex;
  justify-content: space-between;
  color: #909399;
  font-size: 12px;
  margin-bottom: 12px;
}

.content {
  white-space: pre-wrap;
  word-break: break-word;
  line-height: 1.7;
  max-height: 55vh;
  overflow-y: auto;
}
</style>
