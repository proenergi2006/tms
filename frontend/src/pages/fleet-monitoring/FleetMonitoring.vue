<script setup>
  import L from 'leaflet'
  import { storeToRefs } from 'pinia'
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useTheme } from 'vuetify'
  import { useFleetPositionsStore } from '@/stores/fleetPositions'
  import { isStalePosition, STALE_POSITION_THRESHOLD_MINUTES } from '@/utils/fleetMonitoring'
  import { statusColor, statusLabel } from '@/utils/status'
  import 'leaflet.markercluster'
  import 'leaflet/dist/leaflet.css'
  import 'leaflet.markercluster/dist/MarkerCluster.css'
  import 'leaflet.markercluster/dist/MarkerCluster.Default.css'

  // Monitoring Live Armada — proxy posisi driver dari OSPOD (repo POD Driver
  // terpisah, lihat App\Modules\FleetMonitoring di backend). Data & polling
  // ada di stores/fleetPositions.js (dipakai bareng badge sidebar di
  // DefaultLayout.vue) — halaman ini cuma mendaftar sebagai "viewer aktif"
  // lewat enterActiveView()/exitActiveView() supaya cadence-nya dipercepat
  // selama dibuka, bukan bikin poller sendiri (dulu dobel dengan badge).
  const { t, locale } = useI18n()

  const fleetPositionsStore = useFleetPositionsStore()
  const { positions, ospodReachable, loadError, loading } = storeToRefs(fleetPositionsStore)
  const search = ref('')

  // Cuma untuk teks yang ditampilkan (mis. "melebihi 80 km/h") — logika
  // deteksi sesungguhnya (is_speeding/is_excessive_driving/stops) sudah
  // dihitung server-side (lihat TmsController di OSPOD), jadi angka ini
  // HARUS disamakan manual kalau konstanta di backend berubah.
  const SPEED_LIMIT_KMH = 80
  const MAX_CONTINUOUS_DRIVING_HOURS = 4
  const MAX_DAILY_DRIVING_HOURS = 8
  const MIN_REST_HOURS_BETWEEN_SHIFTS = 8
  const EXCESSIVE_STOP_MINUTES = 30

  // Hanya yang lolos filter (fase/peringatan/cari) yang digambar di peta.
  const activePositions = computed(() => filteredPositions.value.filter(p => p.status !== 'standby'))

  // -- Fase operasional: kelompok status yang bermakna bagi tim logistik --
  const PHASES = [
    { key: 'menuju_muat', icon: 'mdi-truck-fast-outline', statuses: ['mulai'] },
    { key: 'di_terminal', icon: 'mdi-gas-station-outline', statuses: ['tiba_terminal', 'mulai_loading'] },
    { key: 'menuju_customer', icon: 'mdi-truck-delivery-outline', statuses: ['selesai_muat'] },
    { key: 'di_customer', icon: 'mdi-domain', statuses: ['tiba_customer', 'mulai_bongkar'] },
    { key: 'pulang', icon: 'mdi-backup-restore', statuses: ['selesai', 'perjalanan_pulang'] },
  ]
  const phaseOf = position => PHASES.find(phase => phase.statuses.includes(position.status))?.key ?? null

  // Daftar pelanggaran/risiko satu posisi + bobot. Bobot dipakai untuk
  // mengurutkan "paling perlu perhatian" — angka relatif, bukan standar baku.
  const ISSUES = [
    { key: 'speeding', weight: 3, test: p => p.is_speeding },
    { key: 'excessiveDriving', weight: 3, test: p => p.is_excessive_driving },
    { key: 'excessiveToday', weight: 3, test: p => p.is_excessive_driving_today },
    { key: 'insufficientRest', weight: 3, test: p => p.is_insufficient_rest },
    { key: 'harsh', weight: 2, test: p => p.harsh_driving_events?.length > 0 },
    { key: 'stops', weight: 1, test: p => p.stops?.length > 0 },
    { key: 'night', weight: 1, test: p => p.is_night_driving },
    { key: 'stale', weight: 1, test: p => isStalePosition(p) },
  ]
  const issuesOf = position => ISSUES.filter(issue => issue.test(position))
  const riskScore = position => issuesOf(position).reduce((sum, issue) => sum + issue.weight, 0)

  const phaseFilter = ref('all') // all | <phase key> | standby | alert | stale
  const tab = ref('map')

  function matchesFilter (position) {
    switch (phaseFilter.value) {
      case 'all': { return true }
      case 'standby': { return position.status === 'standby' }
      case 'alert': { return issuesOf(position).some(issue => issue.key !== 'stale' && issue.key !== 'night') }
      case 'stale': { return isStalePosition(position) }
      default: { return phaseOf(position) === phaseFilter.value }
    }
  }

  function toggleFilter (key) {
    phaseFilter.value = phaseFilter.value === key ? 'all' : key
  }

  const kpis = computed(() => {
    const all = positions.value
    const moving = all.filter(p => p.status !== 'standby')

    return {
      active: moving.length,
      standby: all.length - moving.length,
      alert: all.filter(p => issuesOf(p).some(issue => issue.key !== 'stale' && issue.key !== 'night')).length,
      stale: all.filter(p => isStalePosition(p)).length,
      phases: PHASES.map(phase => ({ ...phase, count: all.filter(p => phaseOf(p) === phase.key).length })),
    }
  })

  // -- Analisa --
  function maxTrailSpeed (position) {
    const speeds = (position.trail ?? []).map(point => Number(point.speed_kmh)).filter(value => Number.isFinite(value))

    return speeds.length > 0 ? Math.max(...speeds) : null
  }

  function ageMinutes (position) {
    return position.recorded_at ? Math.max(0, Math.round((Date.now() - new Date(position.recorded_at).getTime()) / 60_000)) : null
  }

  function formatAge (position) {
    const age = ageMinutes(position)
    if (age === null) return '-'
    if (age < 1) return t('fleetMonitoring.justNow')

    return `${formatDuration(age)} ${t('fleetMonitoring.ago')}`
  }

  const analysisRows = computed(() => filteredPositions.value.map(position => {
    const issues = issuesOf(position)

    return {
      raw: position,
      driver: position.driver?.nama ?? '-',
      phone: position.driver?.no_telepon ?? '',
      branch: position.driver?.branch?.name ?? t('fleetMonitoring.noBranch'),
      plate: position.kendaraan_plat ?? '-',
      doNo: position.nomor_do ?? '-',
      status: position.status,
      speed: position.current_speed_kmh === null ? null : Number(position.current_speed_kmh),
      maxSpeed: maxTrailSpeed(position),
      driving: position.driving_minutes === null ? null : Math.round(position.driving_minutes),
      today: position.driving_minutes_today ? Math.round(position.driving_minutes_today) : 0,
      rest: position.rest_hours_before_shift === null ? null : Number(position.rest_hours_before_shift),
      age: ageMinutes(position),
      source: position.source,
      issues,
      score: riskScore(position),
    }
  }))

  const issueLabel = key => t(`fleetMonitoring.issue.${key}`)

  const tableHeaders = computed(() => [
    { title: t('fleetMonitoring.col.risk'), key: 'score', align: 'center' },
    { title: t('fleetMonitoring.col.driver'), key: 'driver' },
    { title: t('fleetMonitoring.col.plate'), key: 'plate' },
    ...(branchSummary.value.length > 1 ? [{ title: t('fleetMonitoring.col.branch'), key: 'branch' }] : []),
    { title: t('fleetMonitoring.shipmentNumber'), key: 'doNo' },
    { title: t('fleetMonitoring.col.status'), key: 'status' },
    { title: t('fleetMonitoring.col.speed'), key: 'speed', align: 'end' },
    { title: t('fleetMonitoring.col.driving'), key: 'driving', align: 'end' },
    { title: t('fleetMonitoring.col.today'), key: 'today', align: 'end' },
    { title: t('fleetMonitoring.col.issues'), key: 'issues', sortable: false },
    { title: t('fleetMonitoring.col.update'), key: 'age', align: 'end' },
  ])

  const issueCounts = computed(() => ISSUES
    .map(issue => ({ key: issue.key, count: positions.value.filter(p => issue.test(p)).length }))
    .filter(item => item.count > 0)
    .toSorted((a, b) => b.count - a.count))

  const branchSummary = computed(() => {
    const map = new Map()
    for (const position of positions.value) {
      const name = position.driver?.branch?.name ?? t('fleetMonitoring.noBranch')
      const row = map.get(name) ?? { name, total: 0, active: 0, alert: 0 }
      row.total++
      if (position.status !== 'standby') row.active++
      if (issuesOf(position).some(issue => issue.key !== 'stale' && issue.key !== 'night')) row.alert++
      map.set(name, row)
    }

    return [...map.values()].toSorted((a, b) => b.total - a.total)
  })

  const theme = useTheme()
  const chartBase = computed(() => {
    const colors = theme.current.value.colors

    return {
      chart: { toolbar: { show: false }, foreColor: colors['on-surface'], fontFamily: 'inherit', background: 'transparent' },
      theme: { mode: theme.current.value.dark ? 'dark' : 'light' },
      grid: { borderColor: colors['on-surface'] + '22', xaxis: { lines: { show: false } } },
      plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '55%' } },
      dataLabels: { enabled: true },
      tooltip: { theme: theme.current.value.dark ? 'dark' : 'light' },
      yaxis: { labels: { maxWidth: 220 } },
    }
  })

  const phaseChart = computed(() => ({
    series: [{ name: t('fleetMonitoring.vehicles'), data: kpis.value.phases.map(p => p.count) }],
    options: {
      ...chartBase.value,
      colors: [theme.current.value.colors.primary],
      xaxis: { categories: kpis.value.phases.map(p => t(`fleetMonitoring.phase.${p.key}`)), labels: { show: false }, axisBorder: { show: false } },
    },
  }))

  const issueChart = computed(() => ({
    series: [{ name: t('fleetMonitoring.vehicles'), data: issueCounts.value.map(i => i.count) }],
    options: {
      ...chartBase.value,
      colors: [theme.current.value.colors.error],
      xaxis: { categories: issueCounts.value.map(i => issueLabel(i.key)), labels: { show: false }, axisBorder: { show: false } },
    },
  }))

  const topRisk = computed(() => [...analysisRows.value].filter(r => r.score > 0).toSorted((a, b) => b.score - a.score).slice(0, 5))

  function exportCsv () {
    const header = ['Driver', 'Telepon', 'Cabang', 'Plat', 'No. DO', 'Status', 'Kecepatan (km/j)', 'Kecepatan maks (km/j)', 'Durasi perjalanan (mnt)', 'Mengemudi hari ini (mnt)', 'Istirahat sebelum shift (j)', 'Risiko', 'Skor', 'Umur data (mnt)', 'Sumber']
    const rows = analysisRows.value.map(r => [
      r.driver, r.phone, r.branch, r.plate, r.doNo, statusLabel(r.status), r.speed ?? '', r.maxSpeed ?? '', r.driving ?? '', r.today, r.rest ?? '',
      r.issues.map(i => issueLabel(i.key)).join('; '), r.score, r.age ?? '', r.source ?? '',
    ])
    const csv = [header, ...rows].map(row => row.map(cell => `"${String(cell).replaceAll('"', '""')}"`).join(',')).join('\r\n')
    const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }))
    const a = document.createElement('a')
    a.href = url
    a.download = `monitoring-armada-${new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-')}.csv`
    a.click()
    URL.revokeObjectURL(url)
  }

  function showOnMap (row) {
    tab.value = 'map'
    nextTick(() => {
      map?.invalidateSize()
      focusDriver(row.raw)
    })
  }

  const kpiCards = computed(() => [
    ...kpis.value.phases.map(p => ({ key: p.key, icon: p.icon, color: 'info', count: p.count, label: t(`fleetMonitoring.phase.${p.key}`) })),
    { key: 'alert', icon: 'mdi-alert-outline', color: 'error', count: kpis.value.alert, label: t('fleetMonitoring.kpi.alert') },
    { key: 'stale', icon: 'mdi-clock-alert-outline', color: 'warning', count: kpis.value.stale, label: t('fleetMonitoring.kpi.stale') },
    { key: 'standby', icon: 'mdi-account-clock-outline', color: 'default', count: kpis.value.standby, label: t('fleetMonitoring.kpi.standby') },
  ])

  const lastRefreshed = computed(() => {
    const times = positions.value.map(p => p.recorded_at).filter(Boolean).toSorted()

    return times.length > 0 ? formatDateTime(times.at(-1)) : null
  })

  // Lihat App\Support\... TmsController::detectExcessiveStops (OSPOD) —
  // likely_app_backgrounded adalah heuristik dari event resumed/paused app,
  // BUKAN bukti pasti (false tidak membuktikan truk benar-benar diam).
  function hasLikelyAppBackgroundedStop (position) {
    return position.stops?.some(stop => stop.likely_app_backgrounded) ?? false
  }

  function stopsHintText (position) {
    let text = t('fleetMonitoring.stopsHint', { count: position.stops.length, minutes: EXCESSIVE_STOP_MINUTES })
    if (hasLikelyAppBackgroundedStop(position)) {
      text += ` (${t('fleetMonitoring.appBackgroundedHint')})`
    }

    return text
  }

  const filteredPositions = computed(() => {
    const query = search.value.trim().toLowerCase()
    const base = positions.value.filter(position => matchesFilter(position))
    if (!query) return base

    return base.filter(position => {
      const haystack = [
        position.driver?.nama,
        position.driver?.no_telepon,
        position.nomor_do,
        position.kendaraan_plat,
        position.driver?.branch?.name,
      ].filter(Boolean).join(' ').toLowerCase()

      return haystack.includes(query)
    })
  })

  // Dikelompokkan per cabang supaya role global (logistik_ho, manajemen —
  // lihat User::GLOBAL_ROLES di backend) yang melihat semua cabang sekaligus
  // tidak menghadapi daftar panjang tanpa struktur. Subheader hanya
  // ditampilkan kalau memang ada >1 cabang di hasil (role branch-scoped
  // biasanya cuma punya satu, jadi tidak perlu subheader yang tidak berguna).
  const groupedPositions = computed(() => {
    const groups = new Map()

    for (const position of filteredPositions.value) {
      const key = position.driver?.branch?.name ?? t('fleetMonitoring.noBranch')
      if (!groups.has(key)) groups.set(key, [])
      groups.get(key).push(position)
    }

    return groups
  })

  const showBranchGroups = computed(() => groupedPositions.value.size > 1)

  function markerThemeColor (status) {
    const color = statusColor(status)

    return color === 'default' ? 'rgb(var(--v-theme-surface-variant))' : `rgb(var(--v-theme-${color}))`
  }

  function formatDateTime (iso) {
    if (!iso) return t('fleetMonitoring.neverUpdated')

    return new Date(iso).toLocaleString(locale.value === 'id' ? 'id-ID' : 'en-US', {
      dateStyle: 'medium',
      timeStyle: 'short',
    })
  }

  function formatDuration (minutes) {
    const hours = Math.floor(minutes / 60)
    const mins = Math.round(minutes % 60)

    return hours > 0 ? `${hours}${t('fleetMonitoring.hourAbbr')} ${mins}${t('fleetMonitoring.minuteAbbr')}` : `${mins}${t('fleetMonitoring.minuteAbbr')}`
  }

  // Satu badge sudut kanan-bawah marker mewakili masalah PALING mendesak
  // (kecepatan sudah dapat perlakuan visual sendiri di marker-nya sendiri,
  // lihat driverIcon) — daripada menumpuk banyak badge kecil di lingkaran
  // 32px yang sama. Urutan prioritas (paling mendesak dulu): kelelahan
  // akumulasi > istirahat kurang > rem/gas mendadak > titik henti > basi.
  // Mengemudi malam TIDAK dapat badge sendiri (murni faktor risiko
  // tambahan, bukan pelanggaran) — tetap ada ikon terpisah di daftar
  // sidebar (lihat template), cuma tidak ikut rebutan satu badge marker.
  function attentionBadge (position) {
    // is_excessive_driving_today didahulukan — kelelahan akumulasi
    // sepanjang hari (lintas beberapa shipment, TERMASUK driver standby
    // yang kelihatan "bebas tugas" tapi sudah nyetir lama sebelumnya)
    // lebih relevan buat dispatcher daripada durasi satu shipment saja.
    if (position.is_excessive_driving_today || position.is_excessive_driving) return 'mdi-timer-alert'
    if (position.is_insufficient_rest) return 'mdi-sleep'
    if (position.harsh_driving_events?.length > 0) return 'mdi-alert-octagon'
    if (position.stops?.length > 0) return 'mdi-map-marker-alert'
    if (isStalePosition(position)) return 'mdi-clock-alert'

    return null
  }

  // -- Leaflet --
  const mapEl = ref(null)
  let map = null
  let markersLayer = null
  let trailsLayer = null
  const markersByDriverId = new Map()
  let hasFittedBounds = false

  function driverIcon (position) {
    const stale = isStalePosition(position)
    const badgeIcon = attentionBadge(position)
    const badge = badgeIcon ? `<span class="fm-marker-badge mdi ${badgeIcon}"></span>` : ''

    return L.divIcon({
      className: 'fm-marker-wrapper',
      html: `
        <div
          class="fm-marker${stale ? ' fm-marker--stale' : ''}${position.is_speeding ? ' fm-marker--speeding' : ''}"
          style="background:${markerThemeColor(position.status)}"
        >
          <span class="mdi mdi-truck"></span>
        </div>
        ${badge}
      `,
      iconSize: [32, 32],
      iconAnchor: [16, 16],
      popupAnchor: [0, -18],
    })
  }

  function popupHtml (position) {
    const driver = position.driver ?? {}
    const stale = isStalePosition(position)

    const speedLine = position.current_speed_kmh === null
      ? ''
      : `<span class="text-caption${position.is_speeding ? ' fm-popup-danger' : ''}">${t('fleetMonitoring.currentSpeed')}: ${Number(position.current_speed_kmh).toFixed(0)} km/h${position.is_speeding ? ` — ${t('fleetMonitoring.speedingHint', { limit: SPEED_LIMIT_KMH })}` : ''}</span><br>`

    const drivingLine = position.driving_minutes === null
      ? ''
      : `<span class="text-caption${position.is_excessive_driving ? ' fm-popup-danger' : ''}">${t('fleetMonitoring.drivingDuration')}: ${formatDuration(position.driving_minutes)}${position.is_excessive_driving ? ` — ${t('fleetMonitoring.excessiveDrivingHint', { hours: MAX_CONTINUOUS_DRIVING_HOURS })}` : ''}</span><br>`

    // Akumulasi lintas SEMUA shipment driver ini HARI INI (beda dari
    // drivingLine di atas yang cuma shipment yang sedang berjalan) —
    // TERSEDIA juga untuk driver standby, lihat App\Http\Controllers\Api\
    // TmsController::cumulativeDrivingMinutesToday di OSPOD.
    const dailyDrivingLine = position.driving_minutes_today
      ? `<span class="text-caption${position.is_excessive_driving_today ? ' fm-popup-danger' : ''}">${t('fleetMonitoring.dailyDrivingDuration')}: ${formatDuration(position.driving_minutes_today)}${position.is_excessive_driving_today ? ` — ${t('fleetMonitoring.excessiveDrivingTodayHint', { hours: MAX_DAILY_DRIVING_HOURS })}` : ''}</span><br>`
      : ''

    const stopsLine = position.stops?.length > 0
      ? `<span class="text-caption fm-popup-warning">${stopsHintText(position)}</span><br>`
      : ''

    const harshEventsLine = position.harsh_driving_events?.length > 0
      ? `<span class="text-caption fm-popup-danger">${t('fleetMonitoring.harshEventsHint', { count: position.harsh_driving_events.length })}</span><br>`
      : ''

    const restLine = position.rest_hours_before_shift === null
      ? ''
      : `<span class="text-caption${position.is_insufficient_rest ? ' fm-popup-danger' : ''}">${t('fleetMonitoring.restHours')}: ${formatDuration(Math.round(position.rest_hours_before_shift * 60))}${position.is_insufficient_rest ? ` — ${t('fleetMonitoring.insufficientRestHint', { hours: MIN_REST_HOURS_BETWEEN_SHIFTS })}` : ''}</span><br>`

    const nightDrivingLine = position.is_night_driving
      ? `<span class="text-caption fm-popup-warning">${t('fleetMonitoring.nightDrivingHint')}</span><br>`
      : ''

    return `
      <div class="fm-popup">
        <strong>${driver.nama ?? '-'}</strong><br>
        ${driver.no_telepon ?? ''}<br>
        ${position.nomor_do ? `${t('fleetMonitoring.shipmentNumber')}: ${position.nomor_do}<br>` : ''}
        ${statusLabel(position.status)}<br>
        ${speedLine}
        ${drivingLine}
        ${dailyDrivingLine}
        ${restLine}
        ${harshEventsLine}
        ${nightDrivingLine}
        ${stopsLine}
        <span class="text-caption${stale ? ' fm-popup-warning' : ''}">${formatDateTime(position.recorded_at)}</span>
        ${stale ? `<br><span class="text-caption fm-popup-warning">${t('fleetMonitoring.staleHint', { minutes: STALE_POSITION_THRESHOLD_MINUTES })}</span>` : ''}
      </div>
    `
  }

  function fitToCoordinates (coordinates) {
    if (coordinates.length === 0) return

    const bounds = coordinates.map(position => [Number(position.latitude), Number(position.longitude)])
    map.fitBounds(bounds, { padding: [32, 32], maxZoom: 13 })
  }

  // Digambar per-segmen (bukan satu polyline utuh) supaya bagian rute yang
  // ngebut bisa disorot merah — trail dibatasi 20 titik (lihat backend), jadi
  // maksimal 19 segmen kecil per driver, masih ringan.
  function renderTrail (position) {
    if (!position.trail || position.trail.length < 2) return

    const normalColor = markerThemeColor(position.status)

    for (let i = 1; i < position.trail.length; i++) {
      const from = position.trail[i - 1]
      const to = position.trail[i]
      const speeding = from.is_speeding || to.is_speeding

      L.polyline(
        [[Number(from.latitude), Number(from.longitude)], [Number(to.latitude), Number(to.longitude)]],
        {
          color: speeding ? 'rgb(var(--v-theme-error))' : normalColor,
          weight: speeding ? 4 : 3,
          opacity: speeding ? 0.85 : 0.6,
          dashArray: speeding ? null : '4 6',
        },
      ).addTo(trailsLayer)
    }
  }

  function renderMarkers () {
    if (!markersLayer) return

    markersLayer.clearLayers()
    trailsLayer.clearLayers()
    markersByDriverId.clear()

    const withCoordinates = activePositions.value.filter(p => p.latitude && p.longitude)

    for (const position of withCoordinates) {
      const marker = L.marker([Number(position.latitude), Number(position.longitude)], {
        icon: driverIcon(position),
      }).bindPopup(popupHtml(position))

      markersLayer.addLayer(marker)

      if (position.driver?.syop_driver_id) {
        markersByDriverId.set(position.driver.syop_driver_id, marker)
      }

      renderTrail(position)
    }

    if (!hasFittedBounds && withCoordinates.length > 0) {
      fitToCoordinates(withCoordinates)
      hasFittedBounds = true
    }
  }

  // Dipakai tombol "Tampilkan Semua" — setelah dispatcher pan/zoom manual,
  // ini satu-satunya cara balik ke tampilan semua driver tanpa reload
  // halaman (fitBounds otomatis di renderMarkers cuma jalan SEKALI, lihat
  // hasFittedBounds, supaya tidak menyentak-nyentak peta tiap 20 detik).
  function recenterMap () {
    fitToCoordinates(activePositions.value.filter(p => p.latitude && p.longitude))
  }

  function focusDriver (position) {
    if (!position.latitude || !position.longitude) return

    const marker = markersByDriverId.get(position.driver?.syop_driver_id)
    map.setView([Number(position.latitude), Number(position.longitude)], 15)

    // Marker bisa "tersembunyi" di dalam sebuah cluster (leaflet.markercluster)
    // kalau zoom saat ini masih rendah — zoomToShowLayer memaksa cluster
    // pecah/zoom sampai marker-nya kelihatan sebelum popup dibuka.
    if (marker) {
      markersLayer.zoomToShowLayer(marker, () => marker.openPopup())
    }
  }

  onMounted(async () => {
    await nextTick()
    // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory function Leaflet, bukan Array#map (false positive heuristik nama method).
    map = L.map(mapEl.value, { center: [-2.5, 118], zoom: 5 })
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap contributors',
      maxZoom: 19,
    }).addTo(map)
    markersLayer = L.markerClusterGroup({ maxClusterRadius: 50 }).addTo(map)
    trailsLayer = L.layerGroup().addTo(map)

    // immediate: true — kalau store sudah punya data dari poller badge
    // sidebar (biasanya sudah, dia jalan sejak login), langsung tampil
    // tanpa menunggu fetch baru.
    watch(activePositions, renderMarkers, { immediate: true })
    watch(phaseFilter, () => {
      hasFittedBounds = false
    }, { flush: 'sync' })
    watch(tab, async value => {
      if (value === 'map') {
        await nextTick()
        map?.invalidateSize()
      }
    })

    fleetPositionsStore.enterActiveView()
  })

  onBeforeUnmount(() => {
    fleetPositionsStore.exitActiveView()
    map?.remove()
  })
