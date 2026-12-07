import api from '@/plugins/axios'

// Fleet Monitoring — posisi live driver, proxy dari OSPOD (repo terpisah)
// lewat App\Modules\FleetMonitoring di backend TMS.
export const fleetMonitoringApi = {
  positions: () => api.get('/fleet-monitoring/positions'),
  activeRisks: () => api.get('/fleet-monitoring/active-risks'),
}
