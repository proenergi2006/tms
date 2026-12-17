<script setup>
  import L from 'leaflet'
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import ClipPlayerDialog from '@/components/ClipPlayerDialog.vue'
  import KpiCard from '@/components/KpiCard.vue'
  import LiveCameraDialog from '@/components/LiveCameraDialog.vue'
  import { useAuthStore } from '@/stores/auth'
  import { mmss, num, pct, PHASE_COLOR, SEVERITY_COLOR } from '@/utils/charts'
  import { formatDateTime } from '@/utils/format'
  import { addBaseLayer, drawMcEasyGeofences, vehicleIcon } from '@/utils/map'
  import { statusLabel } from '@/utils/status'
  import 'leaflet/dist/leaflet.css'

  // Monitoring Center: ringkasan operasi hari ini, peta armada + geofence, antrian alert (severity & SLA),
  // pengiriman aktif, dan KPI per pilar. Refresh otomatis 30 detik.
  const props = defineProps({ branchId: { type: Number, default: null } })
  const emit = defineEmits(['simulation'])
  const { t } = useI18n()
  const auth = useAuthStore()
  const clip = ref({ show: false, url: '', title: '' })

  // Tautan klip vendor cepat kedaluwarsa: minta yang segar ke server tiap diputar.
  async function playClip (a) {
    clip.value = { show: true, url: '', title: a.title }
    try {
      clip.value.url = (await logisticsApi.alertVideo(a.id)).data.data.url ?? a.video_url
    } catch {
      clip.value.url = a.video_url
    }
  }
  const canLive = computed(() => auth.hasPermission('camera.live'))
  const live = ref({ show: false, plate: '', driver: '', phone: '', reference: '' })
  function openLive (plate, driver, phone, reference) {
    live.value = { show: true, plate, driver: driver ?? '', phone: phone ?? '', reference: reference ?? '' }
  }
  const canHandle = computed(() => auth.hasPermission('alert.handle'))

  const data = ref(null)
  const loading = ref(true)
  const failed = ref(false)
  let timer = null
  let tick = null
  const now = ref(Date.now())

  async function load () {
    try {
      const res = await logisticsApi.dashboard('monitoring', { branch_id: props.branchId ?? undefined })
      data.value = res.data.data
      emit('simulation', !!data.value.simulation)
      failed.value = false
      await nextTick() // peta ada di dalam v-if="data" — tunggu DOM-nya terbentuk
      drawMap()
    } catch {
      failed.value = true
    } finally {
      loading.value = false
    }
  }

  // Peta bawaan McEasy (disematkan); peta TMS tetap tersedia untuk geofence dan penanda alert.
  const mceasyUrl = ref(null)
  const mapSource = ref('mceasy')
  let mapTimer = null

  async function loadMceasyMap () {
    try {
      mceasyUrl.value = (await logisticsApi.liveMap({ branch_id: props.branchId ?? undefined })).data.data.url
    } catch {
      mceasyUrl.value = null
    }
  }
  const showMceasy = computed(() => !!mceasyUrl.value && mapSource.value === 'mceasy')
  watch(() => props.branchId, loadMceasyMap)
  watch(showMceasy, async visible => {
    if (!visible) {
      await nextTick()
      map?.invalidateSize()
    }
  })

  onMounted(async () => {
    loadMceasyMap()
    mapTimer = setInterval(loadMceasyMap, 600_000)
    logisticsApi.mceasyGeofences().then(r => {
      mcFences = r.data.data.items ?? []
      drawMap()
    }).catch(() => {})
    await load()
    timer = setInterval(load, 30_000)
    tick = setInterval(() => {
      now.value = Date.now()
    }, 1000)
  })
  onBeforeUnmount(() => {
    clearInterval(timer)
    clearInterval(tick)
    clearInterval(mapTimer)
    map?.remove()
  })

  const k = computed(() => data.value?.kpis)
  const tg = computed(() => data.value?.targets ?? {})
  const phases = computed(() => k.value
    ? [
      { key: 'jalan', label: t('lg.mon.phase.jalan'), sub: t('lg.mon.phaseSub.jalan'), icon: 'mdi-truck-fast-outline' },
      { key: 'loading', label: t('lg.mon.phase.loading'), sub: k.value.loading_avg_minutes ? t('lg.mon.phaseSub.loading', { m: k.value.loading_avg_minutes }) : '', icon: 'mdi-gas-station-outline' },
      { key: 'bongkar', label: t('lg.mon.phase.bongkar'), sub: t('lg.mon.phaseSub.bongkar', { n: k.value.bongkar_laytime_over }), icon: 'mdi-domain' },
      { key: 'idle', label: t('lg.mon.phase.idle'), sub: t('lg.mon.phaseSub.idle', { n: k.value.idle_engine_on }), icon: 'mdi-timer-sand' },
      { key: 'maintenance', label: t('lg.mon.phase.maintenance'), sub: '', icon: 'mdi-wrench-outline' },
    ].map(p => ({ ...p, value: p.key === 'idle' ? k.value.phase.idle + k.value.phase.standby : k.value.phase[p.key] }))
    : [])

  // ── Peta ──
  const mapEl = ref(null)
  let map = null
  let layer = null
  let fitted = false
  let mcFences = []

  function drawMap () {
    if (!mapEl.value || !data.value) return
    if (!map) {
      // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory Leaflet, bukan Array#map.
      map = L.map(mapEl.value, { center: [-2.5, 118], zoom: 5 })
      addBaseLayer(map, data.value.google_maps_key)
      layer = L.layerGroup().addTo(map)
    }
    layer.clearLayers()
    const alertPlates = new Set(data.value.alerts.filter(a => a.severity === 'critical' && a.plate).map(a => a.plate))
    for (const g of data.value.geofences) {
      L.circle([g.latitude, g.longitude], { radius: g.radius_m, color: '#607D8B', weight: 1, dashArray: '4 4', fillOpacity: 0.06 }).bindTooltip(g.name).addTo(layer)
    }
    drawMcEasyGeofences(layer, mcFences)
    for (const u of data.value.units) {
      const critical = alertPlates.has(u.plate)
      L.marker([u.lat, u.lng], { icon: vehicleIcon(PHASE_COLOR[u.phase], critical) })
        .bindPopup(`<strong>${u.plate}</strong><br>${u.driver ?? ''}<br>${t(`lg.mon.phase.${u.phase}`)}${u.speed ? ` · ${Math.round(u.speed)} km/j` : ''}<br><span style="opacity:.6">${u.source === 'gps' ? 'GPS' : 'HP driver'}</span>`)
        .addTo(layer)
    }
    if (!fitted && (data.value.units.length > 0)) {
      map.fitBounds(data.value.units.map(u => [u.lat, u.lng]), { padding: [30, 30], maxZoom: 12 })
      fitted = true
    }
    nextTick(() => map.invalidateSize())
  }
  watch(() => props.branchId, () => {
    fitted = false
  })

  // ── Alert ──
  const sevLabel = s => t(`lg.mon.sev.${s}`)
  function slaText (a) {
    if (a.status === 'CLOSED' || a.sla_due_at === null) return ''
    const remaining = Math.round((new Date(a.sla_due_at).getTime() - now.value) / 1000)

    return remaining >= 0 ? `SLA ${mmss(remaining)}` : `${t('lg.mon.slaLate')} ${mmss(-remaining)}`
  }
  const slaLate = a => a.sla_due_at && new Date(a.sla_due_at).getTime() < now.value && a.status === 'NEW'

  const dlg = ref(false)
  const sel = ref(null)
  const note = ref('')
  const busy = ref(false)
  const err = ref('')
  function open (a) {
    sel.value = a
    note.value = ''
    err.value = ''
    dlg.value = true
  }
  async function act (kind) {
    busy.value = true
    err.value = ''
    try {
      if (kind === 'ack') await logisticsApi.ackAlert(sel.value.id)
      if (kind === 'handle') await logisticsApi.handleAlert(sel.value.id, note.value || null)
      if (kind === 'close') {
        if (!note.value.trim()) {
          err.value = t('lg.mon.resolutionRequired')

          return
        }
        await logisticsApi.closeAlert(sel.value.id, note.value)
      }
      dlg.value = false
      await load()
    } catch (error) {
      err.value = error.response?.data?.message ?? 'Error'
    } finally {
      busy.value = false
    }
  }

  // ── Tutup massal ──
  const picked = ref([])
  const bulkDlg = ref(false)
  const bulkNote = ref('')
  const bulkErr = ref('')
  const bulkBusy = ref(false)
  const closable = computed(() => (data.value?.alerts ?? []).filter(a => a.status !== 'CLOSED'))
  const allPicked = computed(() => closable.value.length > 0 && picked.value.length === closable.value.length)
  function togglePickAll () {
    picked.value = allPicked.value ? [] : closable.value.map(a => a.id)
  }
  async function bulkClose () {
    if (!bulkNote.value.trim()) {
      bulkErr.value = t('lg.mon.resolutionRequired')

      return
    }
    bulkBusy.value = true
    bulkErr.value = ''
    try {
      await logisticsApi.bulkCloseAlerts(picked.value, bulkNote.value)
      bulkDlg.value = false
      picked.value = []
      bulkNote.value = ''
      await load()
    } catch (error) {
      bulkErr.value = error.response?.data?.message ?? 'Error'
    } finally {
      bulkBusy.value = false
    }
  }

  function shipStatus (s) {
    if (s.has_alert) return { text: t('lg.mon.shipAlert'), color: 'error' }
    if (s.late_minutes) return { text: `${t('lg.mon.shipLate')} ${s.late_minutes}'`, color: 'warning' }
    if (s.status === 'tiba_customer' || s.status === 'mulai_bongkar') return { text: t('lg.mon.phase.bongkar'), color: 'info' }

    return { text: t('lg.mon.shipOnTime'), color: 'success' }
  }
  const hm = iso => (iso ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : '—')
  const pillars = computed(() => data.value
    ? [
      { key: 'operational', icon: 'mdi-cog-transfer-outline', main: pct(data.value.pillars.operational.otif_pct), sub: `OTIF · losses ${num(data.value.pillars.operational.losses_pct, 2)}%` },
      { key: 'fleet', icon: 'mdi-truck-outline', main: pct(data.value.pillars.fleet.availability_pct), sub: `availability · ${num(data.value.pillars.fleet.avg_kml, 2)} km/L` },
      { key: 'driver', icon: 'mdi-account-star-outline', main: num(data.value.pillars.driver.avg_score, 0), sub: `safety score · ${data.value.pillars.driver.critical_events} ${t('lg.mon.criticalEvents')}` },
      { key: 'customer', icon: 'mdi-handshake-outline', main: pct(data.value.pillars.customer.eta_accuracy_pct), sub: `ETA · e-POD ${num(data.value.pillars.customer.epod_hours, 1)} ${t('lg.hour')}` },
    ]
    : [])
