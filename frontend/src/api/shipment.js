import api from '@/plugins/axios'

// Pengiriman — daftar & detail shipment (foto bukti/tanda tangan), proxy
// dari OSPOD (repo terpisah) lewat App\Modules\Shipment di backend TMS.
export const shipmentApi = {
  list: params => api.get('/shipments', { params }),
  detail: idDsd => api.get(`/shipments/${idDsd}`),
  // Foto/tanda tangan untuk PDF: lewat backend TMS karena storage OSPOD tidak mengirim header CORS.
  media: (idDsd, path) => api.get(`/shipments/${idDsd}/media`, { params: { path }, responseType: 'blob' }),
  auditLog: idDsd => api.get(`/shipments/${idDsd}/audit-log`),
  // responseType: 'blob' karena responsnya file .xlsx/.csv biner, bukan JSON
  // — lihat ShipmentController::export (TMS backend), yang mengambil SELURUH
  // halaman OSPOD yang cocok dengan filter (bukan cuma satu halaman layar).
  export: params => api.get('/shipments/export', { params, responseType: 'blob' }),
}

// Rekap losses/susut BBM per driver — lihat FuelLossReportController (TMS
// backend), agregasi murni dari shipment 'selesai' yang sudah ada.
export const fuelLossReportApi = {
  index: params => api.get('/reports/fuel-losses', { params }),
  export: params => api.get('/reports/fuel-losses/export', { params, responseType: 'blob' }),
}

// Rekap keterlambatan loading/tiba per driver — lihat SlaReportController
// (TMS backend), agregasi murni dari field sla per shipment 'selesai' yang
// sudah ada (ShipmentResource::sla).
export const slaReportApi = {
  index: params => api.get('/reports/sla', { params }),
  export: params => api.get('/reports/sla/export', { params, responseType: 'blob' }),
}
