import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { type AdminAfterSaleTodos, type AdminOrderTodos, type AdminTodos, dashboardApi } from '@/api/dashboard'

/** 上次右下角提醒时的数量，存在浏览器里：刷新页面、多开标签页时同样的数量不再提醒 */
const NOTIFIED_KEYS = {
  funding: 'phone-bill-admin-todo:notified',
  afterSale: 'phone-bill-admin-todo:notified-after-sale',
}

/** 右下角提醒分两组，各自记基准：加款（funding.view）、售后（after_sale.view） */
export type ReminderGroup = keyof typeof NOTIFIED_KEYS
export type ReminderCounts = Record<string, number>

/**
 * 待办数量：待审批加款、待审核付款账号（funding.view）；待处理售后（after_sale.view）；异常订单、等待处理订单（order.view，只显示角标和首页卡片，不弹提醒）。
 * 首页卡片、菜单角标、右下角提醒共用，layout/todoReminder.ts 每分钟刷新一次。
 */
export const useTodoStore = defineStore('phone-bill-admin-todo', () => {
  const todos = ref<AdminTodos | null>(null)
  /** 加款申请页的两个页签加起来，显示在菜单角标上 */
  const total = computed(() => (todos.value ? todos.value.pending_funding_requests + todos.value.pending_payer_accounts : 0))
  let pending: Promise<AdminTodos> | null = null

  const orderTodos = ref<AdminOrderTodos | null>(null)
  /** 异常订单数，显示在「异常订单」菜单角标上 */
  const abnormalCount = computed(() => orderTodos.value?.abnormal_orders ?? 0)
  /** 等待处理订单数，显示在「等待处理」菜单角标上 */
  const heldCount = computed(() => orderTodos.value?.held_orders ?? 0)
  let pendingOrders: Promise<AdminOrderTodos> | null = null

  const afterSaleTodos = ref<AdminAfterSaleTodos | null>(null)
  /** 待处理售后单数，显示在「售后单」菜单角标上 */
  const afterSaleCount = computed(() => afterSaleTodos.value?.pending_after_sales ?? 0)
  let pendingAfterSales: Promise<AdminAfterSaleTodos> | null = null

  /** 同 refresh()，查待处理售后单数 */
  async function refreshAfterSales(silent = false): Promise<AdminAfterSaleTodos> {
    pendingAfterSales ??= dashboardApi.afterSaleTodos(silent).finally(() => {
      pendingAfterSales = null
    })
    afterSaleTodos.value = await pendingAfterSales
    return afterSaleTodos.value
  }

  /** 同 refresh()，查异常订单数、等待处理订单数 */
  async function refreshOrders(silent = false): Promise<AdminOrderTodos> {
    pendingOrders ??= dashboardApi.orderTodos(silent).finally(() => {
      pendingOrders = null
    })
    orderTodos.value = await pendingOrders
    return orderTodos.value
  }

  /** 同时只发一个请求；silent 表示出错不弹提示（轮询用） */
  async function refresh(silent = false): Promise<AdminTodos> {
    pending ??= dashboardApi.todos(silent).finally(() => {
      pending = null
    })
    todos.value = await pending
    return todos.value
  }

  function notified(group: ReminderGroup): ReminderCounts | null {
    try {
      const raw = localStorage.getItem(NOTIFIED_KEYS[group])
      return raw ? (JSON.parse(raw) as ReminderCounts) : null
    } catch {
      return null
    }
  }

  function setNotified(group: ReminderGroup, value: ReminderCounts | null) {
    try {
      if (value) {
        localStorage.setItem(NOTIFIED_KEYS[group], JSON.stringify(value))
      } else {
        localStorage.removeItem(NOTIFIED_KEYS[group])
      }
    } catch {
      // 浏览器禁用了存储，只是刷新后会再提醒一次
    }
  }

  /** 登录时调用：清掉上个账号的数量，登录后有待办就提醒一次 */
  function reset() {
    todos.value = null
    orderTodos.value = null
    afterSaleTodos.value = null
    setNotified('funding', null)
    setNotified('afterSale', null)
  }

  return { todos, total, refresh, orderTodos, abnormalCount, heldCount, refreshOrders, afterSaleTodos, afterSaleCount, refreshAfterSales, notified, setNotified, reset }
})
