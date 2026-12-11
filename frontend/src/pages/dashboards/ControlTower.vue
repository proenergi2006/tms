<script setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRouter } from 'vue-router'
  import { logisticsApi } from '@/api/logistics'
  import CameraPanel from '@/components/CameraPanel.vue'
  import LiveCameraDialog from '@/components/LiveCameraDialog.vue'
  import TowerTile from '@/components/TowerTile.vue'
  import UnitMap from '@/components/UnitMap.vue'
  import { useAuthStore } from '@/stores/auth'

  // Control Tower: dinding layar — satu tile per pengiriman yang sedang berjalan. Diurutkan berdasarkan prioritas
  // (alert kritis dulu), bisa dibagi per halaman / diputar otomatis, kamera per tile, dan mode layar penuh.
  const props = defineProps({ branchId: { type: Number, default: null } })
  const emit = defineEmits(['simulation'])
  const { t } = useI18n()
  const router = useRouter()
  const auth = useAuthStore()
  const canCamera = computed(() => auth.hasPermission('camera.live'))

  const data = ref(null)
  const failed = ref(false)
  const loading = ref(true)
  const layout = ref('3x3')
  const filter = ref('all')
  const page = ref(0)
  const rotate = ref(false)
  const autoCam = ref(false)
  const manualCams = ref(new Set())
  const wall = ref(null)
  const fullscreen = ref(false)
  const live = ref({ show: false, plate: '', driver: '', phone: '', reference: '' })
  const clock = ref(Date.now())
  const MAX_STREAMS = 6
  let timer = null
  let tick = null
  let spin = null

  const LAYOUTS = { '2x2': [2, 2], '3x3': [3, 3], '4x3': [4, 3], '5x4': [5, 4] }
  const cols = computed(() => LAYOUTS[layout.value][0])
  const perPage = computed(() => LAYOUTS[layout.value][0] * LAYOUTS[layout.value][1])
  const RANK = { critical: 0, high: 1, medium: 2, low: 3 }
  const PHASE_OF = { mulai: 'jalan', selesai_muat: 'jalan', selesai: 'jalan', perjalanan_pulang: 'jalan', tiba_terminal: 'loading', mulai_loading: 'loading', tiba_customer: 'bongkar', mulai_bongkar: 'bongkar' }

  // Peta bawaan McEasy (disematkan). Bila tidak tersedia, dipakai peta TMS.
  const mceasyUrl = ref(null)
  const mapSource = ref('mceasy')
  let mapTimer = null

  async function loadMceasyMap () {
    try {
      const res = await logisticsApi.liveMap({ branch_id: props.branchId ?? undefined })
      mceasyUrl.value = res.data.data.url
    } catch {
      mceasyUrl.value = null
    }
  }
  watch(() => props.branchId, loadMceasyMap)

  async function load () {
    try {
      const res = await logisticsApi.dashboard('monitoring', { branch_id: props.branchId ?? undefined })
      data.value = res.data.data
      emit('simulation', !!data.value.simulation)
      failed.value = false
    } catch {
      failed.value = true
    } finally {
      loading.value = false
    }
  }

  const alertsFor = s => (data.value?.alerts ?? []).filter(a => (a.id_dsd && Number(a.id_dsd) === Number(s.id_dsd)) || (!a.id_dsd && a.plate && a.plate === s.plate))
  const unitFor = s => data.value?.units.find(u => u.plate === s.plate) ?? null

  const tiles = computed(() => (data.value?.shipments ?? [])
    .map(s => {
      const alerts = alertsFor(s)
      return { s, alerts, unit: unitFor(s), phase: PHASE_OF[s.status] ?? 'jalan', rank: alerts.length > 0 ? Math.min(...alerts.map(a => RANK[a.severity] ?? 9)) : (s.late_minutes ? 5 : 10) }
    })
    .filter(x => filter.value === 'all' || (filter.value === 'alert' ? x.alerts.length > 0 || x.s.late_minutes : x.phase === filter.value))
    .toSorted((a, b) => a.rank - b.rank || (b.s.late_minutes ?? 0) - (a.s.late_minutes ?? 0)))

  const pages = computed(() => Math.max(1, Math.ceil(tiles.value.length / perPage.value)))
  const shown = computed(() => tiles.value.slice(page.value * perPage.value, (page.value + 1) * perPage.value))
  const camOn = computed(() => {
    const on = new Set(manualCams.value)
    if (autoCam.value) {
      for (const x of shown.value.filter(y => y.alerts.length > 0)) {
        on.add(x.s.id_dsd)
      }
    }
    const visible = new Set(shown.value.map(x => x.s.id_dsd))

    return new Set([...on].filter(id => visible.has(id)).slice(0, MAX_STREAMS))
  })

  function toggleCam (id) {
    const next = new Set(manualCams.value)
    if (next.has(id)) {
      next.delete(id)
    } else {
      next.add(id)
    }
    manualCams.value = next
  }
  function openLive (x) {
    live.value = { show: true, plate: x.s.plate, driver: x.s.driver ?? '', phone: x.s.driver_phone ?? '', reference: x.s.no_spj }
  }

  const counts = computed(() => {
    const all = (data.value?.shipments ?? [])
    const c = { all: all.length, jalan: 0, loading: 0, bongkar: 0, alert: 0 }
    for (const s of all) {
      c[PHASE_OF[s.status] ?? 'jalan']++
      if (s.has_alert || s.late_minutes) {
        c.alert++
      }
    }

    return c
  })
  const openAlerts = computed(() => (data.value?.alerts ?? []).filter(a => a.severity === 'critical' || a.severity === 'high').slice(0, 6))

  async function toggleFullscreen () {
    await (document.fullscreenElement ? document.exitFullscreen() : wall.value?.requestFullscreen())
  }
  function onFs () {
    fullscreen.value = !!document.fullscreenElement
  }

  watch([layout, filter], () => {
    page.value = 0
  })
  watch(pages, n => {
    if (page.value >= n) {
      page.value = n - 1
    }
  })
  watch(rotate, on => {
    clearInterval(spin)
    if (on) {
      spin = setInterval(() => {
        page.value = (page.value + 1) % pages.value
      }, 20_000)
    }
  })

  onMounted(() => {
    load()
    loadMceasyMap()
    mapTimer = setInterval(loadMceasyMap, 600_000)
    timer = setInterval(load, 15_000)
    tick = setInterval(() => {
      clock.value = Date.now()
    }, 1000)
    document.addEventListener('fullscreenchange', onFs)
  })
  onBeforeUnmount(() => {
    clearInterval(timer)
    clearInterval(mapTimer)
    clearInterval(tick)
    clearInterval(spin)
    document.removeEventListener('fullscreenchange', onFs)
  })

  const clockText = computed(() => new Date(clock.value).toLocaleTimeString('id-ID'))
  const phaseChips = ['all', 'alert', 'jalan', 'loading', 'bongkar']
