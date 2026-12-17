<script setup>
  import L from 'leaflet'
  import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { addBaseLayer } from '@/utils/map'
  import 'leaflet/dist/leaflet.css'

  // Riwayat perjalanan: jalur unit dari titik GPS McEasy, diwarnai menurut kecepatan.
  const { t, locale } = useI18n()
  const units = ref([])
  const plate = ref(null)
  const start = ref('')
  const end = ref('')
  const loading = ref(false)
  const message = ref('')
  const result = ref(null)
  const mapEl = ref(null)
  let map = null
  let layer = null

  // Playback: truk bergerak menyusuri jalur (interpolasi menurut waktu), untuk review tim HO.
  const playing = ref(false)
  const progress = ref(0) // 0..1000
  const rate = ref(4)
  const follow = ref(true)
  const rates = [1, 2, 4, 8, 16]
  const BASE_MS = 60_000 // satu perjalanan penuh diputar dalam 60 detik pada 1x
  let pts = []
  let truck = null
  let covered = null
  let raf = 0
  let lastTs = 0
  const now = ref(null)

  const stats = computed(() => result.value?.stats)
  const hm = iso => (iso ? new Date(iso).toLocaleString(locale.value === 'en' ? 'en-US' : 'id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '-')
  const duration = m => (m === null || m === undefined ? '-' : `${Math.floor(m / 60)} ${t('tripHistory.hourShort')} ${m % 60} ${t('tripHistory.minShort')}`)
  function speedColor (s) {
    if (s === null || s < 1) return '#9E9E9E'
    if (s < 40) return '#43A047'

    return s < 80 ? '#FB8C00' : '#D32F2F'
  }

  function local (date) {
    const p = n => String(n).padStart(2, '0')

    return `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}T${p(date.getHours())}:${p(date.getMinutes())}`
  }

  function ensureMap () {
    if (map || !mapEl.value) return
    // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory Leaflet, bukan Array#map.
    map = L.map(mapEl.value, { center: [-2.5, 118], zoom: 5 })
    addBaseLayer(map, null)
    layer = L.layerGroup().addTo(map)
  }

  function stopPlayback () {
    cancelAnimationFrame(raf)
    playing.value = false
    lastTs = 0
  }

  function truckIcon () {
    return L.divIcon({
      className: '',
      iconSize: [44, 44],
      iconAnchor: [22, 22],
      html: '<div class="tr-truck"><i class="mdi mdi-tanker-truck"></i></div>',
    })
  }

  // Posisi pada fraksi waktu f (0..1): interpolasi linear antar dua titik GPS.
  function at (f) {
    const t0 = pts[0].t
    const target = t0 + f * (pts.at(-1).t - t0)
    let lo = 0
    let hi = pts.length - 1
    while (hi - lo > 1) {
      const mid = (lo + hi) >> 1
      if (pts[mid].t <= target) lo = mid
      else hi = mid
    }
    const a = pts[lo]
    const b = pts[hi]
    const k = b.t === a.t ? 0 : Math.min(1, Math.max(0, (target - a.t) / (b.t - a.t)))

    return { lat: a.lat + (b.lat - a.lat) * k, lng: a.lng + (b.lng - a.lng) * k, speed: b.speed, time: target, index: lo, address: b.address }
  }

  function render () {
    if (pts.length === 0 || !truck) return
    const c = at(progress.value / 1000)
    truck.setLatLng([c.lat, c.lng])
    covered.setLatLngs([...pts.slice(0, c.index + 1).map(p => [p.lat, p.lng]), [c.lat, c.lng]])
    now.value = c
    if (follow.value && !map.getBounds().pad(-0.2).contains([c.lat, c.lng])) map.panTo([c.lat, c.lng], { animate: true, duration: 0.4 })
  }

  function tick (ts) {
    if (!playing.value) return
    if (lastTs) progress.value = Math.min(1000, progress.value + ((ts - lastTs) * rate.value / BASE_MS) * 1000)
    lastTs = ts
    render()
    if (progress.value >= 1000) {
      stopPlayback()

      return
    }
    raf = requestAnimationFrame(tick)
  }

  function togglePlay () {
    if (pts.length < 2) return
    if (playing.value) {
      stopPlayback()

      return
    }
    if (progress.value >= 1000) progress.value = 0
    playing.value = true
    lastTs = 0
    raf = requestAnimationFrame(tick)
  }

  function restart () {
    stopPlayback()
    progress.value = 0
    render()
  }

  function seek (v) {
    // Slider membulatkan nilai ke step dan bisa memancarkan update saat progress diubah dari kode;
    // tanpa penjaga ini progress terseret kembali ke nilai bulat dan truk macet pada kecepatan 1x.
    if (Math.abs(v - progress.value) < 2) return
    progress.value = v
    lastTs = 0
    render()
  }

  function setupPlayback (points) {
    stopPlayback()
    pts = points.map(p => ({ ...p, t: new Date(p.time).getTime() })).filter(p => !Number.isNaN(p.t))
    // Cadangan: bila stempel waktu titik kosong/sama semua, putar menurut urutan titik.
    if (pts.length > 1 && pts.at(-1).t - pts[0].t <= 0) pts = pts.map((p, i) => ({ ...p, t: i * 1000 }))
    progress.value = 0
    now.value = null
    if (pts.length < 2) return
    covered = L.polyline([], { color: '#1A237E', weight: 3, opacity: 0.9, dashArray: '2 7' }).addTo(layer)
    truck = L.marker([pts[0].lat, pts[0].lng], { icon: truckIcon(), zIndexOffset: 1000, interactive: false }).addTo(layer)
    render()
  }

  function draw (points) {
    ensureMap()
    layer.clearLayers()
    truck = null
    covered = null
    stopPlayback()
    pts = []
    now.value = null
    if (points.length === 0) return
    for (let i = 1; i < points.length; i++) {
      const a = points[i - 1]
      const b = points[i]
      L.polyline([[a.lat, a.lng], [b.lat, b.lng]], { color: speedColor(b.speed), weight: 5, opacity: 0.9 })
        .bindTooltip(`${hm(b.time)} · ${Math.round(b.speed ?? 0)} ${t('tripHistory.kmh')}${b.address ? `<br>${b.address}` : ''}`, { sticky: true })
        .addTo(layer)
    }
    const first = points[0]
    const last = points.at(-1)
    L.circleMarker([first.lat, first.lng], { radius: 9, color: '#fff', weight: 2, fillColor: '#43A047', fillOpacity: 1 }).bindTooltip(`${t('tripHistory.started')} · ${hm(first.time)}`).addTo(layer)
    L.circleMarker([last.lat, last.lng], { radius: 9, color: '#fff', weight: 2, fillColor: '#D32F2F', fillOpacity: 1 }).bindTooltip(`${t('tripHistory.finished')} · ${hm(last.time)}`).addTo(layer)
    map.fitBounds(points.map(p => [p.lat, p.lng]), { padding: [30, 30] })
    nextTick(() => map.invalidateSize())
    setupPlayback(points)
  }

  async function show () {
    if (!plate.value || !start.value || !end.value) return
    loading.value = true
    message.value = ''
    try {
      const { data } = await logisticsApi.trail({
        plate: plate.value,
        start: new Date(start.value).toISOString(),
        end: new Date(end.value).toISOString(),
      })
      result.value = data.data
      if (!data.data.available) {
        message.value = t('tripHistory.unavailable')
      } else if (data.data.points.length === 0) {
        message.value = t('tripHistory.noPoints')
      }
      draw(data.data.points)
    } catch (error) {
      message.value = error.response?.data?.message ?? error.response?.data?.errors?.end?.[0] ?? t('tripHistory.loadFailed')
    } finally {
      loading.value = false
    }
  }

  onMounted(async () => {
    const now = new Date()
    end.value = local(now)
    start.value = local(new Date(now.getFullYear(), now.getMonth(), now.getDate()))
    try {
      units.value = (await logisticsApi.trailUnits()).data.data
    } catch {
      units.value = []
    }
    ensureMap()
  })
  onBeforeUnmount(() => {
    stopPlayback()
    map?.remove()
  })
</script>

<template>
  <div>
    <h2 class="text-h5 mb-1">{{ t('tripHistory.title') }}</h2>
    <p class="text-medium-emphasis mb-4">{{ t('tripHistory.subtitle') }}</p>

    <v-card class="pa-4 mb-4">
      <v-row dense>
        <v-col cols="12" md="3">
          <v-autocomplete
            v-model="plate"
            hide-details
            :items="units"
            :label="t('tripHistory.unit')"
          />
        </v-col>

        <v-col cols="6" md="3">
          <v-text-field
            v-model="start"
            hide-details
            :label="t('tripHistory.start')"
            type="datetime-local"
          />
        </v-col>

        <v-col cols="6" md="3">
          <v-text-field
            v-model="end"
            hide-details
            :label="t('tripHistory.end')"
            type="datetime-local"
          />
        </v-col>

        <v-col cols="12" md="3">
          <v-btn
            block
            color="primary"
            :disabled="!plate || !start || !end"
            :loading="loading"
            prepend-icon="mdi-map-marker-path"
            @click="show"
          >{{ t('tripHistory.show') }}</v-btn>
        </v-col>
      </v-row>
    </v-card>

    <v-alert
      v-if="message"
      class="mb-4"
      type="warning"
      variant="tonal"
    >{{ message }}</v-alert>

    <v-row v-if="stats && stats.count > 0" class="mb-2" dense>
      <v-col cols="6" md="3"><v-card class="pa-3"><div class="text-caption">{{ t('tripHistory.distance') }}</div><div class="text-h6">{{ stats.distance_km }} km</div></v-card></v-col>
      <v-col cols="6" md="3"><v-card class="pa-3"><div class="text-caption">{{ t('tripHistory.duration') }}</div><div class="text-h6">{{ duration(stats.duration_minutes) }}</div></v-card></v-col>
      <v-col cols="6" md="3"><v-card class="pa-3"><div class="text-caption">{{ t('tripHistory.maxSpeed') }}</div><div class="text-h6">{{ Math.round(stats.max_speed ?? 0) }} {{ t('tripHistory.kmh') }}</div></v-card></v-col>
      <v-col cols="6" md="3"><v-card class="pa-3"><div class="text-caption">{{ t('tripHistory.time') }}</div><div class="text-body-2">{{ hm(stats.started_at) }} → {{ hm(stats.ended_at) }}</div></v-card></v-col>
    </v-row>

    <v-card class="pa-3">
      <div ref="mapEl" class="tr-map" />

      <div v-if="now" class="tr-player mt-3 pa-3 rounded-lg">
        <div class="d-flex align-center flex-wrap ga-3">
          <v-btn
            color="primary"
            :icon="playing ? 'mdi-pause' : 'mdi-play'"
            size="small"
            :title="playing ? t('tripHistory.pause') : t('tripHistory.play')"
            @click="togglePlay"
          />

          <v-btn
            icon="mdi-restart"
            size="small"
            :title="t('tripHistory.restart')"
            variant="tonal"
            @click="restart"
          />

          <v-btn-toggle
            v-model="rate"
            color="primary"
            density="compact"
            divided
            mandatory
            variant="outlined"
          >
            <v-btn v-for="r in rates" :key="r" size="small" :value="r">{{ r }}x</v-btn>
          </v-btn-toggle>

          <v-switch
            v-model="follow"
            class="ms-2"
            color="primary"
            density="compact"
            hide-details
            :label="t('tripHistory.follow')"
          />

          <v-spacer />

          <div class="text-body-2 text-end">
            <div class="font-weight-medium">{{ hm(new Date(now.time).toISOString()) }} · {{ Math.round(now.speed ?? 0) }} {{ t('tripHistory.kmh') }}</div>
            <div v-if="now.address" class="text-caption text-medium-emphasis">{{ now.address }}</div>
          </div>
        </div>

        <v-slider
          class="mt-2"
          color="primary"
          hide-details
          max="1000"
          min="0"
          :model-value="progress"
          step="0"
          :thumb-label="false"
          @update:model-value="seek"
        />
      </div>

      <div class="d-flex flex-wrap ga-4 mt-2 text-caption">
        <span class="d-flex align-center ga-1"><span class="tr-dot" style="background:#9E9E9E" />{{ t('tripHistory.legendStop') }}</span>
        <span class="d-flex align-center ga-1"><span class="tr-dot" style="background:#43A047" />&lt; 40 {{ t('tripHistory.kmh') }}</span>
        <span class="d-flex align-center ga-1"><span class="tr-dot" style="background:#FB8C00" />40–80 {{ t('tripHistory.kmh') }}</span>
        <span class="d-flex align-center ga-1"><span class="tr-dot" style="background:#D32F2F" />&gt; 80 {{ t('tripHistory.kmh') }}</span>
      </div>
    </v-card>
  </div>
</template>

<style scoped>
.tr-map { height: 560px; width: 100%; border-radius: 8px; }
.tr-player { background: rgba(var(--v-theme-on-surface), 0.04); }
.tr-dot { display: inline-block; width: 12px; height: 12px; border-radius: 3px; }
:global(.tr-truck) {
  width: 44px; height: 44px; border-radius: 50%; background: #1A237E; border: 3px solid #fff;
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.5); display: flex; align-items: center; justify-content: center;
}
:global(.tr-truck i) { color: #fff; font-size: 26px; line-height: 1; }
</style>
