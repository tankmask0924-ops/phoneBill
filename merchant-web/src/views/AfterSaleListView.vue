<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { type AfterSale, type AfterSaleStatusCounts, afterSaleApi } from '@/api/portal'
import AfterSaleDetailDialog from '@/components/AfterSaleDetailDialog.vue'
import StatusTag from '@/components/StatusTag.vue'
import { formatDuration } from '@/utils/date'
import { afterSaleStatusLabels, toOptions } from '@/utils/labels'
import { usePagedList } from '@/utils/paged'

type Filters = {
  keyword: string
  mobile: string
  category_id: number | ''
  status: string
  unread: 1 | ''
  dates: [string, string] | null
}

const counts = ref<AfterSaleStatusCounts | null>(null)
const statusTabs = [{ value: '', label: '全部' }, ...toOptions(afterSaleStatusLabels)]

/** 默认全部状态、不限日期 */
const list = usePagedList<AfterSale, Filters>(
  (params) => {
    const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] }
    return afterSaleApi.list(dates ? { ...rest, created_from: dates[0], created_to: dates[1] } : rest).then((result) => {
      counts.value = result.status_counts
      return result
    })
  },
  { keyword: '', mobile: '', category_id: '', status: '', unread: '', dates: null },
  20,
)
const { rows, total, page, perPage, loading, filters } = list

const categories = ref<{ id: number; name: string }[]>([])
const detailVisible = ref(false)
const detailId = ref<number | null>(null)

function openDetail(row: AfterSale) {
  detailId.value = row.id
  detailVisible.value = true
}

onMounted(async () => {
  list.load()
  categories.value = await afterSaleApi.categories()
})
</script>

<template>
  <el-card shadow="never">
    <el-form inline @submit.prevent="list.search">
      <el-form-item>
        <el-input v-model.trim="filters.keyword" placeholder="平台 / 商户订单号、售后单号" clearable style="width: 220px" />
      </el-form-item>
      <el-form-item>
        <el-input v-model.trim="filters.mobile" placeholder="手机号" clearable style="width: 140px" />
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.category_id" placeholder="全部分类" clearable style="width: 150px">
          <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="c.id" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          start-placeholder="发起日期"
          end-placeholder="结束日期"
          style="width: 250px"
        />
      </el-form-item>
      <el-form-item>
        <el-checkbox v-model="filters.unread" :true-value="1" false-value="" @change="list.search">只看未读</el-checkbox>
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
      </el-form-item>
    </el-form>

    <el-radio-group v-model="filters.status" class="tabs" @change="list.search">
      <el-radio-button v-for="o in statusTabs" :key="o.value" :value="o.value">{{ o.label }}（{{ counts?.[(o.value || 'all') as keyof AfterSaleStatusCounts] ?? 0 }}）</el-radio-button>
    </el-radio-group>

    <el-table v-loading="loading" :data="rows" border empty-text="没有售后单，可以在订单记录里对充值成功的订单发起售后">
      <el-table-column label="售后单" width="110">
        <template #default="{ row }">
          #{{ row.id }}
          <span v-if="row.unread" class="dot" title="平台有新消息" />
        </template>
      </el-table-column>
      <el-table-column prop="category_name" label="售后分类" min-width="130" />
      <el-table-column label="订单" min-width="220">
        <template #default="{ row }">
          <div>{{ row.order_no }}</div>
          <div class="muted">{{ row.merchant_order_no }}</div>
        </template>
      </el-table-column>
      <el-table-column label="号码 / 商品" min-width="180">
        <template #default="{ row }">
          <div>{{ row.mobile }}</div>
          <div class="muted">{{ row.product_name }}（{{ row.face_value }} 元）</div>
        </template>
      </el-table-column>
      <el-table-column label="状态" width="120">
        <template #default="{ row }"><StatusTag :map="afterSaleStatusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column label="售后耗时" width="150" align="right">
        <template #default="{ row }">
          {{ formatDuration(row.duration) }}
          <div v-if="row.status !== 'closed'" class="muted">进行中</div>
        </template>
      </el-table-column>
      <el-table-column prop="last_message_at" label="最近消息" width="170" />
      <el-table-column prop="created_at" label="发起时间" width="170" />
      <el-table-column label="操作" width="90" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openDetail(row as AfterSale)">{{ row.status === 'closed' ? '查看' : '沟通' }}</el-button>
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

  <AfterSaleDetailDialog :id="detailId" v-model="detailVisible" @changed="list.load" />
</template>

<style scoped>
.tabs {
  margin-bottom: 16px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  margin-left: 4px;
  background: #f56c6c;
  border-radius: 50%;
}
</style>
