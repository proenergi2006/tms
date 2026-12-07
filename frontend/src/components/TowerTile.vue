<script setup>
  import L from 'leaflet'
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import MiniStream from '@/components/MiniStream.vue'
  import { PHASE_COLOR } from '@/utils/charts'
  import 'leaflet/dist/leaflet.css'

  // Satu "layar" pengiriman di Control Tower: identitas trip, peta/kamera, tahap perjalanan, ETA, alert.
  const props = defineProps({
    s: { type: Object, required: true },
    unit: { type: Object, default: null },
    alerts: { type: Array, default: () => [] },
    cam: { type: Boolean, default: false },
    canCamera: { type: Boolean, default: false },
  })
  const emit = defineEmits(['toggle-cam', 'live', 'detail'])
  const { t } = useI18n()

  const STAGES = ['mulai', 'tiba_terminal', 'mulai_loading', 'selesai_muat', 'tiba_customer', 'mulai_bongkar', 'selesai', 'sampai_pool']
  const stage = computed(() => Math.max(0, STAGES.indexOf(props.s.status) + 1) || (props.s.status === 'perjalanan_pulang' ? 7 : 1))
  const top = computed(() => props.alerts.toSorted((a, b) => ['critical', 'high', 'medium', 'low'].indexOf(a.severity) - ['critical', 'high', 'medium', 'low'].indexOf(b.severity))[0] ?? null)
  function levelOf () {
    if (top.value?.severity === 'critical') {
      return 'crit'
    }
    if (top.value) {
      return 'warn'
    }

    return props.s.late_minutes ? 'late' : 'ok'
  }
  const level = computed(levelOf)
  const hm = iso => (iso ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : '—')
  const late = m => (m >= 60 ? `${Math.floor(m / 60)}j ${m % 60}m` : `${m} mnt`)
  const channel = ref(0)

  const mapEl = ref(null)
  let map = null
  let marker = null
  function draw () {
    if (!props.unit || !mapEl.value || props.cam) {
      return
    }
    const ll = [props.unit.lat, props.unit.lng]
    if (map) {
      map.setView(ll)
      marker.setLatLng(ll)
    } else {
      // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory Leaflet.
      map = L.map(mapEl.value, { center: ll, zoom: 12, zoomControl: false, attributionControl: false, dragging: false, scrollWheelZoom: false, doubleClickZoom: false, boxZoom: false, keyboard: false, touchZoom: false })
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 18 }).addTo(map)
      marker = L.circleMarker(ll, { radius: 8, color: '#fff', weight: 2, fillColor: PHASE_COLOR[props.unit.phase] ?? '#1E88E5', fillOpacity: 1 }).addTo(map)
    }
  }
  onMounted(draw)
  watch(() => [props.unit?.lat, props.unit?.lng], draw)
  watch(() => props.cam, v => {
    if (v) {
      map?.remove()
      map = null
      marker = null
    } else {
      setTimeout(draw, 50)
    }
  })
  onBeforeUnmount(() => map?.remove())
</script>

