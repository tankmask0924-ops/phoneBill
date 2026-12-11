<script setup lang="ts">
import type { ResupplyOption } from '@/api/order'
import { ElMessage } from 'element-plus'
import { ref, watch } from 'vue'

/** 手动补单（异常、超时订单）：选一个供应商商品、写备注，确认后交给页面去调接口 */
const props = defineProps<{ options: ResupplyOption[] }>()
const emit = defineEmits<{ confirm: [supplierProductId: number, remark: string] }>()
const visible = defineModel<boolean>({ required: true })

const form = ref<{ supplier_product_id: number | undefined; remark: string }>({ supplier_product_id: undefined, remark: '' })

watch(visible, (open) => {
  if (open) {
    // 默认选还没试过的第一个，都试过就选第一个
    const first = props.options.find((o) => !o.tried) ?? props.options[0]
    form.value = { supplier_product_id: first?.supplier_product_id, remark: '' }
  }
})

function submit() {
  const { supplier_product_id: spId, remark } = form.value
  if (!spId || !remark.trim()) {
    ElMessage.warning('请选择供应商商品并填写备注')
    return
  }
  visible.value = false
  emit('confirm', spId, remark.trim())
}
</script>

<template>
  <el-dialog v-model="visible" title="手动补单" width="620px">
    <el-alert type="warning" :closable="false" show-icon class="warning">
      补单会把这笔订单（同一个订单号、不重复扣款）重新提交给下面选的供应商商品。
      <b>请先到上游后台确认原来的提交确实没有充上</b>，否则会重复充值。原来还在处理中的提交会记为「人工确认上游未成功」。
    </el-alert>
    <el-form label-width="96px">
      <el-form-item label="供应商商品">
        <el-select v-model="form.supplier_product_id" style="width: 100%">
          <el-option
            v-for="o in options"
            :key="o.supplier_product_id"
            :value="o.supplier_product_id"
            :label="`${o.supplier_name} · ${o.supplier_product_name} · 成本 ${o.cost_price}${o.tried ? '（这笔订单提交过）' : ''}`"
          />
        </el-select>
      </el-form-item>
      <el-form-item label="备注" required>
        <el-input v-model="form.remark" type="textarea" :rows="2" maxlength="200" placeholder="必填，如：已在上游后台确认没有这笔单" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button type="primary" @click="submit">确认补单</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.warning {
  margin-bottom: 12px;
}
</style>
