<script setup lang="ts">
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { computed, onMounted, reactive, ref } from 'vue'
import { type Announcement, announcementApi, type AnnouncementReads } from '@/api/announcement'
import { usePagedList } from '@/utils/paged'

/**
 * 商户中心 - 公告：发给全部商户（含以后新建的）或指定商户，商户后台登录后弹窗，每个账号读过就不再弹；
 * 编辑时勾「重新提醒」，已读的人会再弹一次。
 */
const list = usePagedList<Announcement, { keyword: string; status: string }>(announcementApi.list, { keyword: '', status: '' }, 20)
const { rows, total, page, perPage, loading, filters } = list

const merchants = ref<{ id: number; name: string; status: string }[]>([])

// ---- 新建 / 编辑 ----
const dialogVisible = ref(false)
const editing = ref<Announcement | null>(null)
const saving = ref(false)
const formRef = ref<FormInstance>()
const form = reactive({
  title: '',
  content: '',
  audience: 'all' as 'all' | 'selected',
  merchant_ids: [] as number[],
  publish: true,
  renotify: false,
})
const rules: FormRules = {
  title: [{ required: true, message: '请输入标题', trigger: 'blur' }],
  content: [{ required: true, message: '请输入内容', trigger: 'blur' }],
}

// 选商户：可以搜索、全选当前筛出来的、清空
const merchantKeyword = ref('')
const filteredMerchants = computed(() => {
  const k = merchantKeyword.value.trim().toLowerCase()
  return k === '' ? merchants.value : merchants.value.filter((m) => m.name.toLowerCase().includes(k) || String(m.id) === k)
})

function selectAllFiltered() {
  form.merchant_ids = [...new Set([...form.merchant_ids, ...filteredMerchants.value.map((m) => m.id)])]
}

function openCreate() {
  editing.value = null
  Object.assign(form, { title: '', content: '', audience: 'all', merchant_ids: [], publish: true, renotify: false })
  merchantKeyword.value = ''
  dialogVisible.value = true
}

function openEdit(row: Announcement) {
  editing.value = row
  Object.assign(form, { title: row.title, content: row.content, audience: row.audience, merchant_ids: [...row.merchant_ids], publish: row.status === 'published', renotify: false })
  merchantKeyword.value = ''
  dialogVisible.value = true
}

async function save() {
  if (!(await formRef.value?.validate().catch(() => false))) {
    return
  }
  if (form.audience === 'selected' && form.merchant_ids.length === 0) {
    ElMessage.error('请选择要发给哪些商户')
    return
  }
  const data = { title: form.title, content: form.content, audience: form.audience, merchant_ids: form.audience === 'selected' ? form.merchant_ids : [] }
  saving.value = true
  try {
    if (editing.value) {
      await announcementApi.update(editing.value.id, { ...data, renotify: form.renotify })
    } else {
      await announcementApi.create({ ...data, status: form.publish ? 'published' : 'offline' })
    }
    ElMessage.success('已保存')
    dialogVisible.value = false
    await list.load()
  } finally {
    saving.value = false
  }
}

async function toggleStatus(row: Announcement) {
  const next = row.status === 'published' ? 'offline' : 'published'
  try {
    await ElMessageBox.confirm(
      next === 'offline' ? `下线后商户看不到「${row.title}」，确定下线吗？` : `发布后商户登录会弹窗显示「${row.title}」，确定发布吗？`,
      next === 'offline' ? '下线' : '发布',
      { type: 'warning' },
    )
  } catch {
    return
  }
  await announcementApi.changeStatus(row.id, next)
  ElMessage.success(next === 'offline' ? '已下线' : '已发布')
  await list.load()
}

async function remove(row: Announcement) {
  try {
    await ElMessageBox.confirm(`删除后商户看不到这条公告，确定删除「${row.title}」吗？`, '删除', { type: 'warning' })
  } catch {
    return
  }
  await announcementApi.remove(row.id)
  ElMessage.success('已删除')
  await list.load()
}

