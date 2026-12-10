/**
 * 后端枚举值的中文名和标签颜色。
 * 值以后端校验白名单为准（见各 Service 里的常量）。
 */

export type TagType = 'primary' | 'success' | 'info' | 'warning' | 'danger'

export interface LabelItem {
  label: string
  type?: TagType
}

export type LabelMap = Record<string, LabelItem>

/** 转成 el-select 的选项 */
export function toOptions(map: LabelMap): { value: string; label: string }[] {
  return Object.entries(map).map(([value, item]) => ({ value, label: item.label }))
}

export function labelOf(map: LabelMap, value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') {
    return '-'
  }
  return map[value]?.label ?? value
}

export const adminUserStatusLabels: LabelMap = {
  active: { label: '启用', type: 'success' },
  disabled: { label: '禁用', type: 'info' },
}

/** 角色名：超级管理员角色在库里叫 super_admin */
export function roleLabel(name: string | null | undefined): string {
  return name === 'super_admin' ? '超级管理员' : (name ?? '-')
}

/** 供应商：启用 / 停用 */
export const supplierStatusLabels: LabelMap = {
  active: { label: '启用', type: 'success' },
  disabled: { label: '停用', type: 'info' },
}

/** 供应商商品、平台商品：上架 / 下架 */
export const shelfStatusLabels: LabelMap = {
  active: { label: '上架', type: 'success' },
  disabled: { label: '下架', type: 'info' },
}

/** 运营商，见 App\Enum\Operator */
/** type 也用来给按运营商区分的表格行上底色（见省份商品统计） */
/** 下单来源 */
export const orderSourceLabels: LabelMap = {
  api: { label: '接口', type: 'info' },
  batch: { label: '批量下单', type: 'primary' },
}

export const operatorLabels: LabelMap = {
  cmcc: { label: '移动', type: 'success' },
  cucc: { label: '联通', type: 'warning' },
  ctcc: { label: '电信', type: 'primary' },
  cbn: { label: '广电', type: 'danger' },
}

/** 资金流水类型，见 App\Model\MerchantBalanceLog */
export const balanceTypeLabels: LabelMap = {
  recharge: { label: '加款', type: 'success' },
  deduct: { label: '扣款', type: 'warning' },
  order_pay: { label: '下单扣款' },
  order_refund: { label: '失败退款', type: 'success' },
  aftersale_refund: { label: '售后退款', type: 'success' },
}

/** 订单状态，见 App\Model\Order */
export const orderStatusLabels: LabelMap = {
  pending: { label: '待提交', type: 'info' },
  processing: { label: '充值中', type: 'primary' },
  abnormal: { label: '异常', type: 'danger' },
  timeout: { label: '超时', type: 'warning' },
  held: { label: '等待处理', type: 'danger' },
  success: { label: '成功', type: 'success' },
  failed: { label: '失败（已退款）', type: 'warning' },
}

/** 供应商提交状态 */
/** 订单的撤单状态（订单状态本身不因撤单改变） */
export const cancelStatusLabels: LabelMap = {
  cancelling: { label: '撤单中', type: 'warning' },
  cancelled: { label: '已撤单', type: 'info' },
  rejected: { label: '撤单失败', type: 'danger' },
}

/** 一次撤单请求的结果 */
export const cancelRecordStatusLabels: LabelMap = {
  accepted: { label: '上游已受理', type: 'success' },
  rejected: { label: '被拒绝', type: 'danger' },
  unclear: { label: '没拿到明确答复', type: 'warning' },
  local: { label: '未提交，直接退款', type: 'info' },
}

/** 谁撤的单 */
export const cancelSourceLabels: LabelMap = {
  api: { label: '开放接口', type: 'info' },
  merchant: { label: '商户后台', type: 'primary' },
  admin: { label: '管理后台', type: 'warning' },
}

export const attemptStatusLabels: LabelMap = {
  processing: { label: '处理中', type: 'primary' },
  success: { label: '成功', type: 'success' },
  failed: { label: '失败', type: 'warning' },
}

/**
 * 调供应商接口通不通（查单记录的 HTTP 状态码）：0 = 没拿到响应（连不上、超时），2xx 正常，其他是上游报错（被限流、服务出错等）。
 * null 表示没记录（这个字段加上之前的查单，或者驱动不发 HTTP 请求），不显示。
 */
