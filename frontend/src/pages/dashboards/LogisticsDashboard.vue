<script setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { branchesApi } from '@/api/masterData'
  import { useAuthStore } from '@/stores/auth'
  import { periodOptions } from '@/utils/driverScoring'
  import McEasyDashboard from '../mceasy-dashboard/McEasyDashboard.vue'
  import ControlTower from './ControlTower.vue'
  import CustomerBoard from './CustomerBoard.vue'
  import FleetBoard from './FleetBoard.vue'
  import MonitoringCenter from './MonitoringCenter.vue'
  import SafetyBoard from './SafetyBoard.vue'

  // Dashboard Logistik Cabang: 4 pilar (Monitoring Center, Driver Safety, Fleet, Customer Experience).
  // Role cabang otomatis terkunci ke cabangnya; role global boleh memilih cabang atau semua.
  const { t, locale } = useI18n()
  const auth = useAuthStore()

  const summaryBusy = ref(false)
  const summarySnack = ref({ show: false, text: '', color: 'success' })
  // Ringkasan alert hari ini (WIB) sebagai teks siap tempel ke grup/email HO.
  async function copySummary () {
    summaryBusy.value = true
    try {
      const d = (await logisticsApi.dailySummary({ branch_id: branchId.value ?? undefined })).data.data
      const branchName = branchItems.value.find(b => b.id === branchId.value)?.name ?? t('lg.allBranches')
      const lines = [
        t('lg.summary.title', { date: d.date, branch: branchName }),
        t('lg.summary.total', { total: d.total, open: d.open, closed: d.closed }),
        t('lg.summary.severity', { c: d.by_severity.critical, h: d.by_severity.high, m: d.by_severity.medium, l: d.by_severity.low }),
        t('lg.summary.special', { sos: d.sos, offline: d.offline_open, gps: d.gps_security, late: d.sla_late }),
      ]
      if (d.critical.length > 0) {
        lines.push(t('lg.summary.criticalOpen'))
        for (const a of d.critical) lines.push(`- ${a.title}${a.plate ? ` (${a.plate})` : ''}`)
      }
      if (d.top_types.length > 0) lines.push(t('lg.summary.top', { list: d.top_types.map(x => `${x.title} ${x.count}x`).join(', ') }))
      await navigator.clipboard.writeText(lines.join('\n'))
      summarySnack.value = { show: true, text: t('lg.summary.copied'), color: 'success' }
    } catch {
      summarySnack.value = { show: true, text: t('lg.summary.failed'), color: 'error' }
    } finally {
      summaryBusy.value = false
    }
  }

  const tab = ref('monitoring')
  const tiles = [
    { value: 'tower', key: 'Tower', icon: 'mdi-radar', color: '#0b1f4b' },
    { value: 'monitoring', key: 'Monitoring', icon: 'mdi-monitor-dashboard', color: '#1976d2' },
    { value: 'safety', key: 'Safety', icon: 'mdi-shield-account-outline', color: '#ff7a00' },
    { value: 'fleet', key: 'Fleet', icon: 'mdi-truck-outline', color: '#16a34a' },
    { value: 'customer', key: 'Customer', icon: 'mdi-handshake-outline', color: '#7c3aed' },
    { value: 'mceasy', key: 'Mceasy', icon: 'mdi-satellite-uplink', color: '#0d47a1' },
  ]
  const branches = ref([])
  const branchId = ref(auth.isBranchScoped ? auth.branchId : null)
  const periods = computed(() => periodOptions(locale.value))
  const period = ref(periods.value[0].value)
  const simulation = ref(false)

  onMounted(async () => {
    if (!auth.isBranchScoped) {
      try {
        const { data } = await branchesApi.list()
        branches.value = data.data ?? data
      } catch { /* pemilih cabang saja, tidak kritis */ }
    }
  })

  const branchItems = computed(() => [{ id: null, name: t('lg.allBranches') }, ...branches.value])
  watch(tab, () => {
    simulation.value = false
  })
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-2 mb-2">
      <div>
        <div class="d-flex align-center ga-2">
          <h1 class="text-h5">{{ t('lg.title') }}</h1>
          <v-chip v-if="simulation" color="warning" size="small" variant="flat">{{ t('lg.simulation') }}</v-chip>
        </div>

        <div class="text-medium-emphasis text-body-2">{{ t('lg.subtitle') }}</div>
      </div>

      <v-spacer />

      <v-select
        v-if="!auth.isBranchScoped"
        v-model="branchId"
        density="compact"
        hide-details
        item-title="name"
        item-value="id"
        :items="branchItems"
        :label="t('lg.branch')"
        max-width="220"
      />

      <v-select
        v-if="tab === 'fleet' || tab === 'customer'"
        v-model="period"
        density="compact"
        hide-details
        :items="periods"
        :label="t('driverScoring.period')"
        max-width="200"
      />

      <v-btn :loading="summaryBusy" prepend-icon="mdi-clipboard-text-outline" variant="tonal" @click="copySummary">{{ t('lg.summary.button') }}</v-btn>

      <v-btn v-if="auth.hasPermission('monitoring.manage')" prepend-icon="mdi-share-variant-outline" to="/monitoring-settings?tab=share" variant="tonal">{{ t('share.button') }}</v-btn>

      <v-btn prepend-icon="mdi-cog-outline" to="/monitoring-settings" variant="text">{{ t('lg.settings') }}</v-btn>
    </div>

    <div class="lg-tiles mb-4">
      <button
        v-for="x in tiles"
        :key="x.value"
        :class="['lg-tile', { 'lg-tile--on': tab === x.value }]"
        :style="{ '--tile': x.color }"
        type="button"
        @click="tab = x.value"
      >
        <span class="lg-tile__icon"><v-icon :icon="x.icon" size="26" /></span>

        <span class="lg-tile__text">
          <span class="lg-tile__title">{{ t(`lg.tab${x.key}`) }}</span>
          <span class="lg-tile__sub">{{ t(`lg.tile${x.key}`) }}</span>
        </span>
      </button>
    </div>

    <div :class="{ 'lg-board': tab !== 'tower' }">
      <ControlTower v-if="tab === 'tower'" :key="`t${branchId}`" :branch-id="branchId" @simulation="simulation = $event" />
      <MonitoringCenter v-else-if="tab === 'monitoring'" :key="`m${branchId}`" :branch-id="branchId" @simulation="simulation = $event" />
      <SafetyBoard v-else-if="tab === 'safety'" :key="`s${branchId}`" :branch-id="branchId" @simulation="simulation = $event" />

      <FleetBoard
        v-else-if="tab === 'fleet'"
        :key="`f${branchId}${period}`"
        :branch-id="branchId"
        :period="period"
        @simulation="simulation = $event"
      />

      <McEasyDashboard v-else-if="tab === 'mceasy'" :key="`x${branchId}`" :branch-id="branchId" />

      <CustomerBoard
        v-else
        :key="`c${branchId}${period}`"
        :branch-id="branchId"
        :period="period"
        @simulation="simulation = $event"
      />
    </div>

    <v-snackbar v-model="summarySnack.show" :color="summarySnack.color" timeout="3000">{{ summarySnack.text }}</v-snackbar>
  </div>
