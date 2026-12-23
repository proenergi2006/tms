<script setup>
  import L from 'leaflet'
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { PHASE_COLOR } from '@/utils/charts'
  import { addBaseLayer, drawMcEasyGeofences, vehicleIcon } from '@/utils/map'
  import 'leaflet/dist/leaflet.css'

  // Peta seluruh unit + geofence, sama dengan peta di Monitoring Center.
  const props = defineProps({
    units: { type: Array, default: () => [] },
    alerts: { type: Array, default: () => [] },
    geofences: { type: Array, default: () => [] },
    height: { type: String, default: '360px' },
    googleKey: { type: String, default: null },
    // Halaman publik (tautan berbagi) tidak boleh memanggil API ber-login: geofence McEasy dikirim lewat prop.
    fetchMceasy: { type: Boolean, default: true },
    mceasyFences: { type: Array, default: () => [] },
  })
  const { t } = useI18n()

  const mapEl = ref(null)
  let map = null
  let layer = null
  let observer = null
  let fitted = false
  const markers = new Map()
  const mcFences = ref([])
  const query = ref('')
  const matches = computed(() => {
    const q = query.value.trim().toLowerCase()
    if (!q) return []

    return props.units.filter(u => `${u.plate} ${u.driver ?? ''}`.toLowerCase().includes(q)).slice(0, 8)
  })

  function focusUnit (u) {
    const m = markers.get(u.plate)
    if (!m) return
    map.setView([u.lat, u.lng], Math.max(map.getZoom(), 15))
    m.openPopup()
    query.value = ''
  }

  function draw () {
    if (!map) return
    layer.clearLayers()
    markers.clear()
    const alertPlates = new Set(props.alerts.filter(a => a.severity === 'critical' && a.plate).map(a => a.plate))
    for (const g of props.geofences) {
      L.circle([g.latitude, g.longitude], { radius: g.radius_m, color: '#607D8B', weight: 1, dashArray: '4 4', fillOpacity: 0.06 }).bindTooltip(g.name).addTo(layer)
    }
    drawMcEasyGeofences(layer, props.fetchMceasy ? mcFences.value : props.mceasyFences)
    const sensorLines = u => {
      const lines = []
      if (u.fuel_l != null) {
        const pct = u.fuel_cap ? ` (${Math.round(u.fuel_l / u.fuel_cap * 100)}%)` : ''
        lines.push(`${t('unitMap.fuel')}: ${Math.round(u.fuel_l)} L${pct}`)
      }
      if (u.dev_signal != null || u.dev_battery != null) {
        const parts = []
        if (u.dev_signal != null) parts.push(`${t('unitMap.signal')} ${u.dev_signal}`)
        if (u.dev_battery != null) parts.push(`${t('unitMap.battery')} ${u.dev_battery}`)
        lines.push(`${t('unitMap.device')}: ${parts.join(', ')}`)
      }
      return lines.map(l => `<br>${l}`).join('')
    }
    for (const u of props.units) {
      const critical = alertPlates.has(u.plate)
      const marker = L.marker([u.lat, u.lng], { icon: vehicleIcon(PHASE_COLOR[u.phase], critical) })
        .bindPopup(`<strong>${u.plate}</strong><br>${u.driver ?? ''}<br>${t(`lg.mon.phase.${u.phase}`)}${u.speed ? ` · ${Math.round(u.speed)} km/j` : ''}${sensorLines(u)}<br><span style="opacity:.6">${u.source === 'gps' ? 'GPS' : 'HP driver'}</span>`)
        .addTo(layer)
      markers.set(u.plate, marker)
    }
    if (!fitted && props.units.length > 0) {
      map.fitBounds(props.units.map(u => [u.lat, u.lng]), { padding: [30, 30], maxZoom: 12 })
      fitted = true
    }
  }

  onMounted(async () => {
    // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory Leaflet.
    map = L.map(mapEl.value, { center: [-2.5, 118], zoom: 5 })
    addBaseLayer(map, props.googleKey)
    layer = L.layerGroup().addTo(map)
    // Ukuran berubah saat masuk/keluar layar penuh.
    observer = new ResizeObserver(() => map.invalidateSize())
    observer.observe(mapEl.value)
    await nextTick()
    map.invalidateSize()
    draw()
    if (!props.fetchMceasy) return
    try {
      mcFences.value = (await logisticsApi.mceasyGeofences()).data.data.items ?? []
      draw()
    } catch {
      mcFences.value = []
    }
  })
  onBeforeUnmount(() => {
    observer?.disconnect()
    map?.remove()
    map = null
  })
  watch(() => [props.units, props.alerts, props.mceasyFences], draw)
</script>

<template>
  <div class="unit-map-wrap" :style="{ height }">
    <div ref="mapEl" class="unit-map" />

    <div class="unit-search">
      <v-text-field
        v-model="query"
        bg-color="white"
        clearable
        density="compact"
        hide-details
        :label="t('unitMap.search')"
        prepend-inner-icon="mdi-magnify"
        variant="solo"
      />

      <v-list v-if="matches.length > 0" class="unit-search__list" density="compact" elevation="4">
        <v-list-item
          v-for="u in matches"
          :key="u.plate"
          :subtitle="u.driver || '-'"
          :title="u.plate"
          @click="focusUnit(u)"
        />
      </v-list>

      <div v-else-if="query && query.trim()" class="unit-search__empty">{{ t('unitMap.none') }}</div>
    </div>
  </div>
</template>

<style scoped>
.unit-map-wrap { position: relative; z-index: 0; }
.unit-map { width: 100%; height: 100%; border-radius: 10px; overflow: hidden; position: relative; z-index: 0; }
.unit-search { position: absolute; top: 10px; right: 10px; z-index: 500; width: 250px; }
.unit-search__list { margin-top: 4px; border-radius: 8px; }
.unit-search__empty { margin-top: 4px; padding: 6px 10px; background: #fff; color: #666; border-radius: 8px; font-size: 12px; }
</style>