export function httpCallLabel(status: number | null | undefined): LabelItem | null {
  if (status === null || status === undefined) {
    return null
  }
  if (status === 0) {
    return { label: '接口不通（连不上或超时）', type: 'danger' }
  }
  if (status >= 200 && status < 300) {
    return { label: `接口正常（HTTP ${status}）`, type: 'success' }
  }
  return { label: `接口报错（HTTP ${status}）`, type: 'warning' }
}

/**
 * 一次查单上游给的结果。处理中分三种：接口不通 / 报错时没拿到上游结果；上游返回了非终态（不带说明）；
 * 上游的返回没看懂（驱动带了原因说明），驱动为防重复充值都按处理中。
 */
export function queryOutcomeLabel(r: { status: string; message: string | null; http_status: number | null; not_found: boolean }): LabelItem {
  if (r.status === 'success') {
    return { label: '供应商确认成功', type: 'success' }
  }
  if (r.not_found) {
    return { label: '供应商查不到这笔订单', type: 'danger' }
  }
  if (r.status === 'failed') {
    return { label: '供应商确认失败', type: 'danger' }
  }
  const call = httpCallLabel(r.http_status)
  if (call && call.type !== 'success') {
    return { label: '没拿到上游结果', type: 'warning' }
  }
  if (r.message) {
    return { label: '没有明确结果', type: 'warning' }
  }
  return { label: '供应商返回处理中', type: 'primary' }
}

/** 通知商户的状态 */
export const notifyStatusLabels: LabelMap = {
  none: { label: '无需通知', type: 'info' },
  pending: { label: '待通知', type: 'info' },
  retrying: { label: '重试中', type: 'warning' },
  success: { label: '已送达', type: 'success' },
  failed: { label: '已放弃', type: 'danger' },
}

/** 通道维护状态 */
export const maintenanceStateLabels: LabelMap = {
  active: { label: '维护中', type: 'danger' },
  upcoming: { label: '未开始', type: 'warning' },
  ended: { label: '已结束', type: 'info' },
}

/** 供应商覆盖省份：* 表示全国 */
export function provincesLabel(provinces: string[]): string {
  return provinces.includes('*') ? '全国' : provinces.join('、')
}

/** 售后单状态，见 App\Model\AfterSale */
export const afterSaleStatusLabels: LabelMap = {
  pending: { label: '待处理', type: 'warning' },
  replied: { label: '已回复', type: 'primary' },
  closed: { label: '已完成', type: 'success' },
}

/** 加款申请、商户付款账号的审核状态 */
export const fundingStatusLabels: LabelMap = {
  pending: { label: '待审核', type: 'warning' },
  approved: { label: '已通过', type: 'success' },
  rejected: { label: '已驳回', type: 'danger' },
}

/** 在线支付（支付宝扫码转账）状态 */
export const onlinePaymentStatusLabels: LabelMap = {
  pending: { label: '未到账', type: 'warning' },
  paid: { label: '已到账', type: 'success' },
  expired: { label: '已过期', type: 'info' },
  cancelled: { label: '已取消', type: 'info' },
}

/** 收款账户、付款账号类型，见 App\Enum\PaymentAccountType */
export const paymentAccountTypeLabels: LabelMap = {
  alipay: { label: '支付宝' },
  bank: { label: '对公账户' },
}

/** 权限 / 操作日志的模块，见 AdminBootstrapService::KNOWN_PERMISSIONS 的 module 和权限编码前缀 */
export const moduleLabels: LabelMap = {
  system: { label: '系统设置' },
  product: { label: '商品中心' },
  risk: { label: '风控' },
  merchant: { label: '商户中心' },
  order: { label: '订单中心' },
  funding: { label: '加款' },
  after_sale: { label: '售后中心' },
  setting: { label: '系统配置' },
  admin_user: { label: '管理员账号' },
  role: { label: '角色权限' },
}

/** 操作日志 action：Service 手动记的 + AdminOperationLogAspect 按方法名自动生成的 */
/** 登录日志：哪一端，对应 App\Model\SecurityLog::PORTAL_* */
export const securityPortalLabels: LabelMap = {
  admin: { label: '管理后台' },
  merchant: { label: '商户后台' },
}

/** 登录日志事件，对应 App\Model\SecurityLog::EVENT_* */
export const securityEventLabels: LabelMap = {
  login_success: { label: '登录成功', type: 'success' },
  login_failed: { label: '登录失败', type: 'danger' },
  login_sms_sent: { label: '密码通过，已发短信验证码' },
  change_password: { label: '修改自己的密码', type: 'warning' },
  reset_secret: { label: '重置签名密钥', type: 'warning' },
  update_ip_whitelist: { label: '修改 IP 白名单', type: 'warning' },
  bind_mobile: { label: '绑定 / 修改手机' },
  set_sms_login: { label: '开关登录短信验证' },
  batch_order: { label: '批量下单', type: 'primary' },
}

