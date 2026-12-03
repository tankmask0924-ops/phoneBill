import { Bell, Box, ChatLineSquare, CircleClose, CreditCard, DataLine, Document, Folder, Goods, HomeFilled, Key, List, Lock, Money, OfficeBuilding, Picture, RefreshLeft, Search, Service, Setting, Shop, ShoppingBag, Tickets, Timer, Tools, UserFilled, Wallet, Warning } from '@element-plus/icons-vue'
import type { MenuItem } from '@/types'

/** permission 对应后端 #[RequiresPermission] 的查看权限，没有权限的菜单不显示 */
export const menus: MenuItem[] = [
  { path: '/dashboard', title: '首页', icon: HomeFilled },
  {
    path: '/order',
    title: '订单中心',
    icon: List,
    children: [
      { path: '/order/orders', title: '订单', icon: Tickets, permission: 'order.view' },
      { path: '/order/abnormal', title: '异常订单', icon: Warning, permission: 'order.view' },
      { path: '/order/held', title: '等待处理', icon: Timer, permission: 'order.view' },
      { path: '/order/cancels', title: '撤单订单', icon: RefreshLeft, permission: 'order.view' },
    ],
  },
  {
    path: '/product',
    title: '商品中心',
    icon: Goods,
    children: [
      { path: '/product/suppliers', title: '供应商', icon: Shop, permission: 'supplier.view' },
      { path: '/product/supplier-products', title: '供应商商品', icon: Box, permission: 'supplier_product.view' },
      { path: '/product/categories', title: '商品分类', icon: Folder, permission: 'product.view' },
      { path: '/product/products', title: '平台商品', icon: ShoppingBag, permission: 'product.view' },
      { path: '/product/stats', title: '商品统计', icon: DataLine, permission: 'product.view' },
    ],
  },
  {
    path: '/merchant',
    title: '商户中心',
    icon: OfficeBuilding,
    children: [
      { path: '/merchant/merchants', title: '商户', icon: Tickets, permission: 'merchant.view' },
      { path: '/merchant/balance-logs', title: '资金流水', icon: Money, permission: 'merchant.view' },
      { path: '/merchant/funding-requests', title: '加款申请', icon: Wallet, permission: 'funding.view' },
      { path: '/merchant/receiving-accounts', title: '收款配置', icon: CreditCard, permission: 'funding.view' },
      { path: '/merchant/announcements', title: '公告', icon: Bell, permission: 'announcement.manage' },
    ],
  },
  {
    path: '/after-sale',
    title: '售后中心',
    icon: Service,
    children: [
      { path: '/after-sale/list', title: '售后单', icon: ChatLineSquare, permission: 'after_sale.view' },
      { path: '/after-sale/refunds', title: '退款订单', icon: RefreshLeft, permission: 'after_sale.view' },
      { path: '/after-sale/categories', title: '售后分类', icon: Folder, permission: 'after_sale.view' },
    ],
  },
  {
    path: '/risk',
    title: '风控',
    icon: Lock,
    children: [
      { path: '/risk/segments', title: '号段查询', icon: Search, permission: 'risk.view' },
      { path: '/risk/blacklist', title: '号码黑名单', icon: CircleClose, permission: 'risk.view' },
      { path: '/risk/maintenances', title: '通道维护', icon: Tools, permission: 'risk.view' },
    ],
  },
  {
    path: '/system',
    title: '系统设置',
    icon: Setting,
    children: [
      { path: '/system/admin-users', title: '管理员账号', icon: UserFilled, permission: 'admin_user.view' },
      { path: '/system/roles', title: '角色权限', icon: Key, permission: 'role.view' },
      { path: '/system/operation-logs', title: '操作日志', icon: Document, permission: 'operation_log.view' },
      { path: '/system/security-logs', title: '登录日志', icon: Lock, permission: 'operation_log.view' },
      { path: '/system/storage', title: '系统配置', icon: Picture, permission: 'setting.manage' },
    ],
  },
]
