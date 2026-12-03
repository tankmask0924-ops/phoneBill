import { defineStore } from 'pinia'
import { ref } from 'vue'
import { afterSaleApi } from '@/api/portal'

/** 售后未读数（平台回复、退款、关闭后还没看的售后单），显示在菜单角标上；同一个商户的账号共用 */
export const useAfterSaleStore = defineStore('phone-bill-merchant-after-sale', () => {
  const unread = ref(0)
  let pending: Promise<void> | null = null

  /** 同时只发一个请求；出错下次再查 */
  function refresh(): Promise<void> {
    pending ??= afterSaleApi
      .unreadCount()
      .then((result) => {
        unread.value = result.count
      })
      .catch(() => {})
      .finally(() => {
        pending = null
      })
    return pending
  }

  function set(count: number) {
    unread.value = count
  }

  function reset() {
    unread.value = 0
  }

  return { unread, refresh, set, reset }
})
