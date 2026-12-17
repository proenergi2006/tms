<script setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute, useRouter } from 'vue-router'
  import tmsIcon from '@/assets/tms-icon.png'
  import AppFooter from '@/components/AppFooter.vue'
  import LanguageSwitcher from '@/components/LanguageSwitcher.vue'
  import NotificationMenu from '@/components/NotificationMenu.vue'
  import { useAuthStore } from '@/stores/auth'
  import { useFleetPositionsStore } from '@/stores/fleetPositions'
  import { useSidebarCountsStore } from '@/stores/sidebarCounts'

  // Item menu sidebar — disaring sesuai permission pengguna (RBAC), lihat
  // Architecture Document Bagian 3.1 & 7.2, dan Wireframe Document Bagian 2.
  // Ini hanya gating tampilan; otorisasi sesungguhnya tetap di backend lewat
  // middleware permission:* (lihat RolePermissionSeeder).
  const auth = useAuthStore()
  const router = useRouter()
  const { t } = useI18n()

  // Tombol "Kembali ke SYOP" (lihat template) — cuma tampil kalau sesi ini
  // datang dari SSO (auth.ssoOrigin) DAN URL SYOP-nya memang dikonfigurasi.
  const syopUrl = import.meta.env.VITE_SYOP_URL

  async function logout () {
    await auth.logout()
    router.push('/login')
  }

  // Badge di menu Log Sistem/Antrian Approval/Pengajuan — state-nya di
  // stores/sidebarCounts.js (bukan ref lokal di sini) supaya halaman aksi
  // (approve/reject, submit/resubmit pengajuan) bisa memicu refresh segera
  // setelah aksinya sukses, tanpa menunggu polling 60 detik di bawah ini
  // atau (yang salah) menyuruh pengguna reload halaman — reload selalu
  // logout di app ini karena token cuma di memory (lihat stores/auth.js).
  const sidebarCounts = useSidebarCountsStore()

  // Badge menu Monitoring Live dilayani poller-nya sendiri (bukan
  // sidebarCounts) — lihat stores/fleetPositions.js untuk alasan kenapa
  // dipisah (satu poller adaptif, dipakai bareng oleh badge ini DAN halaman
  // FleetMonitoring.vue, supaya tidak dobel request ke endpoint yang sama).
  const fleetPositions = useFleetPositionsStore()

  let sidebarCountsPoll = null

  onMounted(() => {
    sidebarCounts.refreshAll()
    sidebarCountsPoll = setInterval(sidebarCounts.refreshAll, 60_000)
    fleetPositions.startPolling()
  })

  onBeforeUnmount(() => {
    if (sidebarCountsPoll) clearInterval(sidebarCountsPoll)
  })

  // Menu dikelompokkan berdasarkan korelasi fungsional (bukan alfabetis)
  // supaya sidebar tetap mudah dipindai walau daftar menu terus bertambah.
  // Grup tanpa heading (Dashboard, Notifikasi) adalah item utilitas yang
  // relevan untuk semua orang, jadi sengaja tidak dikelompokkan.
  const menuGroups = computed(() => [
    {
      items: [
        { title: t('nav.dashboard'), icon: 'mdi-view-dashboard', to: '/' },
      ],
    },
    {
      heading: t('nav.groupOperations'),
      items: [
        {
          title: t('nav.requests'),
          icon: 'mdi-file-document-outline',
          to: '/requests',
          permission: 'request.view',
          badge: sidebarCounts.requestsSubmitted > 0 ? sidebarCounts.requestsSubmitted : null,
        },
        {
          title: t('nav.approvals'),
          icon: 'mdi-check-decagram-outline',
          to: '/approvals',
          permission: 'approval.view',
          badge: sidebarCounts.approvalPending > 0 ? sidebarCounts.approvalPending : null,
        },
      ],
    },
    {
      heading: t('nav.groupFleet'),
      items: [
        { title: t('nav.fleets'), icon: 'mdi-truck-outline', to: '/fleets', permission: 'fleet.view' },
        {
          title: t('nav.fleetMonitoring'),
          icon: 'mdi-broadcast',
          to: '/fleet-monitoring',
          permission: 'fleet-monitoring.view',
          badge: fleetPositions.staleDriverCount > 0 ? fleetPositions.staleDriverCount : null,
        },
        { title: t('nav.shipments'), icon: 'mdi-truck-delivery-outline', to: '/shipments', permission: 'shipment.view' },
        { title: t('nav.logisticsDashboard'), icon: 'mdi-radar', to: '/dashboards', permission: 'dashboard.view' },
        { title: t('nav.mceasyNotifications'), icon: 'mdi-bell-ring-outline', to: '/mceasy-notifications', permission: 'dashboard.view' },
        { title: t('nav.vehicleReports'), icon: 'mdi-file-chart-outline', to: '/vehicle-reports', permission: 'dashboard.view' },
        { title: t('nav.driverScoring'), icon: 'mdi-podium', to: '/driver-scoring', permission: 'driver-score.view' },
        { title: t('nav.podAccounts'), icon: 'mdi-account-key-outline', to: '/pod-accounts', permission: 'pod-account.view' },
        { title: t('nav.masterData'), icon: 'mdi-database-outline', to: '/master-data', permission: 'master-data.view' },
        { title: t('nav.assets'), icon: 'mdi-desktop-classic', to: '/assets', permission: 'asset.view' },
      ],
    },
    {
      collapsible: 'track-vision',
      title: t('nav.groupTrackVision'),
      icon: 'mdi-cctv',
      items: [
        { title: t('nav.tripHistory'), icon: 'mdi-map-marker-path', to: '/trip-history', permission: 'dashboard.view' },
        { title: t('nav.videoHistory'), icon: 'mdi-history', to: '/video-history', permission: 'camera.live' },
        { title: t('nav.vehicleMedia'), icon: 'mdi-image-multiple-outline', to: '/vehicle-media', permission: 'camera.live' },
      ],
    },
    {
      heading: t('nav.groupReports'),
      items: [
        { title: t('nav.reports'), icon: 'mdi-chart-line', to: '/reports/fleet-profitability', permission: 'report.view' },
        { title: t('nav.fuelLossReport'), icon: 'mdi-gas-station-outline', to: '/reports/fuel-losses', permission: 'logistics-report.view' },
        { title: t('nav.slaReport'), icon: 'mdi-clock-alert-outline', to: '/reports/sla', permission: 'logistics-report.view' },
        { title: t('nav.managementOverview'), icon: 'mdi-view-dashboard-outline', to: '/reports/management-overview', permission: 'report.view' },
      ],
    },
    {
      heading: t('nav.groupAdmin'),
      items: [
        { title: t('nav.rbac'), icon: 'mdi-shield-account-outline', to: '/rbac', permission: 'rbac.manage' },
        { title: t('nav.users'), icon: 'mdi-account-multiple-outline', to: '/users', permission: 'user.manage' },
        { title: t('nav.approvalSteps'), icon: 'mdi-sitemap-outline', to: '/approval-steps', permission: 'approval-step.manage' },
        { title: t('nav.auditLog'), icon: 'mdi-history', to: '/audit-logs', permission: 'audit-log.view' },
        { title: t('nav.apiDocs'), icon: 'mdi-api', to: '/api-docs', permission: 'system-log.view' },
        { title: t('nav.integrationChecklist'), icon: 'mdi-clipboard-check-outline', to: '/integration-checklist', permission: 'monitoring.manage' },
        {
          title: t('nav.systemLog'),
          icon: 'mdi-alert-octagon-outline',
          to: '/system-logs',
          permission: 'system-log.view',
          badge: sidebarCounts.systemLogErrors > 0 ? sidebarCounts.systemLogErrors : null,
        },
      ],
    },
    {
      items: [
        { title: t('nav.notifications'), icon: 'mdi-bell-outline', to: '/notifications' },
      ],
    },
  ])

  const visibleMenuGroups = computed(() => menuGroups.value
    .map(group => ({ ...group, items: group.items.filter(item => !item.permission || auth.hasPermission(item.permission)) }))
    .filter(group => group.items.length > 0))

  const drawer = ref(true)

  // Kelompok yang bisa dibuka-tutup (Track Vision): terbuka otomatis bila halaman aktif ada di dalamnya.
  const route = useRoute()
  const opened = ref([])
  const trackVisionPaths = ['/trip-history', '/video-history', '/vehicle-media']
  watch(() => route.path, path => {
    if (trackVisionPaths.some(p => path.startsWith(p)) && !opened.value.includes('track-vision')) opened.value = [...opened.value, 'track-vision']
  }, { immediate: true })
