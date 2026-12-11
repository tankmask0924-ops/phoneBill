<script setup lang="ts">
import type { NotifyResult, Order } from '@/api/order'
import { ElMessage } from 'element-plus'
import { computed, ref, watch } from 'vue'

/** 手动回调：选成功 / 失败、写备注；单笔从详情进，批量从列表勾选进。确认后交给页面去调接口 */
const props = defineProps<{ orders: Pick<Order, 'status' | 'after_sale_refund'>[]; fromDetail: boolean }>()
const emit = defineEmits<{ confirm: [result: NotifyResult, remark: string] }>()
const visible = defineModel<boolean>({ required: true })

const form = ref<{ result: NotifyResult | undefined; remark: string }>({ result: undefined, remark: '' })

watch(visible, (open) => {
  if (open) {
    form.value = { result: undefined, remark: '' }
  }
})

/** 按选的结果，告诉管理员这些订单会怎么变 */
const effects = computed(() => {
  const result = form.value.result
  if (!result) {
    return []
  }
  const count = (statuses: string[]) => props.orders.filter((o) => statuses.includes(o.status)).length
  const unfinished = count(['pending', 'processing', 'abnormal', 'timeout', 'held'])
  const lines: string[] = []
  if (result === 'success') {
    if (unfinished) lines.push(`${unfinished} 笔没出结果的改为成功（按最后一次提交的供应商和成本记账），不动余额`)
    if (count(['failed'])) lines.push(`${count(['failed'])} 笔失败（已退款）的改为成功，重新扣商户的款，余额不够的会处理不了`)
  } else {
    if (unfinished) lines.push(`${unfinished} 笔没出结果的改为失败，退款给商户`)
    if (count(['success'])) lines.push(`${count(['success'])} 笔成功的改为失败（冲正），退款给商户，需要冲正权限`)
  }
  const same = count([result])
  const refunded = props.orders.filter((o) => Number(o.after_sale_refund) > 0).length
  if (refunded) lines.push(`${refunded} 笔有过售后退款，只退 / 只扣剩下的部分，不会重复退款`)
  if (same) lines.push(`${same} 笔已经是${result === 'success' ? '成功' : '失败'}，只推送，不动余额`)
  lines.push('推送给商户后没收到 success 会按间隔重试；之后上游再来的结果只记录，不会再改订单和推给商户')
  return lines
})

function submit() {
  const { result, remark } = form.value
  if (!result || !remark.trim()) {
    ElMessage.warning('请选择回调成功还是失败，并填写备注')
    return
  }
  visible.value = false
  emit('confirm', result, remark.trim())
}
</script>

<template>
  <el-dialog v-model="visible" :title="fromDetail ? '手动回调' : `批量手动回调（${orders.length} 笔）`" width="620px">
    <el-alert type="warning" :closable="false" show-icon class="warning">
      订单会按你选的结果改，再推送给商户。<b>请先到上游核实充值结果</b>，选错会造成资损。
    </el-alert>
    <el-form label-width="96px">
      <el-form-item label="回调结果" required>
        <el-radio-group v-model="form.result">
          <el-radio-button value="success">成功</el-radio-button>
          <el-radio-button value="failed">失败（退款）</el-radio-button>
        </el-radio-group>
      </el-form-item>
      <el-form-item v-if="effects.length" label="会发生什么">
        <ul class="effects">
          <li v-for="line in effects" :key="line">{{ line }}</li>
        </ul>
      </el-form-item>
      <el-form-item label="备注" required>
        <el-input v-model="form.remark" type="textarea" :rows="2" maxlength="200" placeholder="必填，如：上游后台确认已到账" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button type="primary" @click="submit">确认回调</el-button>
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
</style>
