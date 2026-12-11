<script setup>
  import L from 'leaflet'
  import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { PHASE_COLOR } from '@/utils/charts'
  import 'leaflet/dist/leaflet.css'

  // Peta seluruh unit + geofence, sama dengan peta di Monitoring Center.
  const props = defineProps({
    units: { type: Array, default: () => [] },
    alerts: { type: Array, default: () => [] },
    geofences: { type: Array, default: () => [] },
    height: { type: String, default: '360px' },
  })
  const { t } = useI18n()

  const mapEl = ref(null)
  let map = null
  let layer = null
  let observer = null
  let fitted = false

  function draw () {
    if (!map) return
    layer.clearLayers()
    const alertPlates = new Set(props.alerts.filter(a => a.severity === 'critical' && a.plate).map(a => a.plate))
    for (const g of props.geofences) {
      L.circle([g.latitude, g.longitude], { radius: g.radius_m, color: '#607D8B', weight: 1, dashArray: '4 4', fillOpacity: 0.06 }).bindTooltip(g.name).addTo(layer)
    }
    for (const u of props.units) {
      const critical = alertPlates.has(u.plate)
      L.circleMarker([u.lat, u.lng], { radius: critical ? 9 : 6, color: critical ? '#D32F2F' : '#fff', weight: critical ? 3 : 1, fillColor: PHASE_COLOR[u.phase], fillOpacity: 0.95 })
        .bindPopup(`<strong>${u.plate}</strong><br>${u.driver ?? ''}<br>${t(`lg.mon.phase.${u.phase}`)}${u.speed ? ` · ${Math.round(u.speed)} km/j` : ''}<br><span style="opacity:.6">${u.source === 'gps' ? 'GPS' : 'HP driver'}</span>`)
        .addTo(layer)
    }
    if (!fitted && props.units.length > 0) {
      map.fitBounds(props.units.map(u => [u.lat, u.lng]), { padding: [30, 30], maxZoom: 12 })
      fitted = true
    }
  }

  onMounted(async () => {
    // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory Leaflet.
    map = L.map(mapEl.value, { center: [-2.5, 118], zoom: 5 })
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap', maxZoom: 19 }).addTo(map)
    layer = L.layerGroup().addTo(map)
    // Ukuran berubah saat masuk/keluar layar penuh.
    observer = new ResizeObserver(() => map.invalidateSize())
    observer.observe(mapEl.value)
    await nextTick()
    map.invalidateSize()
    draw()
  })
  onBeforeUnmount(() => {
    observer?.disconnect()
    map?.remove()
    map = null
  })
  watch(() => [props.units, props.alerts], draw)
</script>

<template>
  <div ref="mapEl" class="unit-map" :style="{ height }" />
</template>

<style scoped>
.unit-map { width: 100%; border-radius: 10px; overflow: hidden; position: relative; z-index: 0; }
</style>
