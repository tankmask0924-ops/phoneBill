import { ElNotification, type NotificationHandle } from 'element-plus'
import { computed, h, onBeforeUnmount, watch } from 'vue'
import { type RouteLocationRaw, useRoute, useRouter } from 'vue-router'
import { usePermissionStore } from '@/stores/permission'
import { type ReminderCounts, type ReminderGroup, useTodoStore } from '@/stores/todo'

const INTERVAL = 60_000

/** 提醒里的一项：点了跳到 to */
interface ReminderItem {
  key: string
  label: string
  action: string
  to: RouteLocationRaw
}

/** 每组单独查、单独记提醒基准，互不影响 */
interface ReminderGroupConfig {
  name: ReminderGroup
  permission: string
  items: ReminderItem[]
}

const GROUPS: ReminderGroupConfig[] = [
  {
    name: 'funding',
    permission: 'funding.view',
    items: [
      { key: 'pending_funding_requests', label: '待审批加款', action: '去审批', to: { path: '/merchant/funding-requests', query: { tab: 'requests' } } },
      { key: 'pending_payer_accounts', label: '待审核付款账号', action: '去审核', to: { path: '/merchant/funding-requests', query: { tab: 'payers' } } },
    ],
  },
  {
    name: 'afterSale',
    permission: 'after_sale.view',
    items: [{ key: 'pending_after_sales', label: '待处理售后', action: '去处理', to: { path: '/after-sale/list', query: { status: 'pending' } } }],
  },
]

/**
 * 待办实时刷新：管理员在后台任意页面，每分钟、每次换页面、切回页面时查一次待办。
 * - 加款待办（funding.view）、待处理售后（after_sale.view）：数量比上次提醒时多了就在右下角弹出（要手动关），点哪一项跳到对应的页面；
 * - 异常订单、等待处理（order.view）：只刷新菜单角标，不弹提醒。
 * 在后台布局里调用，退出登录离开布局时停止。
 */
export function useTodoReminder() {
  const permission = usePermissionStore()
  const store = useTodoStore()
  const route = useRoute()
  const router = useRouter()
  let timer: ReturnType<typeof setInterval> | undefined
  let handle: NotificationHandle | null = null
  let stopped = false

  function close() {
    handle?.close()
    handle = null
  }

  function open(to: RouteLocationRaw) {
    close()
    router.push(to)
  }

  /** 当前数量：store 里的，没查过的算 0 */
  function counts(group: ReminderGroup): ReminderCounts {
    return { ...(group === 'funding' ? store.todos : store.afterSaleTodos) }
  }

  const total = computed(() => store.total + store.afterSaleCount)

  /** 内容跟着 store 走，弹出后数量变了也会更新 */
  function render() {
    return h(
      'div',
      GROUPS.flatMap((group) => {
        const current = counts(group.name)
        return group.items
          .filter((item) => (current[item.key] ?? 0) > 0)
          .map((item) =>
            h('div', { style: 'cursor: pointer; line-height: 26px', onClick: () => open(item.to) }, [
              `${item.label} `,
              h('b', { style: 'color: #e6a23c' }, String(current[item.key])),
              ' 条',
              h('span', { style: 'margin-left: 8px; color: #409eff' }, `${item.action} ›`),
            ]),
          )
      }),
    )
  }

  let groups: ReminderGroupConfig[] = []
  let ordersEnabled = false

  async function check() {
    if (stopped || document.hidden) {
      return
    }
    if (ordersEnabled) {
      store.refreshOrders(true).catch(() => {})
    }
    await remind()
  }

  async function remind() {
    const loaded = await Promise.all(
      groups.map((group) =>
        (group.name === 'funding' ? store.refresh(true) : store.refreshAfterSales(true)).then(
          () => group,
          () => null,
        ),
      ),
    )
    if (stopped) {
      return
    }
    let fresh = false
    for (const group of loaded) {
      if (!group) {
        continue
      }
      const current = counts(group.name)
      const last = store.notified(group.name)
      fresh = fresh || group.items.some((item) => (current[item.key] ?? 0) > (last?.[item.key] ?? 0))
      // 处理掉一些后基准跟着降，之后再来新的还会提醒
      store.setNotified(group.name, current)
    }
    if (total.value === 0) {
      close()
    } else if (fresh) {
      // 有新的待办：关掉旧的重新弹，引起注意
      close()
      handle = ElNotification({
        title: '有新的待办',
        message: render,
        type: 'warning',
        position: 'bottom-right',
        duration: 0,
        onClose: () => {
          handle = null
        },
      })
    }
  }

  function onVisibilityChange() {
    if (!document.hidden) {
      check()
    }
  }

  // 都处理完了（包括在加款申请页、售后单页处理后马上刷新的）就收起提醒
  watch(total, (value) => value === 0 && close())

  let enabled = false
  watch(
    () => route.path,
    () => enabled && check(),
  )

  permission
    .load()
    .then(() => {
      groups = GROUPS.filter((group) => permission.can(group.permission))
      ordersEnabled = permission.can('order.view')
      if (stopped || (groups.length === 0 && !ordersEnabled)) {
        return
      }
      enabled = true
      check()
      timer = setInterval(check, INTERVAL)
      document.addEventListener('visibilitychange', onVisibilityChange)
    })
    .catch(() => {})

  onBeforeUnmount(() => {
    stopped = true
    clearInterval(timer)
    document.removeEventListener('visibilitychange', onVisibilityChange)
    close()
  })
}