</script>

<template>
  <div>
    <div class="d-flex align-center mb-1 flex-wrap ga-2">
      <div>
        <h1 class="text-h5">{{ t('fleetMonitoring.title') }}</h1>
        <div class="text-medium-emphasis text-body-2">{{ t('fleetMonitoring.subtitle') }}</div>
      </div>

      <v-spacer />

      <v-btn :loading="loading" prepend-icon="mdi-refresh" variant="tonal" @click="fleetPositionsStore.refresh">
        {{ t('fleetMonitoring.refresh') }}
      </v-btn>
    </div>

    <div class="text-caption text-medium-emphasis mb-4">{{ t('fleetMonitoring.autoRefreshHint') }} · <strong>{{ kpis.active }}</strong> {{ t('fleetMonitoring.kpi.active') }}<span v-if="lastRefreshed"> · {{ t('fleetMonitoring.newestData') }}: {{ lastRefreshed }}</span></div>

    <v-alert v-if="loadError" class="mb-4" type="error" variant="tonal">
      {{ t('fleetMonitoring.loadError') }}
    </v-alert>

    <v-alert v-if="!ospodReachable" class="mb-4" type="warning" variant="tonal">
      {{ t('fleetMonitoring.unreachable') }}
    </v-alert>

    <v-row class="mb-2" dense>
      <v-col
        v-for="card in kpiCards"
        :key="card.key"
        cols="6"
        md="3"
        sm="4"
      >
        <v-card
          class="fm-kpi"
          :class="{ 'fm-kpi--on': phaseFilter === card.key }"
          :color="phaseFilter === card.key ? 'primary' : undefined"
          :variant="phaseFilter === card.key ? 'tonal' : 'elevated'"
          @click="toggleFilter(card.key)"
        >
          <div class="d-flex align-center pa-3 ga-3">
            <v-avatar :color="card.color" size="40" variant="tonal"><v-icon :icon="card.icon" /></v-avatar>

            <div>
              <div class="text-h5 font-weight-bold">{{ card.count }}</div>
              <div class="text-caption text-medium-emphasis">{{ card.label }}</div>
            </div>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <div v-if="phaseFilter !== 'all'" class="mb-2">
      <v-chip closable color="primary" size="small" @click:close="phaseFilter = 'all'">
        {{ t('fleetMonitoring.filtering') }}: {{ kpiCards.find(c => c.key === phaseFilter)?.label }}
      </v-chip>
    </div>

    <v-tabs v-model="tab" class="mb-3" color="primary">
      <v-tab prepend-icon="mdi-map-outline" value="map">{{ t('fleetMonitoring.tabMap') }}</v-tab>
      <v-tab prepend-icon="mdi-chart-box-outline" value="analysis">{{ t('fleetMonitoring.tabAnalysis') }}</v-tab>
    </v-tabs>

    <div v-show="tab === 'analysis'">
      <v-row>
        <v-col cols="12" md="6">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-1">{{ t('fleetMonitoring.chartPhase') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('fleetMonitoring.chartPhaseHint') }}</div>
            <apexchart height="240" :options="phaseChart.options" :series="phaseChart.series" type="bar" />
          </v-card>
        </v-col>

        <v-col cols="12" md="6">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-1">{{ t('fleetMonitoring.chartIssue') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('fleetMonitoring.chartIssueHint') }}</div>

            <apexchart
              v-if="issueCounts.length > 0"
              height="240"
              :options="issueChart.options"
              :series="issueChart.series"
              type="bar"
            />

            <div v-else class="d-flex align-center justify-center text-success" style="height: 240px">
              <v-icon class="mr-2" icon="mdi-check-circle-outline" />{{ t('fleetMonitoring.noIssues') }}
            </div>
          </v-card>
        </v-col>
      </v-row>

      <v-row>
        <v-col cols="12" :md="branchSummary.length > 1 ? 7 : 12">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-2">{{ t('fleetMonitoring.topRisk') }}</div>
            <div v-if="topRisk.length === 0" class="text-medium-emphasis text-body-2">{{ t('fleetMonitoring.noIssues') }}</div>

            <v-list v-else density="compact" lines="two">
              <v-list-item v-for="row in topRisk" :key="row.raw.id_dsd ?? row.driver" @click="showOnMap(row)">
                <template #prepend>
                  <v-avatar :color="row.score >= 5 ? 'error' : 'warning'" size="32" variant="tonal">{{ row.score }}</v-avatar>
                </template>

                <v-list-item-title>{{ row.driver }} <span class="text-medium-emphasis">· {{ row.plate }}</span></v-list-item-title>
                <v-list-item-subtitle>{{ row.issues.map(i => issueLabel(i.key)).join(', ') }}</v-list-item-subtitle>
              </v-list-item>
            </v-list>
          </v-card>
        </v-col>

        <v-col v-if="branchSummary.length > 1" cols="12" md="5">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-2">{{ t('fleetMonitoring.branchSummary') }}</div>

            <v-table density="compact">
              <thead>
                <tr>
                  <th>{{ t('fleetMonitoring.col.branch') }}</th>
                  <th class="text-end">{{ t('fleetMonitoring.kpi.active') }}</th>
                  <th class="text-end">{{ t('fleetMonitoring.kpi.alert') }}</th>
                </tr>
              </thead>

              <tbody>
                <tr v-for="b in branchSummary" :key="b.name">
                  <td>{{ b.name }}</td>
                  <td class="text-end">{{ b.active }}/{{ b.total }}</td>
                  <td class="text-end" :class="b.alert > 0 ? 'text-error font-weight-bold' : ''">{{ b.alert }}</td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>
      </v-row>

      <v-row>
        <v-col cols="12">
          <v-card>
            <div class="d-flex align-center pa-4 pb-0">
              <div class="text-subtitle-1">{{ t('fleetMonitoring.detailTable') }}</div>
              <v-spacer />

              <v-text-field
                v-model="search"
                class="mr-2"
                clearable
                density="compact"
                hide-details
                max-width="240"
                :placeholder="t('fleetMonitoring.searchPlaceholder')"
                prepend-inner-icon="mdi-magnify"
                single-line
              />

              <v-btn prepend-icon="mdi-file-delimited-outline" variant="tonal" @click="exportCsv">{{ t('fleetMonitoring.exportCsv') }}</v-btn>
            </div>

            <v-data-table
              class="fm-table"
              density="compact"
              :headers="tableHeaders"
              hover
              :items="analysisRows"
              :items-per-page="15"
              :sort-by="[{ key: 'score', order: 'desc' }]"
              @click:row="(_, { item }) => showOnMap(item)"
            >
              <template #item.score="{ item }">
                <v-chip :color="item.score >= 5 ? 'error' : (item.score > 0 ? 'warning' : 'success')" size="small" variant="tonal">{{ item.score }}</v-chip>
              </template>

              <template #item.driver="{ item }">
                <div class="font-weight-medium">{{ item.driver }}</div>
                <div class="text-caption text-medium-emphasis">{{ item.phone }}</div>
              </template>

              <template #item.status="{ item }">
                <v-chip :color="statusColor(item.status)" size="small" variant="tonal">{{ statusLabel(item.status) }}</v-chip>
              </template>

              <template #item.speed="{ item }">
                <span :class="item.raw.is_speeding ? 'text-error font-weight-bold' : ''">{{ item.speed === null ? '-' : Math.round(item.speed) }}</span>
                <div v-if="item.maxSpeed" class="text-caption text-medium-emphasis">max {{ Math.round(item.maxSpeed) }}</div>
              </template>

              <template #item.driving="{ item }">{{ item.driving === null ? '-' : formatDuration(item.driving) }}</template>
              <template #item.today="{ item }">{{ item.today ? formatDuration(item.today) : '-' }}</template>

              <template #item.issues="{ item }">
                <v-chip
                  v-for="i in item.issues"
                  :key="i.key"
                  class="mr-1 my-px"
                  :color="i.weight >= 3 ? 'error' : 'warning'"
                  size="x-small"
                  variant="tonal"
                >{{ issueLabel(i.key) }}</v-chip>
              </template>

              <template #item.age="{ item }">
                <span :class="item.age !== null && item.age > 15 ? 'text-warning' : ''">{{ formatAge(item.raw) }}</span>
                <div class="text-caption text-medium-emphasis">{{ item.source === 'live' ? t('fleetMonitoring.sourceLive') : (item.source ? t('fleetMonitoring.sourceMilestone') : '') }}</div>
              </template>
            </v-data-table>
          </v-card>
        </v-col>
      </v-row>
    </div>

    <v-row v-show="tab === 'map'">
      <v-col cols="12" md="8">
        <v-card class="fm-map-card">
          <div ref="mapEl" class="fm-map" />

          <v-btn
            class="fm-recenter-btn"
            color="surface"
            :disabled="activePositions.filter(p => p.latitude && p.longitude).length === 0"
            icon="mdi-image-filter-center-focus"
            size="small"
            :title="t('fleetMonitoring.recenter')"
            @click="recenterMap"
          />
        </v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card>
          <v-card-title class="text-subtitle-1">{{ t('fleetMonitoring.driverList') }}</v-card-title>

          <v-card-text class="pb-0">
            <v-text-field
              v-model="search"
              clearable
              density="compact"
              hide-details
              :placeholder="t('fleetMonitoring.searchPlaceholder')"
              prepend-inner-icon="mdi-magnify"
              single-line
            />
          </v-card-text>

          <v-divider class="mt-3" />

          <div class="fm-list">
            <v-list v-if="filteredPositions.length > 0" density="compact">
              <template v-for="[branch, items] in groupedPositions" :key="branch">
                <v-list-subheader v-if="showBranchGroups">{{ branch }}</v-list-subheader>

                <v-list-item
                  v-for="position in items"
                  :key="`${position.driver?.syop_driver_id}-${position.id_dsd ?? 'standby'}`"
                  :disabled="!position.latitude || !position.longitude"
                  :title="position.driver?.nama ?? '-'"
                  @click="focusDriver(position)"
                >
                  <template #subtitle>
                    <div>{{ position.driver?.no_telepon }}</div>
                    <div v-if="position.nomor_do">{{ t('fleetMonitoring.shipmentNumber') }}: {{ position.nomor_do }}</div>
                    <div v-if="position.status === 'standby'" class="text-caption">{{ t('fleetMonitoring.standbyHint') }}</div>

                    <div
                      v-else
                      class="text-caption"
                      :class="isStalePosition(position) ? 'text-warning' : ''"
                    >{{ t('fleetMonitoring.lastUpdate') }}: {{ formatDateTime(position.recorded_at) }}</div>

                    <div v-if="position.current_speed_kmh !== null" class="text-caption" :class="position.is_speeding ? 'text-error font-weight-bold' : ''">
                      {{ t('fleetMonitoring.currentSpeed') }}: {{ Number(position.current_speed_kmh).toFixed(0) }} km/h
                    </div>

                    <div v-if="position.driving_minutes !== null" class="text-caption" :class="position.is_excessive_driving ? 'text-error' : ''">
                      {{ t('fleetMonitoring.drivingDuration') }}: {{ formatDuration(position.driving_minutes) }}
                    </div>

                    <div v-if="position.driving_minutes_today" class="text-caption" :class="position.is_excessive_driving_today ? 'text-error font-weight-bold' : ''">
                      {{ t('fleetMonitoring.dailyDrivingDuration') }}: {{ formatDuration(position.driving_minutes_today) }}
                    </div>

                    <div v-if="position.rest_hours_before_shift !== null" class="text-caption" :class="position.is_insufficient_rest ? 'text-error font-weight-bold' : ''">
                      {{ t('fleetMonitoring.restHours') }}: {{ formatDuration(Math.round(position.rest_hours_before_shift * 60)) }}
                    </div>
                  </template>

                  <template #append>
                    <v-tooltip v-if="position.is_speeding" :text="t('fleetMonitoring.speedingHint', { limit: SPEED_LIMIT_KMH })">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="error"
                          icon="mdi-speedometer"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="position.is_excessive_driving" :text="t('fleetMonitoring.excessiveDrivingHint', { hours: MAX_CONTINUOUS_DRIVING_HOURS })">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="error"
                          icon="mdi-timer-alert-outline"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="position.is_excessive_driving_today" :text="t('fleetMonitoring.excessiveDrivingTodayHint', { hours: MAX_DAILY_DRIVING_HOURS })">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="error"
                          icon="mdi-timer-sand-full"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="position.is_insufficient_rest" :text="t('fleetMonitoring.insufficientRestHint', { hours: MIN_REST_HOURS_BETWEEN_SHIFTS })">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="error"
                          icon="mdi-sleep"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="position.harsh_driving_events?.length > 0" :text="t('fleetMonitoring.harshEventsHint', { count: position.harsh_driving_events.length })">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="error"
                          icon="mdi-alert-octagon-outline"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="position.is_night_driving" :text="t('fleetMonitoring.nightDrivingHint')">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="warning"
                          icon="mdi-weather-night"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="position.stops?.length > 0" :text="stopsHintText(position)">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          :color="hasLikelyAppBackgroundedStop(position) ? 'grey' : 'warning'"
                          icon="mdi-map-marker-alert-outline"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-tooltip v-if="isStalePosition(position)" :text="t('fleetMonitoring.staleHint', { minutes: STALE_POSITION_THRESHOLD_MINUTES })">
                      <template #activator="{ props }">
                        <v-icon
                          class="mr-1"
                          color="warning"
                          icon="mdi-clock-alert-outline"
                          size="small"
                          v-bind="props"
                        />
                      </template>
                    </v-tooltip>

                    <v-chip :color="statusColor(position.status)" size="small" variant="tonal">
                      {{ statusLabel(position.status) }}
                    </v-chip>
                  </template>
                </v-list-item>
              </template>
            </v-list>

            <div v-else class="pa-4 text-medium-emphasis">{{ t('fleetMonitoring.noDrivers') }}</div>
          </div>
        </v-card>
      </v-col>
    </v-row>
  </div>
