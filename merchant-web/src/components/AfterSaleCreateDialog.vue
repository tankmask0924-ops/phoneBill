<script setup lang="ts">
import { ElMessage } from 'element-plus'
import { computed, reactive, ref, watch } from 'vue'
import { afterSaleApi, type Order } from '@/api/portal'
import AfterSaleImages from './AfterSaleImages.vue'

/** 对一笔成功的订单发起售后；能不能发起由服务端判断（期限、状态等） */
const visible = defineModel<boolean>({ required: true })
const props = defineProps<{ order: Order | null }>()
/** 提交成功，或者这笔订单已经有未关闭的售后单：打开它 */
const emit = defineEmits<{ opened: [id: number] }>()

const categories = ref<{ id: number; name: string; tip: string | null }[] | null>(null)
const form = reactive({ category_id: undefined as number | undefined, content: '' })
const images = ref<InstanceType<typeof AfterSaleImages>>()
const saving = ref(false)
const category = computed(() => categories.value?.find((c) => c.id === form.category_id))

watch(visible, async (show) => {
  if (!show) {
    return
  }
  Object.assign(form, { category_id: undefined, content: '' })
  images.value?.clear()
  categories.value = null
  categories.value = await afterSaleApi.categories()
})

async function save() {
  const keys = images.value?.collect()
  if (!props.order || !keys) {
    return
  }
  if (!form.category_id) {
    ElMessage.warning('请选择售后分类')
    return
  }
  if (!form.content.trim()) {
    ElMessage.warning('请填写问题描述')
    return
  }
  saving.value = true
  try {
    const result = await afterSaleApi.create({ order_id: props.order.id, category_id: form.category_id, content: form.content, images: keys })
    if (result.created) {
      ElMessage.success('已提交，平台处理后会在这里回复你')
    } else {
      ElMessage.warning('这笔订单已经有处理中的售后单，请在里面补充')
    }
    visible.value = false
    emit('opened', result.id)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <el-dialog v-model="visible" title="发起售后" width="600px" :close-on-click-modal="false">
    <el-alert v-if="categories?.length === 0" type="warning" :closable="false" show-icon class="block" title="平台暂未开放售后，请联系平台" />
    <el-form v-if="order" label-width="88px" @submit.prevent>
      <el-form-item label="订单">
        <div class="order">
          <div>{{ order.mobile }} · {{ order.product_name }}（{{ order.face_value }} 元）</div>
          <div class="tip">{{ order.order_no }}，完成于 {{ order.finished_at ?? '-' }}</div>
        </div>
      </el-form-item>
      <el-form-item label="售后分类" required>
        <el-select v-model="form.category_id" placeholder="请选择问题类型" :loading="categories === null" style="width: 100%">
          <el-option v-for="c in categories ?? []" :key="c.id" :label="c.name" :value="c.id" />
        </el-select>
        <div v-if="category?.tip" class="tip pre">{{ category.tip }}</div>
      </el-form-item>
      <el-form-item label="问题描述" required>
        <el-input v-model="form.content" type="textarea" :rows="4" maxlength="1000" show-word-limit placeholder="说明具体情况，方便平台核实" />
      </el-form-item>
      <el-form-item label="图片">
        <AfterSaleImages ref="images" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button type="primary" :loading="saving" :disabled="!categories?.length" @click="save">提交</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.block {
  margin-bottom: 16px;
}

.order {
  line-height: 22px;
}

.tip {
  color: #909399;
  font-size: 12px;
  line-height: 20px;
}

.pre {
  white-space: pre-wrap;
}
</style>
