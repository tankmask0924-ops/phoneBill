<script setup lang="ts">
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { computed, onMounted, reactive, ref } from 'vue'
import { type AfterSaleCategory, type AfterSaleCategoryForm, afterSaleCategoryApi } from '@/api/afterSale'
import StatusTag from '@/components/StatusTag.vue'
import { usePermissionStore } from '@/stores/permission'
import { supplierStatusLabels } from '@/utils/labels'

const permission = usePermissionStore()
const canManage = computed(() => permission.can('after_sale.category'))

const rows = ref<AfterSaleCategory[]>([])
const loading = ref(false)
const dialogVisible = ref(false)
const editing = ref<AfterSaleCategory | null>(null)
const saving = ref(false)
const formRef = ref<FormInstance>()
const form = reactive<AfterSaleCategoryForm>({ name: '', tip: '', sort: 0, status: 'active' })

const rules: FormRules = {
  name: [{ required: true, message: '请输入分类名称', trigger: 'blur' }],
}

async function load() {
  loading.value = true
  try {
    rows.value = await afterSaleCategoryApi.list()
  } finally {
    loading.value = false
  }
}

function open(row: AfterSaleCategory | null) {
  editing.value = row
  Object.assign(form, { name: row?.name ?? '', tip: row?.tip ?? '', sort: row?.sort ?? 0, status: row?.status ?? 'active' })
  dialogVisible.value = true
}

async function save() {
  if (!(await formRef.value?.validate().catch(() => false))) {
    return
  }
  saving.value = true
  try {
    if (editing.value) {
      await afterSaleCategoryApi.update(editing.value.id, { ...form })
    } else {
      await afterSaleCategoryApi.create({ ...form })
    }
    ElMessage.success('已保存')
    dialogVisible.value = false
    await load()
  } finally {
    saving.value = false
  }
}

async function remove(row: AfterSaleCategory) {
  try {
    await ElMessageBox.confirm(`确定删除分类「${row.name}」吗？已有的售后单不受影响。`, '删除', { type: 'warning' })
  } catch {
    return
  }
  await afterSaleCategoryApi.remove(row.id)
  ElMessage.success('已删除')
  await load()
}

onMounted(async () => {
  await permission.load()
  load()
})
</script>

<template>
  <el-card shadow="never">
    <div class="toolbar">
      <span class="tip">商户发起售后时从启用的分类里选一个；一个启用的都没有时商户不能发起售后</span>
      <el-button v-if="canManage" type="primary" :icon="Plus" @click="open(null)">新建分类</el-button>
    </div>

    <el-table v-loading="loading" :data="rows" border empty-text="还没有售后分类">
      <el-table-column prop="id" label="ID" width="70" />
      <el-table-column prop="name" label="名称" min-width="140" />
      <el-table-column label="提示语" min-width="260">
        <template #default="{ row }"><span class="pre">{{ row.tip ?? '-' }}</span></template>
      </el-table-column>
      <el-table-column prop="sort" label="排序" width="80" align="right" />
      <el-table-column label="状态" width="90">
        <template #default="{ row }"><StatusTag :map="supplierStatusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column v-if="canManage" label="操作" width="130" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="open(row as AfterSaleCategory)">编辑</el-button>
          <el-button link type="danger" @click="remove(row as AfterSaleCategory)">删除</el-button>
        </template>
      </el-table-column>
    </el-table>
  </el-card>

  <el-dialog v-model="dialogVisible" :title="editing ? '编辑分类' : '新建分类'" width="520px" @closed="formRef?.clearValidate()">
    <el-form ref="formRef" :model="form" :rules="rules" label-width="80px">
      <el-form-item label="名称" prop="name">
        <el-input v-model.trim="form.name" maxlength="32" placeholder="如：未到账、到账号码不对" />
      </el-form-item>
      <el-form-item label="提示语">
        <el-input v-model="form.tip" type="textarea" :rows="3" maxlength="255" show-word-limit placeholder="选填，商户选了这个分类时显示，如：请上传运营商余额截图" />
      </el-form-item>
      <el-form-item label="排序">
        <el-input-number v-model="form.sort" :min="0" :max="9999" :step="1" step-strictly controls-position="right" />
        <span class="tip inline">小的排前面</span>
      </el-form-item>
      <el-form-item label="状态">
        <el-radio-group v-model="form.status">
          <el-radio value="active">启用</el-radio>
          <el-radio value="disabled">停用</el-radio>
        </el-radio-group>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.toolbar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 16px;
}

.tip {
  color: #909399;
  font-size: 12px;
}

.tip.inline {
  margin-left: 12px;
}

.pre {
  white-space: pre-wrap;
}
</style>
