<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { changePassword } from '@/api/auth'
import AnnouncementPopup from '@/components/AnnouncementPopup.vue'
import ChangePasswordDialog from '@/components/ChangePasswordDialog.vue'
import { useAfterSaleStore } from '@/stores/afterSale'
import { useAuthStore } from '@/stores/auth'
import { useMeStore } from '@/stores/me'
import { useSiteStore } from '@/stores/site'
import AppLayout from './AppLayout.vue'
import { menus } from './menus'

const auth = useAuthStore()
const router = useRouter()
const site = useSiteStore()
const passwordDialog = ref(false)
const meStore = useMeStore()
/** 路由守卫进来之前已经取过 */
const me = computed(() => meStore.me)

/** 右上角显示「商户名 · 账号」 */
const displayName = computed(() => (me.value ? `${me.value.merchant_name} · ${auth.username}` : auth.username))

/** 菜单上的售后未读数：进后台、换页面、切回页面时和每分钟刷新 */
const afterSale = useAfterSaleStore()
const route = useRoute()
const menusWithBadge = computed(() => menus.map((item) => (item.path === '/after-sales' ? { ...item, badge: afterSale.unread } : item)))

function refreshUnread() {
  if (!document.hidden) {
    afterSale.refresh()
  }
}

let timer: ReturnType<typeof setInterval> | undefined
watch(() => route.path, refreshUnread)
onMounted(() => {
  refreshUnread()
  timer = setInterval(refreshUnread, 60_000)
  document.addEventListener('visibilitychange', refreshUnread)
})
onBeforeUnmount(() => {
  clearInterval(timer)
  document.removeEventListener('visibilitychange', refreshUnread)
})

function logout() {
  afterSale.reset()
  auth.clear()
  meStore.clear()
  router.push({ name: 'login' })
}
</script>

<template>
  <el-alert
    v-if="me?.merchant_status === 'disabled'"
    type="error"
    :closable="false"
    center
    title="你的商户已被停用，暂时不能下单，历史数据仍可查看。如有疑问请联系平台。"
  />
  <AppLayout
    :title="site.name"
    :menus="menusWithBadge"
    :username="displayName"
    @logout="logout"
    @change-password="passwordDialog = true"
  />
  <ChangePasswordDialog v-model="passwordDialog" :submit="changePassword" @changed="auth.setToken" />
  <AnnouncementPopup />
</template>
