import type { Paged } from '@/utils/paged'
import { http } from './http'

type Query = Record<string, unknown>

/** 商户公告：App\Controller\Admin\AnnouncementController */
export interface Announcement {
  id: number
  title: string
  /** 纯文本，保留换行 */
  content: string
  /** all 全部商户（含以后新建的）/ selected 指定商户 */
  audience: 'all' | 'selected'
  merchant_ids: number[]
  merchant_names: string[]
  /** 发给了几个商户 */
  target_count: number
  /** 读过当前版本的账号数 */
  read_count: number
  status: 'published' | 'offline'
  version: number
  admin_name: string | null
  published_at: string | null
  created_at: string | null
  updated_at: string | null
}

export interface AnnouncementForm {
  title: string
  content: string
  audience: 'all' | 'selected'
  merchant_ids: number[]
  status?: 'published' | 'offline'
  /** 编辑时：已读的人再弹一次 */
  renotify?: boolean
}

export interface AnnouncementReads {
  version: number
  merchants: {
    merchant_id: number
    merchant_name: string
    read_count: number
    users: { id: number; username: string; real_name: string | null; status: string; read_at: string | null }[]
  }[]
}

export const announcementApi = {
  list: (params: Query) => http.get<Paged<Announcement>>('/admin/announcements', params),
  merchantOptions: () => http.get<{ id: number; name: string; status: string }[]>('/admin/announcements/merchant-options'),
  create: (data: AnnouncementForm) => http.post<Announcement>('/admin/announcements', data),
  update: (id: number, data: AnnouncementForm) => http.put<Announcement>(`/admin/announcements/${id}`, data),
  changeStatus: (id: number, status: string) => http.post<Announcement>(`/admin/announcements/${id}/status`, { status }),
  /** 软删除 */
  remove: (id: number) => http.delete<{ success: boolean }>(`/admin/announcements/${id}`),
  reads: (id: number) => http.get<AnnouncementReads>(`/admin/announcements/${id}/reads`),
}
