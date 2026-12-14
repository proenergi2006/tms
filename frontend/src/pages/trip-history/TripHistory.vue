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

  function draw (points) {
    ensureMap()
    layer.clearLayers()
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
  onBeforeUnmount(() => map?.remove())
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
.tr-dot { display: inline-block; width: 12px; height: 12px; border-radius: 3px; }
</style>
