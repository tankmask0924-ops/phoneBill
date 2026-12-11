<script setup lang="ts">
import type { Order, ResubmitSupplier } from '@/api/order'
import type { OperatorCode } from '@/api/product'
import { labelOf, operatorLabels } from '@/utils/labels'
import { ElMessageBox, ElMessage } from 'element-plus'
import { computed, ref, watch } from 'vue'

/**
 * 等待处理订单重新提交（单笔从详情进，批量从列表勾选进）：先选供应商、再选运营商、再选商品，提交前二次确认差额。
 * 确认后交给页面去调接口。
 */
const props = defineProps<{
  orders: Order[]
  fromDetail: boolean
  suppliers: ResubmitSupplier[]
  /** 单笔时上次提交的成本，用来提醒成本变化 */
  lastCost?: string
}>()
const emit = defineEmits<{ confirm: [supplierProductId: number, remark: string] }>()
const visible = defineModel<boolean>({ required: true })

const form = ref<{ supplier_id: number | undefined; operator: string; supplier_product_id: number | undefined; remark: string }>({
  supplier_id: undefined,
  operator: '',
  supplier_product_id: undefined,
  remark: '',
})

watch(visible, (open) => {
  if (open) {
    const operators = [...new Set(props.orders.map((o) => o.operator))]
    form.value = { supplier_id: undefined, operator: operators.length === 1 ? operators[0] : '', supplier_product_id: undefined, remark: '' }
  }
})

/** 金额字符串按分算，避免浮点误差 */
const cents = (v: string | number) => Math.round(Number(v) * 100)
const yuan = (c: number) => (c / 100).toFixed(2)

const supplier = computed(() => props.suppliers.find((s) => s.supplier_id === form.value.supplier_id))

/** 选中供应商的商品支持的运营商 */
const operators = computed(() => {
  const codes = new Set(supplier.value?.products.flatMap((p) => p.operators) ?? [])
  return Object.keys(operatorLabels).filter((code) => codes.has(code as OperatorCode))
})

/** 选中供应商、运营商下的商品，和订单同面值的排在前面 */
const products = computed(() => {
  const face = props.orders[0]?.face_value
  return (supplier.value?.products ?? [])
    .filter((p) => p.operators.includes(form.value.operator as OperatorCode))
    .slice()
    .sort((a, b) => Number(b.face_value === face) - Number(a.face_value === face))
})

const product = computed(() => products.value.find((p) => p.supplier_product_id === form.value.supplier_product_id))

watch(
  () => form.value.supplier_id,
  (supplierId) => {
    // 打开弹窗时整个表单重置，supplier_id 变回空：保留默认的运营商（订单的运营商）
    if (supplierId === undefined) {
      return
    }
    // 换了供应商：优先选订单号码的运营商（批量时都一样才有），这家没有就保留当前的，再不行只有一个就选上
    const available = operators.value
    const own = [...new Set(props.orders.map((o) => o.operator as string))]
    if (own.length === 1 && available.includes(own[0])) {
      form.value.operator = own[0]
    } else if (!available.includes(form.value.operator)) {
      form.value.operator = available.length === 1 ? available[0] : ''
    }
    form.value.supplier_product_id = undefined
  },
)
watch(
  () => form.value.operator,
  () => {
    form.value.supplier_product_id = undefined
  },
)

/** 选好商品后的金额对比和要提醒的差异 */
const check = computed(() => {
  const p = product.value
  const orders = props.orders
  if (!p || orders.length === 0) {
    return null
  }
  const sale = orders.reduce((sum, o) => sum + cents(o.sale_price), 0)
  const cost = cents(p.cost_price) * orders.length
  const diff = sale - cost
  const warnings: string[] = []
  const face = orders[0].face_value
  if (p.face_value !== face) {
    warnings.push(`商品面值 ${p.face_value} 元和订单面值 ${face} 元不一致，可能充错金额`)
  }
  if (diff < 0) {
    warnings.push(`成本高于扣款，${orders.length > 1 ? '合计' : ''}亏损 ${yuan(-diff)} 元`)
  }
  const unsupported = orders.filter((o) => !p.operators.includes(o.operator)).length
  if (unsupported) {
    warnings.push(`${unsupported} 笔订单的号码运营商这个商品不支持，会提交不了`)
  }
  // 单笔：和上次提交的成本比
  if (props.lastCost !== undefined && cents(props.lastCost) !== cents(p.cost_price)) {
    const change = cents(p.cost_price) - cents(props.lastCost)
    warnings.push(`成本比上次提交（${props.lastCost} 元）${change > 0 ? '高' : '低'} ${yuan(Math.abs(change))} 元`)
  }
  return { sale: yuan(sale), cost: yuan(cost), diff: yuan(diff), loss: diff < 0, warnings }
})

