<script setup lang="ts">
import { Plus } from '@element-plus/icons-vue'
import { ElMessage, type UploadRequestOptions, type UploadUserFile } from 'element-plus'
import { ref } from 'vue'
import { afterSaleApi } from '@/api/portal'

/** 售后传图：发起和回复共用。选完自动上传，提交前调 collect() 取 key */
const MAX = 5
/** 已上传的图片，response 里是后端返回的 key */
const fileList = ref<UploadUserFile[]>([])
const uploading = ref(0)

async function upload(options: UploadRequestOptions) {
  uploading.value++
  try {
    return (await afterSaleApi.uploadImage(options.file)).key
  } finally {
    uploading.value--
  }
}

function beforeUpload(file: File): boolean {
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
    ElMessage.warning('只支持 JPG、PNG、WebP 图片')
    return false
  }
  if (file.size > 5 * 1024 * 1024) {
    ElMessage.warning('图片不能超过 5MB')
    return false
  }
  return true
}

function onExceed() {
  ElMessage.warning(`最多上传 ${MAX} 张`)
}

/** 图片 key；还在上传时提示并返回 null */
function collect(): string[] | null {
  if (uploading.value > 0) {
    ElMessage.warning('图片还在上传，请稍等')
    return null
  }
  return fileList.value.filter((f) => f.status === 'success' && typeof f.response === 'string').map((f) => f.response as string)
}

function clear() {
  fileList.value = []
}

defineExpose({ collect, clear })
</script>

<template>
  <div>
    <el-upload
      v-model:file-list="fileList"
      list-type="picture-card"
      accept="image/jpeg,image/png,image/webp"
      multiple
      class="images"
      :limit="MAX"
      :http-request="upload"
      :before-upload="beforeUpload"
      :on-exceed="onExceed"
    >
      <el-icon><Plus /></el-icon>
    </el-upload>
    <div class="tip">选填，最多 {{ MAX }} 张，每张不超过 5MB</div>
  </div>
</template>

<style scoped>
.images :deep(.el-upload--picture-card) {
  --el-upload-picture-card-size: 72px;
}

.images :deep(.el-upload-list--picture-card) {
  --el-upload-list-picture-card-size: 72px;
}

.tip {
  color: #909399;
  font-size: 12px;
  line-height: 20px;
}
</style>