</template>

<style>
/* Tab navigasi berbentuk kotak (tile) */
.lg-tiles {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(6, minmax(0, 1fr));
}

@media (max-width: 1200px) {
  .lg-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 700px) {
  .lg-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.lg-tile {
  align-items: center;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.14);
  border-radius: 14px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.08);
  color: rgb(var(--v-theme-on-surface));
  cursor: pointer;
  display: flex;
  gap: 12px;
  min-height: 68px;
  overflow: hidden;
  padding: 12px 14px;
  position: relative;
  text-align: left;
  transition: transform 0.15s, box-shadow 0.15s, background 0.15s;
}

.lg-tile::before {
  background: var(--tile);
  content: '';
  height: 100%;
  left: 0;
  position: absolute;
  top: 0;
  width: 4px;
}

.lg-tile:hover {
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.14);
  transform: translateY(-2px);
}

.lg-tile__icon {
  align-items: center;
  background: color-mix(in srgb, var(--tile) 14%, transparent);
  border-radius: 12px;
  color: var(--tile);
  display: inline-flex;
  flex-shrink: 0;
  height: 44px;
  justify-content: center;
  width: 44px;
}

.lg-tile__text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.lg-tile__title {
  font-size: 0.95rem;
  font-weight: 700;
  line-height: 1.2;
}

.lg-tile__sub {
  font-size: 0.72rem;
  line-height: 1.3;
  margin-top: 2px;
  opacity: 0.65;
}

.lg-tile--on {
  background: linear-gradient(135deg, var(--tile), color-mix(in srgb, var(--tile) 70%, #000));
  border-color: transparent;
  box-shadow: 0 8px 20px color-mix(in srgb, var(--tile) 45%, transparent);
  color: #fff;
}

.lg-tile--on::before { background: rgba(255, 255, 255, 0.55); }
.lg-tile--on .lg-tile__icon { background: rgba(255, 255, 255, 0.2); color: #fff; }
.lg-tile--on .lg-tile__sub { opacity: 0.85; }

/* Gaya seragam panel di tab Monitoring Center, Driver Safety, Fleet, Customer */
.lg-board .v-card {
  border: 1px solid rgba(var(--v-border-color), 0.12);
  border-radius: 14px;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.07);
}

.lg-board .text-subtitle-1 {
  align-items: center;
  color: rgb(var(--v-theme-primary));
  display: flex;
  font-weight: 700 !important;
  gap: 8px;
}

.lg-board .text-subtitle-1::before {
  background: #ff7a00;
  border-radius: 3px;
  content: '';
  flex-shrink: 0;
  height: 16px;
  width: 4px;
}

.lg-board .v-table thead th {
  background: rgba(var(--v-theme-primary), 0.06);
  font-size: 0.72rem !important;
  font-weight: 700 !important;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.lg-board .v-table tbody tr:hover { background: rgba(var(--v-theme-primary), 0.04); }
.lg-board .v-chip { font-weight: 600; }
</style>