</template>

<style>
.fm-map-card {
  position: relative;
}

.fm-map {
  height: 560px;
  width: 100%;
}

.fm-recenter-btn {
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.3);
  position: absolute;
  right: 12px;
  top: 12px;
  z-index: 1000;
}

.fm-list {
  max-height: 560px;
  overflow-y: auto;
}

.fm-marker-wrapper {
  background: transparent;
  border: none;
  overflow: visible;
}

.fm-marker {
  align-items: center;
  border: 2px solid white;
  border-radius: 50%;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.4);
  color: white;
  display: flex;
  height: 32px;
  justify-content: center;
  width: 32px;
}

.fm-marker--stale {
  border-style: dashed;
  opacity: 0.6;
}

.fm-marker--speeding {
  animation: fm-speeding-pulse 1.4s ease-in-out infinite;
  border-color: rgb(var(--v-theme-error));
  border-width: 3px;
}

@keyframes fm-speeding-pulse {
  0%, 100% {
    box-shadow: 0 0 0 0 rgba(var(--v-theme-error), 0.6);
  }

  50% {
    box-shadow: 0 0 0 6px rgba(var(--v-theme-error), 0);
  }
}

.fm-marker .mdi {
  font-size: 18px;
}

.fm-marker-badge {
  background: rgb(var(--v-theme-warning));
  border: 1px solid white;
  border-radius: 50%;
  bottom: -2px;
  color: white;
  font-size: 11px;
  height: 16px;
  line-height: 16px;
  position: absolute;
  right: -4px;
  text-align: center;
  width: 16px;
}

.fm-popup {
  line-height: 1.4;
}

.fm-popup-warning {
  color: rgb(var(--v-theme-warning));
}

.fm-popup-danger {
  color: rgb(var(--v-theme-error));
}

.fm-kpi {
  cursor: pointer;
  transition: transform 0.12s;
}

.fm-kpi:hover {
  transform: translateY(-2px);
}

.fm-table td,
.fm-table th {
  white-space: nowrap;
}

.fm-table td:nth-last-child(2) {
  min-width: 200px;
  white-space: normal;
}

.fm-table tbody tr {
  cursor: pointer;
}
</style>