// ---- 已读情况 ----
const readsVisible = ref(false)
const readsTarget = ref<Announcement | null>(null)
const reads = ref<AnnouncementReads | null>(null)
const readsLoading = ref(false)
const readsFilter = ref<'all' | 'unread'>('all')
const visibleReads = computed(() =>
  (reads.value?.merchants ?? []).filter((m) => readsFilter.value === 'all' || m.read_count < m.users.length || m.users.length === 0),
)

async function openReads(row: Announcement) {
  readsTarget.value = row
  reads.value = null
  readsFilter.value = 'all'
  readsVisible.value = true
  readsLoading.value = true
  try {
    reads.value = await announcementApi.reads(row.id)
  } finally {
    readsLoading.value = false
  }
}

onMounted(async () => {
  list.load()
  merchants.value = await announcementApi.merchantOptions()
})
</script>

<template>
  <el-card shadow="never">
    <div class="toolbar">
      <el-form inline @submit.prevent="list.search">
        <el-form-item>
          <el-input v-model="filters.keyword" placeholder="标题" clearable style="width: 200px" />
        </el-form-item>
        <el-form-item>
          <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 110px">
            <el-option label="已发布" value="published" />
            <el-option label="已下线" value="offline" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" native-type="submit">查询</el-button>
        </el-form-item>
      </el-form>
      <el-button type="primary" :icon="Plus" @click="openCreate">发布公告</el-button>
    </div>

    <el-table v-loading="loading" :data="rows" border empty-text="还没有公告">
      <el-table-column prop="id" label="ID" width="70" />
      <el-table-column label="标题" min-width="200">
        <template #default="{ row }">
          <el-tooltip placement="top-start" :show-after="300">
            <template #content><div class="preview">{{ row.content }}</div></template>
            <span>{{ row.title }}</span>
          </el-tooltip>
        </template>
      </el-table-column>
      <el-table-column label="发给" min-width="200">
        <template #default="{ row }">
          <span v-if="row.audience === 'all'">全部商户（{{ row.target_count }} 个）</span>
          <el-tooltip v-else placement="top" :content="row.merchant_names.join('、')">
            <span>{{ row.merchant_names.slice(0, 3).join('、') }}{{ row.merchant_names.length > 3 ? ` 等 ${row.merchant_names.length} 个` : '' }}</span>
          </el-tooltip>
        </template>
      </el-table-column>
      <el-table-column label="已读账号" width="100" align="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openReads(row as Announcement)">{{ row.read_count }}</el-button>
        </template>
      </el-table-column>
      <el-table-column label="状态" width="90">
        <template #default="{ row }">
          <el-tag :type="row.status === 'published' ? 'success' : 'info'" size="small">{{ row.status === 'published' ? '已发布' : '已下线' }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="发布时间" width="170">
        <template #default="{ row }">{{ row.published_at ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="发布人" width="110">
        <template #default="{ row }">{{ row.admin_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="操作" width="170" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openEdit(row as Announcement)">编辑</el-button>
          <el-button link :type="row.status === 'published' ? 'warning' : 'success'" @click="toggleStatus(row as Announcement)">
            {{ row.status === 'published' ? '下线' : '发布' }}
          </el-button>
          <el-button link type="danger" @click="remove(row as Announcement)">删除</el-button>
        </template>
      </el-table-column>
    </el-table>

    <el-pagination
      v-model:current-page="page"
      v-model:page-size="perPage"
      class="pagination"
      layout="total, sizes, prev, pager, next"
      :total="total"
      @current-change="list.load"
      @size-change="list.search"
    />
  </el-card>

  <el-dialog v-model="dialogVisible" :title="editing ? '编辑公告' : '发布公告'" width="760px" @closed="formRef?.clearValidate()">
    <el-form ref="formRef" :model="form" :rules="rules" label-width="80px">
      <el-form-item label="标题" prop="title">
        <el-input v-model="form.title" maxlength="100" show-word-limit />
      </el-form-item>
      <el-form-item label="内容" prop="content">
        <el-input v-model="form.content" type="textarea" :rows="8" maxlength="5000" show-word-limit placeholder="纯文本，换行会保留" />
      </el-form-item>
      <el-form-item label="发给">
        <el-radio-group v-model="form.audience">
          <el-radio value="all">全部商户（含以后新建的）</el-radio>
          <el-radio value="selected">指定商户</el-radio>
        </el-radio-group>
      </el-form-item>
      <el-form-item v-if="form.audience === 'selected'" label="商户">
        <div class="merchant-picker">
          <div class="picker-toolbar">
            <el-input v-model="merchantKeyword" placeholder="按名称 / ID 筛选" clearable size="small" style="width: 200px" />
            <el-button size="small" @click="selectAllFiltered">全选{{ merchantKeyword ? '筛出来的' : '' }}</el-button>
            <el-button size="small" @click="form.merchant_ids = []">清空</el-button>
            <span class="muted">已选 {{ form.merchant_ids.length }} 个</span>
          </div>
          <el-checkbox-group v-model="form.merchant_ids" class="merchant-list">
            <el-checkbox v-for="m in filteredMerchants" :key="m.id" :value="m.id">
              {{ m.name }}<span v-if="m.status !== 'active'" class="muted">（已停用）</span>
            </el-checkbox>
          </el-checkbox-group>
        </div>
      </el-form-item>
      <el-form-item v-if="!editing" label="立即发布">
        <el-switch v-model="form.publish" />
        <span class="muted tip">关掉就先存着，之后在列表里点「发布」</span>
      </el-form-item>
      <el-form-item v-else label="重新提醒">
        <el-checkbox v-model="form.renotify">已经读过的账号再弹一次（改了重要内容时勾上）</el-checkbox>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="readsVisible" :title="`已读情况 - ${readsTarget?.title ?? ''}`" width="720px">
    <div v-loading="readsLoading">
      <div class="picker-toolbar">
        <el-radio-group v-model="readsFilter" size="small">
          <el-radio-button value="all">全部商户</el-radio-button>
          <el-radio-button value="unread">有人没读的</el-radio-button>
        </el-radio-group>
        <span class="muted">按商户后台账号算，读的是当前版本；重新提醒后要重新读</span>
      </div>
      <el-table :data="visibleReads" border size="small" max-height="460" empty-text="没有数据">
        <el-table-column prop="merchant_name" label="商户" min-width="140" />
        <el-table-column label="已读 / 账号" width="100" align="center">
          <template #default="{ row }">{{ row.read_count }} / {{ row.users.length }}</template>
        </el-table-column>
        <el-table-column label="账号" min-width="300">
          <template #default="{ row }">
            <span v-if="row.users.length === 0" class="muted">还没有后台账号</span>
            <div v-for="u in row.users" :key="u.id">
              {{ u.username }}<span v-if="u.real_name" class="muted">（{{ u.real_name }}）</span>：
              <span v-if="u.read_at" class="read">{{ u.read_at }} 已读</span>
              <span v-else class="unread">未读</span>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </div>
  </el-dialog>
</template>

<style scoped>
.toolbar {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.tip {
  margin-left: 8px;
}

.preview {
  max-width: 420px;
  white-space: pre-wrap;
}

.merchant-picker {
  width: 100%;
}

.picker-toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}

.merchant-list {
  max-height: 220px;
  overflow-y: auto;
  border: 1px solid #ebeef5;
  border-radius: 4px;
  padding: 4px 12px;
}

.merchant-list .el-checkbox {
  width: 200px;
}

.read {
  color: #67c23a;
}

.unread {
  color: #e6a23c;
}
</style>
