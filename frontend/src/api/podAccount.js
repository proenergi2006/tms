import api from '@/plugins/axios'

// Akun login OSPOD (pod_drivers) — proxy OSPOD (repo terpisah, lihat
// App\Modules\PodAccount di backend). TERPISAH dari driversApi (masterData.js
// — itu data master Driver TMS sendiri: lisensi/cabang/armada). Ini
// kredensial LOGIN aplikasi driver (No. Telepon + PIN).
export const podAccountApi = {
  list: () => api.get('/pod-accounts'),
  provision: data => api.post('/pod-accounts', data),
  update: (id, data) => api.patch(`/pod-accounts/${id}`, data),
  resetPin: (id, pin) => api.post(`/pod-accounts/${id}/reset-pin`, { pin }),
  unlock: id => api.post(`/pod-accounts/${id}/unlock`),
  behaviorSummary: (id, params) => api.get(`/pod-accounts/${id}/behavior-summary`, { params }),
  fleetBehaviorSummary: params => api.get('/pod-accounts/behavior-summary', { params }),
}
