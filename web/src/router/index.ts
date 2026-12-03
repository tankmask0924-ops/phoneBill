import { createRouter, createWebHistory } from 'vue-router'
import Layout from '@/layout/index.vue'
import { useAuthStore } from '@/stores/auth'

declare module 'vue-router' {
  interface RouteMeta {
    /** 显示在顶栏和浏览器标题 */
    title?: string
    /** 无需登录即可访问 */
    public?: boolean
  }
}

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: () => import('@/views/LoginView.vue'),
      meta: { title: '登录', public: true },
    },
    {
      path: '/',
      component: Layout,
      redirect: '/dashboard',
      children: [
        {
          path: 'dashboard',
          name: 'dashboard',
          component: () => import('@/views/DashboardView.vue'),
          meta: { title: '首页' },
        },
        {
          path: 'order/orders',
          name: 'orders',
          component: () => import('@/views/order/OrderListView.vue'),
          meta: { title: '订单' },
        },
        {
          path: 'order/abnormal',
          name: 'abnormal-orders',
          component: () => import('@/views/order/OrderListView.vue'),
          props: { abnormal: true },
          meta: { title: '异常订单' },
        },
        {
          path: 'order/held',
          name: 'held-orders',
          component: () => import('@/views/order/OrderListView.vue'),
          props: { held: true },
          meta: { title: '等待处理' },
        },
        {
          path: 'order/cancels',
          name: 'cancel-orders',
          component: () => import('@/views/order/OrderListView.vue'),
          props: { cancelled: true },
          meta: { title: '撤单订单' },
        },
        {
          path: 'merchant/funding-requests',
          name: 'funding-requests',
          component: () => import('@/views/merchant/FundingRequestView.vue'),
          meta: { title: '加款申请' },
        },
        {
          path: 'merchant/receiving-accounts',
          name: 'receiving-accounts',
          component: () => import('@/views/merchant/ReceivingAccountView.vue'),
          meta: { title: '收款配置' },
        },
        {
          path: 'system/storage',
          name: 'storage-setting',
          component: () => import('@/views/system/StorageSettingView.vue'),
          meta: { title: '系统配置' },
        },
        {
          path: 'product/suppliers',
          name: 'suppliers',
          component: () => import('@/views/product/SupplierListView.vue'),
          meta: { title: '供应商' },
        },
        {
          path: 'product/supplier-products',
          name: 'supplier-products',
          component: () => import('@/views/product/SupplierProductListView.vue'),
          meta: { title: '供应商商品' },
        },
        {
          path: 'product/categories',
          name: 'product-categories',
          component: () => import('@/views/product/ProductCategoryListView.vue'),
          meta: { title: '商品分类' },
        },
        {
          path: 'product/products',
          name: 'products',
          component: () => import('@/views/product/ProductListView.vue'),
          meta: { title: '平台商品' },
        },
        {
          path: 'product/stats',
          name: 'product-stats',
          component: () => import('@/views/product/ProductStatsView.vue'),
          meta: { title: '商品统计' },
        },
        {
          path: 'merchant/merchants',
          name: 'merchants',
          component: () => import('@/views/merchant/MerchantListView.vue'),
          meta: { title: '商户' },
        },
        {
          path: 'merchant/announcements',
          name: 'announcements',
          component: () => import('@/views/merchant/AnnouncementListView.vue'),
          meta: { title: '公告' },
        },
        {
          path: 'merchant/balance-logs',
          name: 'balance-logs',
          component: () => import('@/views/merchant/BalanceLogView.vue'),
          meta: { title: '资金流水' },
        },
        {
          path: 'after-sale/list',
          name: 'after-sales',
          component: () => import('@/views/after-sale/AfterSaleListView.vue'),
          meta: { title: '售后单' },
        },
        {
          path: 'after-sale/refunds',
          name: 'after-sale-refunds',
          component: () => import('@/views/after-sale/RefundOrderListView.vue'),
          meta: { title: '退款订单' },
        },
        {
          path: 'after-sale/categories',
          name: 'after-sale-categories',
          component: () => import('@/views/after-sale/AfterSaleCategoryListView.vue'),
          meta: { title: '售后分类' },
        },
        {
          path: 'risk/segments',
          name: 'segments',
          component: () => import('@/views/risk/SegmentLookupView.vue'),
          meta: { title: '号段查询' },
        },
        {
          path: 'risk/blacklist',
          name: 'blacklist',
          component: () => import('@/views/risk/BlacklistView.vue'),
          meta: { title: '号码黑名单' },
        },
        {
          path: 'risk/maintenances',
          name: 'maintenances',
          component: () => import('@/views/risk/MaintenanceView.vue'),
          meta: { title: '通道维护' },
        },
        {
          path: 'system/admin-users',
          name: 'admin-users',
          component: () => import('@/views/system/AdminUserListView.vue'),
          meta: { title: '管理员账号' },
        },
        {
          path: 'system/roles',
          name: 'roles',
          component: () => import('@/views/system/RoleListView.vue'),
          meta: { title: '角色权限' },
        },
        {
          path: 'system/operation-logs',
          name: 'operation-logs',
          component: () => import('@/views/system/OperationLogView.vue'),
          meta: { title: '操作日志' },
        },
        {
          path: 'system/security-logs',
          name: 'security-logs',
          component: () => import('@/views/system/SecurityLogView.vue'),
          meta: { title: '登录日志' },
        },
      ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

router.beforeEach((to) => {
  const loggedIn = useAuthStore().isLoggedIn
  if (to.meta.public) {
    // 已登录时访问登录页，直接回首页
    return to.name === 'login' && loggedIn ? { path: '/' } : true
  }
  return loggedIn ? true : { name: 'login', query: { redirect: to.fullPath } }
})

export default router
