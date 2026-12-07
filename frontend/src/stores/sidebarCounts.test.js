import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { approvalsApi } from '@/api/approval'
import { requestsApi } from '@/api/maintenance'
import { systemLogsApi } from '@/api/systemLogs'
import { useAuthStore } from '@/stores/auth'
import { useSidebarCountsStore } from './sidebarCounts.js'

vi.mock('@/api/approval', () => ({ approvalsApi: { pending: vi.fn() } }))
vi.mock('@/api/maintenance', () => ({ requestsApi: { list: vi.fn() } }))
vi.mock('@/api/systemLogs', () => ({ systemLogsApi: { summary: vi.fn() } }))
// plugins/axios.js (dipakai transitif oleh ketiga modul api/ di atas)
// mengimpor '@/router' murni untuk redirect saat 401 — router sungguhan
// memuat SEMUA halaman (termasuk komponen Vuetify yang auto-import CSS-nya
// sendiri), yang gagal di-resolve oleh Vitest (bukan pipeline Vite penuh).
// Di-mock supaya test murni ini tidak butuh seluruh pohon halaman.
vi.mock('@/router', () => ({
  default: { currentRoute: { value: { path: '/' } }, push: vi.fn() },
}))

function loginWithPermissions (permissions) {
  const auth = useAuthStore()
  auth.setSession('fake-token', { permissions, role: { name: 'tim_logistik' } })
}

describe('sidebarCounts store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  describe('refreshApprovalPending', () => {
    it('sets the count from the API when the user has approval.view', async () => {
      loginWithPermissions(['approval.view'])
      approvalsApi.pending.mockResolvedValue({ data: { data: [1, 2, 3] } })

      const store = useSidebarCountsStore()
      await store.refreshApprovalPending()

      expect(store.approvalPending).toBe(3)
    })

    it('does not call the API without approval.view permission', async () => {
      loginWithPermissions([])

      const store = useSidebarCountsStore()
      await store.refreshApprovalPending()

      expect(approvalsApi.pending).not.toHaveBeenCalled()
      expect(store.approvalPending).toBe(0)
    })

    it('leaves the count unchanged when the request fails', async () => {
      loginWithPermissions(['approval.view'])
      approvalsApi.pending.mockRejectedValue(new Error('network error'))

      const store = useSidebarCountsStore()
      await expect(store.refreshApprovalPending()).resolves.toBeUndefined()
      expect(store.approvalPending).toBe(0)
    })
  })

  describe('refreshRequestsSubmitted', () => {
    it('sets the count from meta.total when the user has request.view', async () => {
      loginWithPermissions(['request.view'])
      requestsApi.list.mockResolvedValue({ data: { meta: { total: 7 } } })

      const store = useSidebarCountsStore()
      await store.refreshRequestsSubmitted()

      expect(store.requestsSubmitted).toBe(7)
      expect(requestsApi.list).toHaveBeenCalledWith({ status: 'submitted', per_page: 1 })
    })

    it('does not call the API without request.view permission', async () => {
      loginWithPermissions([])

      const store = useSidebarCountsStore()
      await store.refreshRequestsSubmitted()

      expect(requestsApi.list).not.toHaveBeenCalled()
    })
  })

  describe('refreshSystemLogErrors', () => {
    it('sets the count from error_count_24h when the user has system-log.view', async () => {
      loginWithPermissions(['system-log.view'])
      systemLogsApi.summary.mockResolvedValue({ data: { error_count_24h: 5 } })

      const store = useSidebarCountsStore()
      await store.refreshSystemLogErrors()

      expect(store.systemLogErrors).toBe(5)
    })
  })

  describe('refreshAll', () => {
    it('triggers all three refreshes', () => {
      loginWithPermissions(['approval.view', 'request.view', 'system-log.view'])
      approvalsApi.pending.mockResolvedValue({ data: { data: [] } })
      requestsApi.list.mockResolvedValue({ data: { meta: { total: 0 } } })
      systemLogsApi.summary.mockResolvedValue({ data: { error_count_24h: 0 } })

      const store = useSidebarCountsStore()
      store.refreshAll()

      expect(approvalsApi.pending).toHaveBeenCalledOnce()
      expect(requestsApi.list).toHaveBeenCalledOnce()
      expect(systemLogsApi.summary).toHaveBeenCalledOnce()
    })
  })
})
