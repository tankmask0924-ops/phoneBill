/**
 * 写剪贴板。和管理端一样：http 地址上没有 navigator.clipboard（或浏览器没给权限）时退回 execCommand。
 * 复制失败抛异常，调用方提示用户手动复制。
 */
export async function writeClipboard(text: string): Promise<void> {
  if (navigator.clipboard && window.isSecureContext) {
    try {
      await navigator.clipboard.writeText(text)
      return
    } catch {
      // 浏览器没给剪贴板权限：退回 execCommand
    }
  }
  const textarea = document.createElement('textarea')
  textarea.value = text
  textarea.style.position = 'fixed'
  textarea.style.opacity = '0'
  document.body.appendChild(textarea)
  textarea.select()
  const ok = document.execCommand('copy')
  document.body.removeChild(textarea)
  if (!ok) {
    throw new Error('copy failed')
  }
}