/** 登录失败原因，对应 App\Model\SecurityLog::REASON_* */
export const securityReasonLabels: LabelMap = {
  unknown_user: { label: '用户名不存在' },
  wrong_password: { label: '密码错误' },
  disabled: { label: '账号已禁用' },
  sms_code: { label: '短信验证码错误' },
  no_mobile: { label: '没有设置手机号' },
}

export const operationActionLabels: LabelMap = {
  create_admin_user: { label: '新建管理员' },
  update_admin_user: { label: '修改管理员' },
  enable_admin_user: { label: '启用管理员' },
  disable_admin_user: { label: '禁用管理员' },
  reset_admin_password: { label: '重置管理员密码' },
  create_role: { label: '新建角色' },
  update_role: { label: '修改角色' },
  delete_role: { label: '删除角色' },
  create_supplier: { label: '新建供应商' },
  update_supplier: { label: '修改供应商' },
  enable_supplier: { label: '启用供应商' },
  disable_supplier: { label: '停用供应商' },
  create_supplier_product: { label: '新建供应商商品' },
  update_supplier_product: { label: '修改供应商商品' },
  sync_supplier_product_cost: { label: '同步供应商商品成本价' },
  enable_supplier_product: { label: '上架供应商商品' },
  disable_supplier_product: { label: '下架供应商商品' },
  create_product_category: { label: '新建商品分类' },
  update_product_category: { label: '修改商品分类' },
  delete_product_category: { label: '删除商品分类' },
  create_product: { label: '新建平台商品' },
  update_product: { label: '修改平台商品' },
  enable_product: { label: '上架平台商品' },
  disable_product: { label: '下架平台商品' },
  create_merchant: { label: '新建商户' },
  update_merchant: { label: '修改商户' },
  enable_merchant: { label: '启用商户' },
  disable_merchant: { label: '停用商户' },
  reset_merchant_secret: { label: '重置商户密钥' },
  recharge_merchant: { label: '商户加款' },
  deduct_merchant: { label: '商户扣款' },
  open_merchant_product: { label: '给商户开通商品' },
  update_merchant_product: { label: '修改商户商品价格' },
  add_blacklist: { label: '加入黑名单' },
  remove_blacklist: { label: '移出黑名单' },
  create_maintenance: { label: '添加通道维护' },
  finish_maintenance: { label: '结束通道维护' },
  query_order: { label: '人工查单' },
  confirm_order_success: { label: '异常订单置成功' },
  confirm_order_failed: { label: '异常订单置失败' },
  reverse_order: { label: '订单冲正' },
  resend_order_notify: { label: '重发商户通知（旧）' },
  resubmit_order: { label: '失败订单重新提交（已下线）' },
  manual_notify_order: { label: '手动回调' },
  resupply_order: { label: '手动补单' },
  create_receiving_account: { label: '新建收款账户' },
  update_receiving_account: { label: '修改收款账户' },
  enable_receiving_account: { label: '启用收款账户' },
  disable_receiving_account: { label: '停用收款账户' },
  assign_receiving_account: { label: '分配收款账户' },
  assign_merchant_receiving_accounts: { label: '商户收款配置' },
  approve_payer_account: { label: '付款账号审核通过' },
  reject_payer_account: { label: '付款账号驳回' },
  approve_funding_request: { label: '加款申请通过（入账）' },
  reject_funding_request: { label: '加款申请驳回' },
  update_storage_setting: { label: '修改存储配置' },
  update_notify_setting: { label: '修改回调域名' },
  update_sms_setting: { label: '修改短信配置' },
  create_merchant_user: { label: '开通商户后台账号' },
  enable_merchant_user: { label: '启用商户后台账号' },
  disable_merchant_user: { label: '禁用商户后台账号' },
  reset_merchant_user_password: { label: '重置商户后台账号密码' },
  unbind_merchant_user_mobile: { label: '解绑商户后台账号手机' },
  create_after_sale_category: { label: '新建售后分类' },
  update_after_sale_category: { label: '修改售后分类' },
  delete_after_sale_category: { label: '删除售后分类' },
  reply: { label: '回复售后单' },
  note: { label: '售后单内部备注' },
  close_after_sale: { label: '完成售后单' },
  refund_after_sale: { label: '售后退款' },
}