<template>
  <div class="tt" :class="`tt-${level}`">
    <div class="tt-head">
      <div class="tt-id">
        <b>{{ s.no_spj }}</b>
        <span>{{ s.plate }} · {{ s.driver ?? '—' }}</span>
      </div>

      <div class="tt-actions">
        <v-btn
          v-if="canCamera"
          :color="cam ? 'error' : undefined"
          density="comfortable"
          :icon="cam ? 'mdi-map-outline' : 'mdi-video-outline'"
          size="small"
          :title="cam ? t('lg.tower.showMap') : t('lg.tower.showCam')"
          variant="text"
          @click="emit('toggle-cam')"
        />

        <v-btn
          density="comfortable"
          icon="mdi-open-in-new"
          size="small"
          :title="t('lg.tower.detail')"
          variant="text"
          @click="emit('detail')"
        />
      </div>
    </div>

    <div class="tt-view">
      <MiniStream v-if="cam" :channel="channel" :plate="s.plate" />

      <template v-else>
        <div v-if="unit" ref="mapEl" class="tt-map" />
        <div v-else class="tt-nomap"><v-icon icon="mdi-map-marker-off-outline" size="26" /><div>{{ t('lg.tower.noPosition') }}</div></div>
      </template>

      <div v-if="cam" class="tt-ch">
        <v-btn-toggle v-model="channel" density="compact" mandatory variant="flat">
          <v-btn size="x-small" :value="0">{{ t('lg.tower.chRoad') }}</v-btn>
          <v-btn size="x-small" :value="1">DMS</v-btn>
        </v-btn-toggle>
      </div>

      <div v-if="unit?.speed != null" class="tt-speed">{{ Math.round(unit.speed) }}<small> km/j</small></div>
    </div>

    <div v-if="top" class="tt-alert">
      <v-icon icon="mdi-alert-octagon-outline" size="16" />
      <span class="text-truncate">{{ top.title }}</span>

      <v-chip
        v-if="alerts.length > 1"
        color="error"
        size="x-small"
        variant="flat"
      >+{{ alerts.length - 1 }}</v-chip>
    </div>

    <div class="tt-steps" :title="t('lg.tower.stage', { n: stage, m: 8 })">
      <i v-for="n in 8" :key="n" :class="{ on: n <= stage, now: n === stage }" />
    </div>

    <div class="tt-foot">
      <div class="tt-cust text-truncate">{{ s.customer }}</div>

      <div class="tt-meta">
        <span>ETA {{ hm(s.eta) }}</span>

        <v-chip
          v-if="s.late_minutes"
          color="warning"
          size="x-small"
          variant="flat"
        >+{{ late(s.late_minutes) }}</v-chip>

        <v-chip
          v-else
          color="success"
          size="x-small"
          variant="tonal"
        >{{ t('lg.mon.shipOnTime') }}</v-chip>
      </div>

      <v-btn
        v-if="canCamera"
        block
        class="mt-1"
        color="error"
        prepend-icon="mdi-video-wireless-outline"
        size="x-small"
        variant="tonal"
        @click="emit('live')"
      >{{ t('lg.tower.liveTalk') }}</v-btn>
    </div>
  </div>
</template>

<style scoped>
.tt { display: flex; flex-direction: column; background: #111b2e; border: 2px solid #1f2d4a; border-radius: 10px; overflow: hidden; color: #e2e8f0; min-height: 0; }
.tt-ok { border-color: #1f2d4a; } .tt-late { border-color: #d97706; }
.tt-crit { border-color: #d32f2f; animation: tt-pulse 1.4s ease-in-out infinite; }
.tt-warn { border-color: #f57c00; }
@keyframes tt-pulse { 0%,100% { box-shadow: 0 0 0 0 rgba(211,47,47,.55); } 50% { box-shadow: 0 0 14px 2px rgba(211,47,47,.55); } }
.tt-head { display: flex; align-items: center; justify-content: space-between; padding: 4px 6px 2px 10px; }
.tt-id { display: flex; flex-direction: column; line-height: 1.2; min-width: 0; }
.tt-id b { font-size: 13px; color: #fff; } .tt-id span { font-size: 11px; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tt-actions { display: flex; flex-shrink: 0; }
.tt-view { position: relative; flex: 1 1 0; min-height: 90px; background: #0b1220; }
.tt-map { position: absolute; inset: 0; }
.tt-nomap { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; color: #64748b; font-size: 12px; gap: 4px; }
.tt-speed { position: absolute; right: 6px; bottom: 6px; z-index: 500; background: rgba(11,18,32,.82); color: #fff; font-weight: 800; font-size: 15px; padding: 1px 8px; border-radius: 6px; }
.tt-speed small { font-weight: 400; font-size: 10px; color: #94a3b8; }
.tt-ch { position: absolute; right: 6px; top: 6px; z-index: 5; }
.tt-alert { display: flex; align-items: center; gap: 6px; background: #4a1414; color: #fecaca; font-size: 11.5px; padding: 3px 8px; }
.tt-steps { display: flex; gap: 3px; padding: 5px 10px 0; }
.tt-steps i { flex: 1; height: 4px; border-radius: 2px; background: #243553; } .tt-steps i.on { background: #43a047; } .tt-steps i.now { background: #ffb300; }
.tt-foot { padding: 4px 10px 8px; }
.tt-cust { font-size: 12px; font-weight: 600; color: #cbd5e1; }
.tt-meta { display: flex; align-items: center; gap: 6px; font-size: 11.5px; color: #94a3b8; }
</style>
