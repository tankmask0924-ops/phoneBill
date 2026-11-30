<script setup lang="ts">
import { onMounted } from 'vue'
import { type Announcement, announcementApi } from '@/api/portal'
import { usePagedList } from '@/utils/paged'

/** 平台发的公告，新的在前；没读过的点开就记为已读 */
const list = usePagedList<Announcement & { read: boolean }, Record<string, never>>(announcementApi.list, {}, 20)
const { rows, total, page, perPage, loading } = list

/** 展开一条没读过的就记为已读（el-table 的 expand-change 第二个参数是展开着的行） */
function onExpand(row: Announcement & { read: boolean }, expandedRows: unknown) {
  const opened = Array.isArray(expandedRows) ? expandedRows.some((r) => r.id === row.id) : expandedRows === true
  if (!row.read && opened) {
    row.read = true
    announcementApi.markRead(row.id).catch(() => (row.read = false))
  }
}

onMounted(list.load)
</script>

<template>
  <el-card shadow="never">
    <el-table
      v-loading="loading"
      :data="rows"
      row-key="id"
      border
      empty-text="还没有公告"
      @expand-change="onExpand"
    >
      <el-table-column type="expand">
        <template #default="{ row }">
          <div class="content">{{ row.content }}</div>
        </template>
      </el-table-column>
      <el-table-column label="标题" min-width="240">
        <template #default="{ row }">
          <el-badge v-if="!row.read" is-dot class="dot" />
          <span :class="{ unread: !row.read }">{{ row.title }}</span>
        </template>
      </el-table-column>
      <el-table-column label="发布时间" width="180">
        <template #default="{ row }">{{ row.published_at ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="状态" width="90">
        <template #default="{ row }">
          <el-tag :type="row.read ? 'info' : 'warning'" size="small">{{ row.read ? '已读' : '未读' }}</el-tag>
        </template>
      </el-table-column>
    </el-table>
    <el-pagination
      v-model:current-page="page"
      v-model:page-size="perPage"
      class="pagination"
      layout="total, prev, pager, next"
      :total="total"
      @current-change="list.load"
    />
  </el-card>
</template>

<style scoped>
.content {
  white-space: pre-wrap;
  word-break: break-word;
  line-height: 1.7;
  padding: 8px 48px;
}

.unread {
  font-weight: 600;
}

.dot {
  margin-right: 6px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}
</style>
