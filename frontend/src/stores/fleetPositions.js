import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { fleetMonitoringApi } from '@/api/fleetMonitoring'
import { useAuthStore } from '@/stores/auth'
import { isStalePosition } from '@/utils/fleetMonitoring'

// Cadence 20 detik dipakai selagi halaman Monitoring Live (FleetMonitoring.vue)
// terbuka — dispatcher yang sedang lihat peta butuh data agak segar. 60 detik
// dipakai selagi cuma badge sidebar yang butuh angkanya (halaman tertutup),
// sama seperti store badge lain (sidebarCounts.js). SATU poller ini
// menggantikan dua poller independen yang sebelumnya sama-sama memanggil
// endpoint yang sama (badge sidebar tiap 60 detik + halaman peta tiap 20
// detik) — sekarang cuma ada satu jadwal fetch, dedup lewat `inFlight` kalau
// ada pemicu manual (refresh()) yang kebetulan tumpang tindih dengan tick
// terjadwal.
const ACTIVE_VIEW_POLL_MS = 20_000
const IDLE_POLL_MS = 60_000

export const useFleetPositionsStore = defineStore('fleetPositions', () => {
  const positions = ref([])
  const ospodReachable = ref(true)
  const loadError = ref(false)
  const loading = ref(false)
  const activeViewers = ref(0)

  const staleDriverCount = computed(() => positions.value.filter(position => isStalePosition(position)).length)

  let inFlight = null
  let pollTimer = null
  let started = false

  async function refresh () {
    if (inFlight) {
      return inFlight
    }

    const auth = useAuthStore()
    if (!auth.hasPermission('fleet-monitoring.view')) {
      return
    }

    loading.value = true
    inFlight = (async () => {
      try {
        const { data } = await fleetMonitoringApi.positions()
        positions.value = data.data
        ospodReachable.value = data.ospod_reachable
        loadError.value = false
      } catch {
        loadError.value = true
      } finally {
        loading.value = false
        inFlight = null
      }
    })()

    return inFlight
  }

  function scheduleNext () {
    clearTimeout(pollTimer)
    const delay = activeViewers.value > 0 ? ACTIVE_VIEW_POLL_MS : IDLE_POLL_MS
    pollTimer = setTimeout(async () => {
      await refresh()
      scheduleNext()
    }, delay)
  }

  // Dipanggil sekali oleh DefaultLayout.vue saat mount (badge sidebar selalu
  // butuh angka ini) — inilah satu-satunya sumber polling untuk data posisi
  // driver. FleetMonitoring.vue TIDAK bikin timer sendiri, cuma mendaftar
  // lewat enterActiveView()/exitActiveView() supaya cadence-nya dipercepat
  // selama halaman itu terbuka.
  function startPolling () {
    if (started) {
      return
    }
    started = true
    refresh()
    scheduleNext()
  }

  function enterActiveView () {
    activeViewers.value++
    refresh()
    scheduleNext()
  }

  function exitActiveView () {
    activeViewers.value = Math.max(0, activeViewers.value - 1)
    scheduleNext()
  }

  return {
    positions,
    ospodReachable,
    loadError,
    loading,
    staleDriverCount,
    refresh,
    startPolling,
    enterActiveView,
    exitActiveView,
  }
})