</script>

<template>
  <div ref="wall" class="tower" :class="{ 'tower-fs': fullscreen }">
    <v-theme-provider theme="dark">
      <div class="tw-bar">
        <div class="d-flex align-center ga-2">
          <v-icon color="error" icon="mdi-radar" />
          <div class="tw-title">{{ t('lg.tower.title') }}</div>
          <div class="tw-clock">{{ clockText }}</div>
        </div>

        <div class="tw-chips">
          <v-chip
            v-for="c in phaseChips"
            :key="c"
            :color="filter === c ? (c === 'alert' ? 'error' : 'primary') : undefined"
            size="small"
            :variant="filter === c ? 'flat' : 'tonal'"
            @click="filter = c"
          >{{ t(`lg.tower.f.${c}`) }} · {{ counts[c] }}</v-chip>
        </div>

        <v-spacer />

        <v-btn-toggle
          v-model="layout"
          density="compact"
          mandatory
          variant="outlined"
        >
          <v-btn v-for="(v, k) in LAYOUTS" :key="k" size="small" :value="k">{{ k }}</v-btn>
        </v-btn-toggle>

        <v-switch
          v-model="rotate"
          class="tw-sw"
          color="primary"
          density="compact"
          hide-details
          :label="t('lg.tower.rotate')"
        />

        <v-switch
          v-if="canCamera"
          v-model="autoCam"
          class="tw-sw"
          color="error"
          density="compact"
          hide-details
          :label="t('lg.tower.autoCam')"
        />

        <v-btn
          density="comfortable"
          :icon="fullscreen ? 'mdi-fullscreen-exit' : 'mdi-fullscreen'"
          :title="t('lg.tower.fullscreen')"
          variant="tonal"
          @click="toggleFullscreen"
        />
      </div>

      <div v-if="openAlerts.length > 0" class="tw-ticker">
        <v-icon icon="mdi-alert-octagon" size="16" />

        <span
          v-for="a in openAlerts"
          :key="a.id"
          class="tw-tick"
          :class="a.severity"
        >{{ a.plate }} · {{ a.title }}</span>
      </div>

      <v-progress-linear v-if="loading" indeterminate />

      <v-alert
        v-else-if="failed && !data"
        class="ma-3"
        type="error"
        variant="tonal"
      >{{ t('fleetMonitoring.loadError') }}</v-alert>

      <v-btn-toggle
        v-if="mceasyUrl"
        v-model="mapSource"
        class="mb-2"
        density="compact"
        mandatory
        variant="outlined"
      >
        <v-btn size="small" value="mceasy">Peta McEasy</v-btn>
        <v-btn size="small" value="tms">Peta TMS</v-btn>
      </v-btn-toggle>

      <iframe
        v-if="mceasyUrl && mapSource === 'mceasy'"
        class="tw-mceasy mb-2"
        :src="mceasyUrl"
        :style="{ height: tiles.length === 0 ? '65vh' : '360px' }"
        title="Peta McEasy"
      />

      <UnitMap
        v-else-if="data"
        :key="branchId ?? 'all'"
        :alerts="data.alerts"
        class="mb-2"
        :geofences="data.geofences"
        :google-key="data.google_maps_key"
        :height="tiles.length === 0 ? '60vh' : '320px'"
        :units="data.units"
      />

      <CameraPanel v-if="canCamera" />

      <div v-if="data && tiles.length === 0" class="tw-empty">
        <v-icon icon="mdi-truck-check-outline" size="32" />
        <div>{{ t('lg.tower.empty') }}</div>
      </div>

      <div
        v-if="tiles.length > 0"
        class="tw-grid"
        :style="{ gridTemplateColumns: `repeat(${cols}, minmax(0, 1fr))` }"
      >
        <TowerTile
          v-for="x in shown"
          :key="x.s.id_dsd"
          :alerts="x.alerts"
          :cam="camOn.has(x.s.id_dsd)"
          :can-camera="canCamera"
          :google-key="data.google_maps_key"
          :s="x.s"
          :unit="x.unit"
          @detail="router.push(`/shipments/${x.s.id_dsd}`)"
          @live="openLive(x)"
          @toggle-cam="toggleCam(x.s.id_dsd)"
        />
      </div>

      <div v-if="pages > 1" class="tw-pager">
        <v-btn
          density="comfortable"
          icon="mdi-chevron-left"
          variant="text"
          @click="page = (page - 1 + pages) % pages"
        />

        <span>{{ t('lg.tower.page', { n: page + 1, m: pages }) }} · {{ tiles.length }} {{ t('lg.tower.trips') }}</span>

        <v-btn
          density="comfortable"
          icon="mdi-chevron-right"
          variant="text"
          @click="page = (page + 1) % pages"
        />
      </div>
    </v-theme-provider>

    <LiveCameraDialog
      v-model="live.show"
      :driver-name="live.driver"
      :driver-phone="live.phone"
      :plate="live.plate"
      :reference="live.reference"
    />
  </div>