</script>

<template>
  <div>
    <v-progress-linear v-if="loading" indeterminate />
    <v-alert v-if="failed" class="mb-3" type="error" variant="tonal">{{ t('fleetMonitoring.loadError') }}</v-alert>

    <template v-if="data">
      <div class="d-flex align-center flex-wrap ga-2 mb-3 text-body-2 text-medium-emphasis">
        <span v-if="data.shift">{{ data.shift.name }} ({{ data.shift.start }}–{{ data.shift.end }})<span v-if="data.shift.handlers.length > 0"> · {{ t('lg.mon.handler') }}: {{ data.shift.handlers.join(', ') }}</span></span>
        <v-spacer />

        <v-chip :color="data.devices.total > 0 && data.devices.online < data.devices.total ? 'warning' : 'success'" prepend-icon="mdi-access-point" size="small" variant="tonal">
          {{ t('lg.mon.deviceOnline', { on: data.devices.online, total: data.devices.total }) }}
        </v-chip>
      </div>

      <v-row dense>
        <v-col cols="6" md="3">
          <KpiCard icon="mdi-truck-check-outline" :label="t('lg.mon.units')" :sub="t('lg.mon.unitsSub', { own: k.units_own, rent: k.units_rented })" :value="k.operating_units" />
        </v-col>

        <v-col
          v-for="p in phases"
          :key="p.key"
          cols="6"
          md="3"
          xl
        >
          <KpiCard
            :color="p.key === 'maintenance' ? 'default' : 'info'"
            :icon="p.icon"
            :label="p.label"
            :sub="p.sub"
            :value="p.value"
          />
        </v-col>

        <v-col cols="6" md="3">
          <KpiCard
            :alert="k.open_alerts > 0"
            icon="mdi-bell-alert-outline"
            :label="t('lg.mon.openAlerts')"
            :sub="`${k.open_by_severity.critical} ${t('lg.mon.sev.critical')} · ${k.open_by_severity.high} ${t('lg.mon.sev.high')} · ${k.open_by_severity.medium} ${t('lg.mon.sev.medium')}`"
            :value="k.open_alerts"
          />
        </v-col>

        <v-col cols="6" md="3">
          <KpiCard
            :alert="k.critical_response_seconds !== null && k.critical_response_seconds > tg.critical_response_seconds"
            icon="mdi-timer-outline"
            :label="t('lg.mon.criticalResponse')"
            :sub="t('lg.mon.targetMmss', { t: mmss(tg.critical_response_seconds) })"
            :value="mmss(k.critical_response_seconds)"
          />
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="7">
          <v-card class="pa-3">
            <div class="d-flex align-center flex-wrap ga-2 mb-2">
              <div class="text-subtitle-1">{{ t('lg.mon.map') }}</div>
              <v-spacer />

              <v-btn-toggle
                v-if="mceasyUrl"
                v-model="mapSource"
                density="compact"
                mandatory
                variant="outlined"
              >
                <v-btn size="small" value="mceasy">Peta McEasy</v-btn>
                <v-btn size="small" value="tms">Peta TMS</v-btn>
              </v-btn-toggle>
            </div>

            <iframe
              v-if="showMceasy"
              class="mc-map"
              :src="mceasyUrl"
              title="Peta McEasy"
            />

            <div v-show="!showMceasy" ref="mapEl" class="mc-map" />

            <div v-show="!showMceasy" class="d-flex flex-wrap ga-3 mt-2 text-caption">
              <span v-for="(c, key) in PHASE_COLOR" :key="key" class="d-flex align-center ga-1"><span class="mc-dot" :style="{ background: c }" />{{ t(`lg.mon.phase.${key}`) }}</span>
              <span class="d-flex align-center ga-1"><span class="mc-dot mc-dot--alert" />{{ t('lg.mon.criticalAlert') }}</span>
              <span class="d-flex align-center ga-1"><span class="mc-fence" />{{ t('lg.mon.geofence') }}</span>
            </div>
          </v-card>
        </v-col>

        <v-col cols="12" lg="5">
          <v-card class="pa-3 fill-height">
            <div class="text-subtitle-1 mb-1">{{ t('lg.mon.alertQueue') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.mon.alertQueueHint') }}</div>

            <div v-if="canHandle && closable.length > 1" class="d-flex align-center flex-wrap ga-2 mb-2">
              <v-checkbox-btn :indeterminate="picked.length > 0 && !allPicked" :model-value="allPicked" @update:model-value="togglePickAll" />
              <span class="text-caption">{{ t('lg.mon.selectAll') }}</span>
              <v-spacer />

              <v-btn
                v-if="picked.length > 0"
                color="primary"
                prepend-icon="mdi-check-all"
                size="small"
                variant="flat"
                @click="bulkDlg = true; bulkErr = ''"
              >{{ t('lg.mon.closeSelected', { n: picked.length }) }}</v-btn>
            </div>

            <div v-if="data.alerts.length === 0" class="text-success d-flex align-center ga-2 pa-4"><v-icon icon="mdi-check-circle-outline" />{{ t('lg.mon.noAlerts') }}</div>

            <div class="mc-alerts">
              <div v-for="a in data.alerts" :key="a.id" class="mc-alert" :class="`mc-alert--${a.severity}`">
                <div class="d-flex align-start ga-2">
                  <v-checkbox-btn v-if="canHandle && closable.length > 1 && a.status !== 'CLOSED'" v-model="picked" density="compact" :value="a.id" />

                  <div class="flex-grow-1 min-w-0">
                    <div class="font-weight-medium">{{ a.title }}</div>

                    <div class="text-caption text-medium-emphasis">
                      {{ [a.plate, a.driver_name].filter(Boolean).join(' · ') }} · {{ hm(a.occurred_at) }}<span v-if="a.status !== 'NEW'"> · {{ t(`lg.mon.status.${a.status}`) }}</span>
                    </div>

                    <v-chip
                      v-if="a.video_url"
                      class="mt-1"
                      color="info"
                      prepend-icon="mdi-video-outline"
                      size="x-small"
                      variant="tonal"
                      @click="playClip(a)"
                    >{{ t('lg.mon.videoAvailable') }}</v-chip>

                    <v-chip v-if="a.detail?.perlu_konfirmasi" class="mt-1 ml-1" size="x-small" variant="outlined">{{ t('lg.mon.needsConfirm') }}</v-chip>
                  </div>

                  <div class="text-end flex-shrink-0">
                    <v-chip :color="SEVERITY_COLOR[a.severity]" size="x-small" variant="flat">{{ sevLabel(a.severity).toUpperCase() }}</v-chip>
                    <div class="text-caption" :class="slaLate(a) ? 'text-error font-weight-bold' : 'text-medium-emphasis'">{{ slaText(a) }}</div>

                    <v-btn
                      class="mt-1"
                      :color="a.severity === 'critical' ? 'warning' : undefined"
                      size="x-small"
                      :variant="a.severity === 'critical' ? 'flat' : 'tonal'"
                      @click="open(a)"
                    >
                      {{ a.status === 'NEW' && canHandle ? t('lg.mon.handle') : t('lg.mon.detail') }}
                    </v-btn>
                  </div>
                </div>
              </div>
            </div>
          </v-card>
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="7">
          <v-card>
            <div class="text-subtitle-1 pa-4 pb-0">{{ t('lg.mon.activeShipments') }} <span class="text-caption text-medium-emphasis">· {{ t('lg.mon.activeShipmentsCount', { n: data.shipments.length }) }}</span></div>

            <v-table density="compact">
              <thead>
                <tr><th>SPJ</th><th>{{ t('driverScoring.col.customer') }}</th><th>{{ t('lg.mon.unitDriver') }}</th><th class="text-end">{{ t('lg.mon.volume') }}</th><th>{{ t('driverScoring.col.status') }}</th><th>ETA</th><th>{{ t('lg.mon.window') }}</th><th /></tr>
              </thead>

              <tbody>
                <tr v-for="s in data.shipments.slice(0, 12)" :key="s.id_dsd">
                  <td><router-link class="text-decoration-none" :to="`/shipments/${s.id_dsd}`">{{ s.no_spj }}</router-link></td>
                  <td>{{ s.customer }}</td>
                  <td>{{ s.plate }} <span class="text-medium-emphasis">· {{ s.driver }}</span></td>
                  <td class="text-end">{{ num(s.volume_l) }} L</td>
                  <td><v-chip :color="shipStatus(s).color" size="x-small" variant="tonal">{{ shipStatus(s).text }}</v-chip></td>
                  <td>{{ hm(s.eta) }}</td>
                  <td>{{ s.window_end ? `s.d. ${s.window_end.slice(0, 5)}` : '—' }}</td>

                  <td class="text-end">
                    <v-btn
                      v-if="canLive && s.plate"
                      color="error"
                      density="comfortable"
                      icon="mdi-video-wireless-outline"
                      :title="t('lg.live.button')"
                      variant="text"
                      @click="openLive(s.plate, s.driver, s.driver_phone, s.no_spj)"
                    />
                  </td>
                </tr>

                <tr v-if="data.shipments.length === 0"><td class="text-medium-emphasis" colspan="8">—</td></tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>

        <v-col cols="12" lg="5">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-2">{{ t('lg.mon.pillarKpi') }}</div>

            <v-row dense>
              <v-col v-for="p in pillars" :key="p.key" cols="6">
                <v-card class="pa-3" variant="tonal">
                  <div class="text-caption text-medium-emphasis d-flex align-center ga-1"><v-icon :icon="p.icon" size="small" />{{ t(`lg.mon.pillar.${p.key}`) }}</div>
                  <div class="text-h5 font-weight-bold">{{ p.main }}</div>
                  <div class="text-caption text-medium-emphasis">{{ p.sub }}</div>
                </v-card>
              </v-col>
            </v-row>
          </v-card>
        </v-col>
      </v-row>
    </template>

    <ClipPlayerDialog
      v-model="clip.show"
      :title="clip.title"
      :url="clip.url"
    />

    <LiveCameraDialog
      v-model="live.show"
      :driver-name="live.driver"
      :driver-phone="live.phone"
      :plate="live.plate"
      :reference="live.reference"
    />

    <v-dialog v-model="bulkDlg" max-width="460">
      <v-card>
        <v-card-title>{{ t('lg.mon.closeSelected', { n: picked.length }) }}</v-card-title>

        <v-card-text>
          <div class="text-body-2 mb-3">{{ t('lg.mon.bulkHint') }}</div>
          <v-textarea v-model="bulkNote" :error-messages="bulkErr" :label="t('lg.mon.note')" rows="2" />
        </v-card-text>

        <v-card-actions>
          <v-btn @click="bulkDlg = false">{{ t('common.cancel') }}</v-btn>
          <v-spacer />
          <v-btn color="primary" :loading="bulkBusy" variant="flat" @click="bulkClose">{{ t('lg.mon.closeAlert') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="dlg" max-width="520">
      <v-card v-if="sel">
        <v-card-title class="d-flex align-center ga-2">
          <v-chip :color="SEVERITY_COLOR[sel.severity]" size="small" variant="flat">{{ sevLabel(sel.severity).toUpperCase() }}</v-chip>{{ sel.title }}
        </v-card-title>

        <v-card-text>
          <div class="text-body-2 mb-2">
            {{ [sel.plate, sel.driver_name].filter(Boolean).join(' · ') }}<br>{{ formatDateTime(sel.occurred_at) }} · {{ t(`lg.mon.status.${sel.status}`) }}
            <span v-if="sel.response_seconds !== null"> · {{ t('lg.mon.responded', { t: mmss(sel.response_seconds) }) }}</span>
          </div>

          <div v-if="sel.detail" class="text-caption text-medium-emphasis mb-2">{{ Object.entries(sel.detail).filter(([, v]) => v !== null && v !== '' && typeof v !== 'object' && !/^https?:\/\//i.test(String(v))).map(([kk, v]) => `${kk}: ${v}`).join(' · ') }}</div>

          <v-btn
            v-if="canLive && sel.plate"
            class="mb-2 mr-1"
            color="error"
            prepend-icon="mdi-video-wireless-outline"
            variant="tonal"
            @click="openLive(sel.plate, sel.driver_name, '', sel.title)"
          >{{ t('lg.live.button') }}</v-btn>

          <v-btn
            v-if="canLive && sel.plate"
            class="mb-2 mr-1"
            prepend-icon="mdi-history"
            :to="{ path: '/video-history', query: { plate: sel.plate, at: sel.occurred_at } }"
            variant="tonal"
          >Riwayat video</v-btn>

          <v-btn
            v-if="sel.video_url"
            class="mb-2"
            color="info"
            prepend-icon="mdi-play-circle-outline"
            variant="tonal"
            @click="playClip(sel)"
          >{{ t('lg.mon.watchVideo') }}</v-btn>

          <v-btn
            v-if="sel.latitude"
            class="mb-2 ml-1"
            :href="`https://www.openstreetmap.org/?mlat=${sel.latitude}&mlon=${sel.longitude}#map=16/${sel.latitude}/${sel.longitude}`"
            prepend-icon="mdi-map-marker-outline"
            rel="noopener"
            target="_blank"
            variant="text"
          >{{ t('driverScoring.openMap') }}</v-btn>

          <div v-if="sel.resolution" class="text-body-2 mb-2"><strong>{{ t('lg.mon.resolution') }}:</strong> {{ sel.resolution }}</div>

          <v-textarea
            v-if="canHandle && sel.status !== 'CLOSED'"
            v-model="note"
            :error-messages="err"
            :label="t('lg.mon.note')"
            rows="2"
          />
        </v-card-text>

        <v-card-actions v-if="canHandle && sel.status !== 'CLOSED'">
          <v-btn @click="dlg = false">{{ t('common.cancel') }}</v-btn>
          <v-spacer />
          <v-btn v-if="sel.status === 'NEW'" :loading="busy" variant="tonal" @click="act('ack')">{{ t('lg.mon.ack') }}</v-btn>
          <v-btn v-if="sel.status !== 'HANDLING'" :loading="busy" variant="tonal" @click="act('handle')">{{ t('lg.mon.startHandling') }}</v-btn>
          <v-btn color="primary" :loading="busy" variant="flat" @click="act('close')">{{ t('lg.mon.closeAlert') }}</v-btn>
        </v-card-actions>

        <v-card-actions v-else><v-spacer /><v-btn @click="dlg = false">{{ t('lg.close') }}</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.mc-map {
  border: 0;
  display: block;
  border-radius: 8px;
  height: 430px;
  width: 100%;
}

.mc-dot {
  border-radius: 50%;
  display: inline-block;
  height: 10px;
  width: 10px;
}

.mc-dot--alert {
  background: #D32F2F;
}

.mc-fence {
  border: 1px dashed #607D8B;
  border-radius: 3px;
  display: inline-block;
  height: 10px;
  width: 14px;
}

.mc-alerts {
  max-height: 400px;
  overflow-y: auto;
}

.mc-alert {
  border-left: 4px solid transparent;
  border-radius: 6px;
  margin-bottom: 8px;
  padding: 8px 10px;
}

.mc-alert--critical {
  background: rgba(var(--v-theme-error), 0.08);
  border-left-color: rgb(var(--v-theme-error));
}

.mc-alert--high {
  background: rgba(var(--v-theme-warning), 0.1);
  border-left-color: rgb(var(--v-theme-warning));
}

.mc-alert--medium {
  background: rgba(var(--v-theme-info), 0.08);
  border-left-color: rgb(var(--v-theme-info));
}

.min-w-0 {
  min-width: 0;
}
</style>
