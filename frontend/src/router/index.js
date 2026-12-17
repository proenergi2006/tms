/**
 * router/index.js
 *
 * Manual routes for ./src/pages/*.vue
 */

// Composables
import { createRouter, createWebHistory } from 'vue-router'
import DefaultLayout from '@/layouts/DefaultLayout.vue'
import ApiDocs from '@/pages/api-docs/ApiDocs.vue'
import ApprovalStepsList from '@/pages/approval-steps/ApprovalStepsList.vue'
import ApprovalsQueue from '@/pages/approvals/ApprovalsQueue.vue'
import AssetsList from '@/pages/assets/AssetsList.vue'
import AuditLogsList from '@/pages/audit-logs/AuditLogsList.vue'
import LogisticsDashboard from '@/pages/dashboards/LogisticsDashboard.vue'
import MonitoringSettings from '@/pages/dashboards/MonitoringSettings.vue'
import DriverScoreProfile from '@/pages/driver-scoring/DriverScoreProfile.vue'
import DriverScoring from '@/pages/driver-scoring/DriverScoring.vue'
import FleetMonitoring from '@/pages/fleet-monitoring/FleetMonitoring.vue'
import FleetDetail from '@/pages/fleets/FleetDetail.vue'
import FleetsList from '@/pages/fleets/FleetsList.vue'
import Index from '@/pages/index.vue'
import IntegrationChecklist from '@/pages/integration-checklist/IntegrationChecklist.vue'
import Login from '@/pages/login.vue'
import MasterDataHub from '@/pages/master-data/MasterDataHub.vue'
import McEasyNotifications from '@/pages/mceasy-notifications/McEasyNotifications.vue'
import NotificationsList from '@/pages/notifications/NotificationsList.vue'
import PodAccounts from '@/pages/pod-accounts/PodAccounts.vue'
import RbacManagement from '@/pages/rbac/RbacManagement.vue'
import FleetProfitabilityReport from '@/pages/reports/FleetProfitabilityReport.vue'
import FuelLossReport from '@/pages/reports/FuelLossReport.vue'
import ManagementOverview from '@/pages/reports/ManagementOverview.vue'
import SlaReport from '@/pages/reports/SlaReport.vue'
import RequestForm from '@/pages/requests/RequestForm.vue'
import RequestsList from '@/pages/requests/RequestsList.vue'
import ShareView from '@/pages/share/ShareView.vue'
import ShipmentDetail from '@/pages/shipments/ShipmentDetail.vue'
import ShipmentsList from '@/pages/shipments/ShipmentsList.vue'
import Sso from '@/pages/Sso.vue'
import SystemLogsList from '@/pages/system-logs/SystemLogsList.vue'
import TripHistory from '@/pages/trip-history/TripHistory.vue'
import UsersManagement from '@/pages/users/UsersManagement.vue'
import VehicleMedia from '@/pages/vehicle-media/VehicleMedia.vue'
import VehicleReports from '@/pages/vehicle-reports/VehicleReports.vue'
import VideoHistory from '@/pages/video-history/VideoHistory.vue'
import WorkOrderDetail from '@/pages/work-orders/WorkOrderDetail.vue'
import WorkOrderPrint from '@/pages/work-orders/WorkOrderPrint.vue'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/login',
      component: Login,
      meta: { requiresAuth: false },
    },
    {
      // Dituju dari link SSO SYOP (?token=...) — lihat Sso.vue.
      path: '/sso',
      component: Sso,
      meta: { requiresAuth: false },
    },
    {
      // Standalone (bukan child DefaultLayout) supaya tidak ada
      // sidebar/topbar yang ikut tercetak — lihat WorkOrderPrint.vue.
      path: '/work-orders/:id/print',
      component: WorkOrderPrint,
      props: true,
      meta: { requiresAuth: true },
    },
    {
      // Tautan berbagi Control Tower untuk management: publik (token + PIN), tanpa layout aplikasi.
      path: '/share/:token',
      component: ShareView,
      meta: { requiresAuth: false },
    },
    {
      path: '/',
      component: DefaultLayout,
      meta: { requiresAuth: true },
      children: [
        { path: '', component: Index },
        { path: 'requests', component: RequestsList },
        { path: 'requests/new', component: RequestForm },
        { path: 'requests/:id/edit', component: RequestForm, props: true },
        { path: 'requests/:id/resubmit', component: RequestForm, props: true },
        { path: 'work-orders/:id', component: WorkOrderDetail, props: true },
        { path: 'approvals', component: ApprovalsQueue },
        { path: 'fleets', component: FleetsList },
        { path: 'fleets/:id', component: FleetDetail, props: true },
        { path: 'fleet-monitoring', component: FleetMonitoring },
        { path: 'dashboards', component: LogisticsDashboard },
        { path: 'monitoring-settings', component: MonitoringSettings },
        { path: 'driver-scoring', component: DriverScoring },
        { path: 'driver-scoring/:syopDriverId', component: DriverScoreProfile, props: true },
        { path: 'shipments', component: ShipmentsList },
        { path: 'video-history', component: VideoHistory },
        { path: 'vehicle-media', component: VehicleMedia },
        { path: 'mceasy-notifications', component: McEasyNotifications },
        { path: 'vehicle-reports', component: VehicleReports },
        { path: 'trip-history', component: TripHistory },
        { path: 'shipments/:id', component: ShipmentDetail, props: true },
        { path: 'pod-accounts', component: PodAccounts },
        { path: 'master-data', component: MasterDataHub },
        { path: 'assets', component: AssetsList },
        { path: 'reports/fleet-profitability', component: FleetProfitabilityReport },
        { path: 'reports/fuel-losses', component: FuelLossReport },
        { path: 'reports/sla', component: SlaReport },
        { path: 'reports/management-overview', component: ManagementOverview },
        { path: 'notifications', component: NotificationsList },
        { path: 'audit-logs', component: AuditLogsList },
        { path: 'api-docs', component: ApiDocs },
        { path: 'integration-checklist', component: IntegrationChecklist },
        { path: 'system-logs', component: SystemLogsList },
        { path: 'rbac', component: RbacManagement },
        { path: 'users', component: UsersManagement },
        { path: 'approval-steps', component: ApprovalStepsList },
      ],
    },
  ],
})

// Route guard berbasis autentikasi (RBAC granular per menu/aksi dilakukan di
// level komponen/permission, lihat Architecture Document Bagian 3.1 & 7.2).
router.beforeEach(to => {
  const auth = useAuthStore()

  if (to.meta.requiresAuth !== false && !auth.isAuthenticated) {
    return { path: '/login' }
  }
})

export default router