</template>

<style scoped>
.tower { background: #0b1220; border-radius: 12px; padding: 10px; color: #e2e8f0; min-height: calc(100vh - 210px); }
.tower-fs { border-radius: 0; padding: 12px; min-height: 100vh; overflow: auto; }
.tw-bar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 8px; }
.tw-title { font-weight: 800; letter-spacing: .08em; text-transform: uppercase; font-size: 15px; }
.tw-clock { font-variant-numeric: tabular-nums; color: #94a3b8; font-size: 14px; }
.tw-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.tw-sw { flex: 0 0 auto; }
.tw-ticker { display: flex; align-items: center; gap: 12px; overflow: hidden; white-space: nowrap; background: #2a1010; border: 1px solid #5b1c1c; border-radius: 8px; padding: 4px 10px; margin-bottom: 8px; color: #fecaca; font-size: 12.5px; }
.tw-tick.high { color: #fed7aa; }
.tw-grid { display: grid; gap: 10px; grid-auto-rows: minmax(250px, 1fr); }
.tower-fs .tw-grid { height: calc(100vh - 120px); }
.tw-empty { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; color: #64748b; padding: 16px 0; }
.tw-mceasy { width: 100%; border: 0; border-radius: 10px; display: block; background: #fff; }
.tw-pager { display: flex; align-items: center; justify-content: center; gap: 10px; color: #94a3b8; font-size: 13px; margin-top: 8px; }
</style>