</script>

<template>
  <v-app>
    <v-navigation-drawer v-model="drawer">
      <v-list-item :subtitle="t('nav.appSubtitle')" :title="t('nav.appTitle')">
        <template #prepend>
          <v-avatar rounded="0" size="36">
            <v-img alt="TMS" :src="tmsIcon" />
          </v-avatar>
        </template>
      </v-list-item>

      <v-divider />

      <v-list v-model:opened="opened" color="primary" density="compact" nav>
        <template v-for="(group, index) in visibleMenuGroups" :key="index">
          <v-list-group v-if="group.collapsible" :value="group.collapsible">
            <template #activator="{ props }">
              <v-list-item v-bind="props" :prepend-icon="group.icon" :title="group.title" />
            </template>

            <v-list-item
              v-for="item in group.items"
              :key="item.to"
              :prepend-icon="item.icon"
              :title="item.title"
              :to="item.to"
            />
          </v-list-group>

          <v-list-subheader v-if="group.heading">{{ group.heading }}</v-list-subheader>

          <template v-if="!group.collapsible">
            <v-list-item
              v-for="item in group.items"
              :key="item.to"
              :prepend-icon="item.icon"
              :title="item.title"
              :to="item.to"
            >
              <template v-if="item.badge" #append>
                <v-chip color="error" size="x-small">{{ item.badge }}</v-chip>
              </template>
            </v-list-item>
          </template>
        </template>
      </v-list>
    </v-navigation-drawer>

    <v-app-bar>
      <v-app-bar-nav-icon @click="drawer = !drawer" />
      <v-spacer />

      <v-btn
        v-if="auth.ssoOrigin && syopUrl"
        class="mr-2"
        :href="syopUrl"
        prepend-icon="mdi-arrow-left-circle-outline"
        :text="t('nav.backToSyop')"
        variant="text"
      />

      <LanguageSwitcher />
      <NotificationMenu />

      <v-menu>
        <template #activator="{ props }">
          <v-btn append-icon="mdi-chevron-down" :text="auth.user?.name ?? t('common.name')" v-bind="props" variant="text" />
        </template>

        <v-list>
          <v-list-item prepend-icon="mdi-logout" :title="t('nav.logout')" @click="logout" />
        </v-list>
      </v-menu>
    </v-app-bar>

    <v-main>
      <v-container fluid>
        <router-view />
      </v-container>

      <AppFooter />
    </v-main>
  </v-app>
</template>
