import api from '@/plugins/axios'

// Penilaian Driver — skor per trip/driver dari data POD PWA (via OSPOD) dan,
// nanti, perangkat telematika. Backend: App\Modules\DriverScoring.
export const driverScoringApi = {
  ranking: params => api.get('/driver-scoring/ranking', { params }),
  driver: (syopDriverId, params) => api.get(`/driver-scoring/drivers/${syopDriverId}`, { params }),
  events: params => api.get('/driver-scoring/events', { params }),
  appeals: params => api.get('/driver-scoring/appeals', { params }),
  decideAppeal: (id, body) => api.post(`/driver-scoring/appeals/${id}/decide`, body),
  bulkReview: body => api.post('/driver-scoring/events/bulk-review', body),
  review: (id, body) => api.patch(`/driver-scoring/events/${id}/review`, body),
  config: () => api.get('/driver-scoring/config'),
  updateConfig: body => api.put('/driver-scoring/config', body),
  sync: (days = 14) => api.post('/driver-scoring/sync', { days }),
  finalize: (period, force = false) => api.post(`/driver-scoring/periods/${period}/finalize`, { force }),
}