async function submit() {
  const spId = form.value.supplier_product_id
  const p = product.value
  const c = check.value
  if (!spId || !p || !c) {
    ElMessage.warning('请选择供应商、运营商和商品')
    return
  }
  const count = props.orders.length
  const lines = [
    `${count > 1 ? `${count} 笔订单都` : '这笔订单'}会提交给：${supplier.value!.supplier_name} · ${p.name}（面值 ${p.face_value} 元）`,
    `扣款${count > 1 ? '合计' : ''} ${c.sale} 元，成本${count > 1 ? '合计' : ''} ${c.cost} 元，差额 ${c.diff} 元`,
    ...c.warnings.map((w) => `⚠ ${w}`),
    '同一笔订单、不重复扣款，再失败会继续等待处理。确定提交吗？',
  ]
  try {
    await ElMessageBox.confirm(lines.join('\n'), '确认重新提交', {
      type: c.warnings.length ? 'warning' : 'info',
      confirmButtonText: '确定提交',
      customStyle: { whiteSpace: 'pre-line' },
    })
  } catch {
    return
  }
  visible.value = false
  emit('confirm', spId, form.value.remark.trim())
}
</script>

<template>
  <el-dialog v-model="visible" :title="fromDetail ? '重新提交' : `批量重新提交（${orders.length} 笔）`" width="660px">
    <el-alert type="info" :closable="false" show-icon class="warning">
      之前的提交都是供应商明确失败。可以选任意启用中的供应商商品（不限这个商品绑定的），同一笔订单、不重复扣款，再失败会继续等待处理。
    </el-alert>
    <el-form label-width="96px">
      <el-form-item label="订单">
        <span v-if="orders.length === 1">
          {{ orders[0].order_no }} · {{ labelOf(operatorLabels, orders[0].operator) }} · 面值 {{ orders[0].face_value }} 元 · 扣款 {{ orders[0].sale_price }} 元
        </span>
        <span v-else>{{ orders.length }} 笔，面值都是 {{ orders[0]?.face_value }} 元</span>
      </el-form-item>
      <el-form-item label="供应商" required>
        <el-select v-model="form.supplier_id" filterable placeholder="先选供应商" style="width: 100%">
          <el-option v-for="s in suppliers" :key="s.supplier_id" :label="s.supplier_name" :value="s.supplier_id" />
        </el-select>
      </el-form-item>
      <el-form-item label="运营商" required>
        <el-radio-group v-model="form.operator" :disabled="!supplier">
          <el-radio-button v-for="code in operators" :key="code" :value="code">{{ labelOf(operatorLabels, code) }}</el-radio-button>
        </el-radio-group>
        <span v-if="supplier && operators.length === 0" class="muted">这个供应商没有可用的商品</span>
      </el-form-item>
      <el-form-item label="商品" required>
        <el-select
          v-model="form.supplier_product_id"
          filterable
          :disabled="!supplier || !form.operator"
          :placeholder="!supplier ? '先选供应商' : form.operator ? '选择供应商商品' : '先选运营商'"
          style="width: 100%"
        >
          <el-option v-for="p in products" :key="p.supplier_product_id" :value="p.supplier_product_id" :label="`${p.name} · 面值 ${p.face_value} 元 · 成本 ${p.cost_price} 元`">
            <span>{{ p.name }}</span>
            <span class="option-meta" :class="{ loss: p.face_value !== orders[0]?.face_value }">面值 {{ p.face_value }} 元 · 成本 {{ p.cost_price }} 元</span>
          </el-option>
        </el-select>
      </el-form-item>
      <el-form-item v-if="check" label="金额">
        <div>
          扣款{{ orders.length > 1 ? '合计' : '' }} {{ check.sale }} 元 − 成本{{ orders.length > 1 ? '合计' : '' }} {{ check.cost }} 元 =
          差额 <b :class="check.loss ? 'loss' : 'gain'">{{ check.diff }}</b> 元
        </div>
      </el-form-item>
      <el-form-item v-if="check?.warnings.length" label="注意">
        <ul class="effects loss">
          <li v-for="w in check.warnings" :key="w">{{ w }}</li>
        </ul>
      </el-form-item>
      <el-form-item label="备注">
        <el-input v-model="form.remark" type="textarea" :rows="2" maxlength="200" placeholder="选填，如：上游补货了，换一家提交" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button type="primary" @click="submit">提交</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.warning {
  margin-bottom: 12px;
}

.effects {
  margin: 0;
  padding-left: 18px;
  line-height: 1.8;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.option-meta {
  float: right;
  margin-left: 16px;
  color: #909399;
  font-size: 12px;
}

.option-meta.loss {
  color: var(--el-color-danger);
}

.loss {
  color: #f56c6c;
}

.gain {
  color: #67c23a;
}
</style>
