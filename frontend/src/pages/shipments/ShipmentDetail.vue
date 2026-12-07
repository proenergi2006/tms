<script setup>
  import L from 'leaflet'
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute, useRouter } from 'vue-router'
  import { shipmentApi } from '@/api/shipment'
  import LiveCameraDialog from '@/components/LiveCameraDialog.vue'
  import P2hDetailCard from '@/components/P2hDetailCard.vue'
  import StatusChip from '@/components/StatusChip.vue'
  import { useAuthStore } from '@/stores/auth'
  import { formatDate, formatDateTime, formatDuration } from '@/utils/format'
  import { downloadShipmentPdf } from '@/utils/shipmentPdf'
  import 'leaflet/dist/leaflet.css'

  // Detail Pengiriman — proxy OSPOD (repo terpisah, lihat
  // App\Modules\Shipment). Bentuk data PERSIS sama dengan kontrak JSON
  // ShipmentResource di OSPOD (dipakai juga oleh app mobile driver) — lihat
  // catatan di ShipmentService (backend TMS).
  const route = useRoute()
  const router = useRouter()
  const { t } = useI18n()
  const idDsd = route.params.id

  const shipment = ref(null)
  const loading = ref(true)
  const notFound = ref(false)
  const unreachable = ref(false)

  async function load () {
    loading.value = true
    notFound.value = false
    unreachable.value = false
    try {
      const { data } = await shipmentApi.detail(idDsd)
      shipment.value = data
    } catch (error) {
      if (error.response?.status === 404) {
        notFound.value = true
      } else {
        unreachable.value = true
      }
    } finally {
      loading.value = false
    }
  }

  // Riwayat koreksi catatan/realisasi_volume — SENGAJA dimuat terpisah dari
  // load() utama & gagal diam-diam (bukan fitur inti halaman ini, kosong
  // kalau memang belum pernah ada koreksi).
  const auditLog = ref([])

  async function loadAuditLog () {
    try {
      const { data } = await shipmentApi.auditLog(idDsd)
      auditLog.value = data.data
    } catch {
      auditLog.value = []
    }
  }

  const auditFieldLabels = {
    catatan: 'shipments.notes',
    realisasi_volume: 'shipments.realizedVolume',
  }

  onMounted(() => {
    load()
    loadAuditLog()
  })

  function formatLiter (value) {
    if (value === null || value === undefined) {
      return '-'
    }

    return `${new Intl.NumberFormat('id-ID').format(value)} L`
  }

  // Selisih Realisasi Bongkar - Volume Muat — dulu hanya ditampilkan sebagai
  // dua angka terpisah, orang logistik harus hitung sendiri untuk melihat
  // ada kehilangan/lebih atau tidak (app driver sendiri sudah menonjolkan
  // ini, lihat proof_of_delivery_step1_screen.dart di OSPOD).
  const selisihVolume = computed(() => {
    const { volume_muatan_liter: muat, realisasi_volume_liter: realisasi } = shipment.value ?? {}
    if (muat === null || muat === undefined || realisasi === null || realisasi === undefined) {
      return null
    }

    return realisasi - muat
  })

  // Belum ada endpoint deep-link ke driver/shipment tertentu di Monitoring
  // Live (FleetMonitoring.vue tidak baca query param apa pun saat ini) —
  // tautan ini sengaja cuma pindah halaman, BUKAN klaim auto-fokus ke
  // driver ini, supaya tidak mengarang kapabilitas yang belum ada.
  const pdfBusy = ref(false)
  async function printPdf () {
    pdfBusy.value = true
    try {
      await downloadShipmentPdf(shipment.value)
    } finally {
      pdfBusy.value = false
    }
  }

  const auth = useAuthStore()
  const liveOpen = ref(false)
  const canCamera = computed(() => auth.hasPermission('camera.live') && Boolean(shipment.value?.kendaraan))
  const canViewLive = computed(() => shipment.value && !['selesai', 'sampai_pool'].includes(shipment.value.status_detail ?? shipment.value.status))

  // Kartu SLA hanya tampil kalau ADA sesuatu untuk ditampilkan — banyak
  // shipment tidak punya estimasi terisi di proenergi sama sekali (lihat
  // ShipmentResource::sla di OSPOD), kartu kosong total tidak berguna.
  const hasSlaData = computed(() => {
    const sla = shipment.value?.sla
    if (!sla) return false
    return sla.estimasi_loading || sla.aktual_loading || sla.estimasi_tiba || sla.aktual_tiba
  })

  // Durasi per-fase (durasi_menit di ShipmentResource OSPOD) dilekatkan ke
  // titik timeline yang jadi PENUTUP fase itu — 'selesai_muat' menutup fase
  // muat (tiba_terminal->selesai_muat), 'selesai' menutup fase bongkar
  // (tiba_customer->selesai). Titik lain tidak punya durasi terkait.
  function stageDurationMinutes (status) {
    if (status === 'selesai_muat') return shipment.value?.durasi_menit?.muat ?? null
    if (status === 'selesai') return shipment.value?.durasi_menit?.bongkar ?? null

    return null
  }

  // Jejak GPS + insiden perilaku (perilaku.stops/harsh_driving_events) —
  // sebelumnya begitu shipment 'selesai', rutenya hilang dari pandangan sama
  // sekali (Monitoring Live cuma tampilkan shipment yang SEDANG berjalan).
  // Peta digambar SEKALI saat data tersedia (bukan reaktif tiap perubahan —
  // shipment.value tidak berubah lagi setelah load() pertama selesai kecuali
  // reload manual, jadi cukup).
  const trailMapEl = ref(null)
  let trailMap = null

  function renderTrailMap () {
    if (!trailMapEl.value || trailMap) return

    const points = (shipment.value?.jejak_lokasi ?? []).map(p => [Number(p.latitude), Number(p.longitude)])
    if (points.length < 2) return

    // eslint-disable-next-line unicorn/no-array-callback-reference -- L.map() adalah factory function Leaflet, bukan Array#map (false positive heuristik nama method).
    trailMap = L.map(trailMapEl.value)
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap contributors',
      maxZoom: 19,
    }).addTo(trailMap)

    L.polyline(points, { color: 'rgb(var(--v-theme-primary))', weight: 3 }).addTo(trailMap)

    const muat = shipment.value.lokasi_muat
    if (muat?.latitude && muat?.longitude) {
      L.circleMarker([Number(muat.latitude), Number(muat.longitude)], { radius: 7, color: 'rgb(var(--v-theme-success))', fillOpacity: 0.9 })
        .bindPopup(t('shipments.loadingPoint'))
        .addTo(trailMap)
    }

    const bongkar = shipment.value.lokasi_bongkar
    if (bongkar?.latitude && bongkar?.longitude) {
      L.circleMarker([Number(bongkar.latitude), Number(bongkar.longitude)], { radius: 7, color: 'rgb(var(--v-theme-info))', fillOpacity: 0.9 })
        .bindPopup(t('shipments.unloadingPoint'))
        .addTo(trailMap)
    }

    // Titik henti & rem/gas mendadak — markah supaya kelihatan DI MANA
    // insiden terjadi di peta, bukan cuma daftar teks di kartu Insiden.
    for (const stop of shipment.value.perilaku?.stops ?? []) {
      L.circleMarker([Number(stop.latitude), Number(stop.longitude)], { radius: 6, color: 'rgb(var(--v-theme-warning))', fillOpacity: 0.85 })
        .bindPopup(`${t('shipments.excessiveStops')}: ${formatDuration(stop.duration_minutes)}`)
        .addTo(trailMap)
    }
    for (const event of shipment.value.perilaku?.harsh_driving_events ?? []) {
      L.circleMarker([Number(event.latitude), Number(event.longitude)], { radius: 6, color: 'rgb(var(--v-theme-error))', fillOpacity: 0.85 })
        .bindPopup(`${event.type === 'pengereman' ? t('shipments.harshBraking') : t('shipments.harshAcceleration')}: ${event.delta_speed_kmh} km/h`)
        .addTo(trailMap)
    }

    trailMap.fitBounds(L.latLngBounds(points), { padding: [20, 20] })
  }

  watch(shipment, async () => {
    if ((shipment.value?.jejak_lokasi?.length ?? 0) > 1) {
      await nextTick()
      renderTrailMap()
    }
  })

  onBeforeUnmount(() => {
    trailMap?.remove()
  })
</script>

<template>
  <div>
    <v-btn class="mb-4" prepend-icon="mdi-arrow-left" variant="text" @click="router.push('/shipments')">
      {{ t('shipments.backToList') }}
    </v-btn>

    <v-skeleton-loader v-if="loading" type="card, card, card" />

    <v-alert v-else-if="notFound" type="warning" variant="tonal">{{ t('shipments.notFound') }}</v-alert>
    <v-alert v-else-if="unreachable" type="warning" variant="tonal">{{ t('shipments.unreachable') }}</v-alert>

    <div v-else-if="shipment">
      <div class="d-flex align-center mb-4 flex-wrap ga-2">
        <h1 class="text-h5">{{ shipment.nomor_do ?? `#${shipment.id_dsd}` }}</h1>
        <StatusChip :status="shipment.status_detail ?? shipment.status" />
        <v-spacer />

        <v-btn
          :loading="pdfBusy"
          prepend-icon="mdi-file-pdf-box"
          variant="tonal"
          @click="printPdf"
        >{{ t('shipments.printPdf') }}</v-btn>

        <v-btn
          v-if="canCamera"
          color="error"
          prepend-icon="mdi-video-wireless-outline"
          variant="flat"
          @click="liveOpen = true"
        >{{ t('lg.live.button') }}</v-btn>

        <v-btn
          v-if="canViewLive"
          prepend-icon="mdi-map-marker-radius-outline"
          variant="tonal"
          @click="router.push('/fleet-monitoring')"
        >{{ t('shipments.viewOnLiveMap') }}</v-btn>
      </div>

      <LiveCameraDialog
        v-model="liveOpen"
        :driver-name="shipment.driver?.nama ?? ''"
        :driver-phone="shipment.driver?.no_telepon ?? ''"
        :plate="shipment.kendaraan ?? ''"
        :reference="shipment.nomor_do ?? ''"
      />

      <v-alert v-if="shipment.exception" class="mb-4" type="error" variant="tonal">
        <div class="font-weight-bold">{{ t(`shipments.exceptionType.${shipment.exception.jenis}`) }}</div>
        <div v-if="shipment.exception.catatan">{{ shipment.exception.catatan }}</div>

        <div class="text-caption mt-1">
          {{ t('shipments.reportedAt') }}: {{ formatDateTime(shipment.exception.reported_at) }}
          <template v-if="shipment.exception.volume_realisasi !== null">
            · {{ t('shipments.realizedVolume') }}: {{ formatLiter(shipment.exception.volume_realisasi) }}
          </template>
        </div>
      </v-alert>

      <v-row>
        <v-col cols="12" md="6">
          <v-card class="mb-4">
            <v-card-title>{{ t('shipments.infoTitle') }}</v-card-title>

            <v-card-text>
              <v-row dense>
                <v-col cols="6"><strong>{{ t('shipments.customer') }}</strong><div>{{ shipment.customer ?? '-' }}</div></v-col>
                <v-col cols="6"><strong>{{ t('shipments.spjNumber') }}</strong><div>{{ shipment.no_spj ?? '-' }}</div></v-col>

                <v-col cols="6">
                  <strong>{{ t('shipments.driver') }}</strong>
                  <div>{{ shipment.driver?.nama ?? '-' }}</div>

                  <a
                    v-if="shipment.driver?.no_telepon"
                    class="text-caption"
                    :href="`tel:${shipment.driver.no_telepon}`"
                  >{{ shipment.driver.no_telepon }}</a>
                </v-col>

                <v-col cols="6"><strong>{{ t('shipments.vehicle') }}</strong><div>{{ shipment.kendaraan ?? '-' }}</div></v-col>
                <v-col cols="6"><strong>{{ t('common.date') }}</strong><div>{{ formatDate(shipment.tanggal_loading) }}</div></v-col>

                <v-col v-if="shipment.segel" cols="6">
                  <strong>{{ t('shipments.sealNumber') }}</strong>
                  <div>{{ shipment.segel.nomor }}</div>
                </v-col>

                <v-col v-if="shipment.produk" cols="6">
                  <strong>{{ t('shipments.product') }}</strong>
                  <div>{{ shipment.produk.jenis }}<span v-if="shipment.produk.merk"> ({{ shipment.produk.merk }})</span></div>
                </v-col>

                <v-col cols="6"><strong>{{ t('shipments.loadVolume') }}</strong><div>{{ formatLiter(shipment.volume_muatan_liter) }}</div></v-col>

                <v-col cols="6">
                  <strong>{{ t('shipments.realizedVolume') }}</strong>
                  <div>{{ formatLiter(shipment.realisasi_volume_liter) }}</div>
                </v-col>

                <v-col v-if="selisihVolume !== null" cols="6">
                  <strong>{{ t('shipments.volumeDiff') }}</strong>

                  <div class="font-weight-bold" :class="selisihVolume === 0 ? 'text-success' : 'text-error'">
                    {{ selisihVolume > 0 ? '+' : '' }}{{ formatLiter(selisihVolume) }}
                  </div>
                </v-col>

                <v-col v-if="shipment.tgl_realisasi" cols="6">
                  <strong>{{ t('shipments.realizedAt') }}</strong>
                  <div>{{ formatDateTime(shipment.tgl_realisasi) }}</div>
                </v-col>

                <v-col v-if="shipment.customer_pic" cols="6">
                  <strong>{{ t('shipments.customerPic') }}</strong>
                  <div>{{ shipment.customer_pic.nama ?? '-' }}</div>

                  <a
                    v-if="shipment.customer_pic.telepon"
                    class="text-caption"
                    :href="`tel:${shipment.customer_pic.telepon}`"
                  >{{ shipment.customer_pic.telepon }}</a>
                </v-col>
              </v-row>

              <v-divider class="my-3" />

              <v-row dense>
                <v-col cols="12">
                  <strong>{{ t('shipments.loadingPoint') }}</strong>
                  <div>{{ shipment.lokasi_muat?.nama ?? '-' }}</div>
                  <div v-if="shipment.lokasi_muat?.alamat" class="text-caption text-medium-emphasis">{{ shipment.lokasi_muat.alamat }}</div>
                </v-col>

                <v-col cols="12">
                  <strong>{{ t('shipments.unloadingPoint') }}</strong>
                  <div>{{ shipment.lokasi_bongkar?.nama ?? '-' }}</div>
                  <div v-if="shipment.lokasi_bongkar?.alamat" class="text-caption text-medium-emphasis">{{ shipment.lokasi_bongkar.alamat }}</div>
                </v-col>

                <v-col v-if="shipment.catatan" cols="12">
                  <strong>{{ t('shipments.notes') }}</strong>
                  <div>{{ shipment.catatan }}</div>
                </v-col>
              </v-row>
            </v-card-text>
          </v-card>

          <v-card v-if="shipment.pretrip_checklist" class="mb-4">
            <v-card-title>{{ t('shipments.pretripChecklist.title') }}</v-card-title>

            <v-card-text>
              <div
                v-for="item in [
                  { key: 'dokumenLengkap', value: shipment.pretrip_checklist.dokumen_lengkap },
                  { key: 'segelSesuai', value: shipment.pretrip_checklist.segel_sesuai },
                  { key: 'kendaraanSiap', value: shipment.pretrip_checklist.kendaraan_siap },
                ]"
                :key="item.key"
                class="d-flex align-center ga-2 mb-1"
              >
                <v-icon
                  :color="item.value ? 'success' : 'error'"
                  :icon="item.value ? 'mdi-check-circle' : 'mdi-close-circle'"
                  size="small"
                />

                <span class="text-body-2">{{ t(`shipments.pretripChecklist.${item.key}`) }}</span>
              </div>

              <div class="text-caption text-medium-emphasis mt-2">
                {{ t('shipments.pretripChecklist.recordedAt') }}: {{ formatDateTime(shipment.pretrip_checklist.recorded_at) }}
              </div>
            </v-card-text>
          </v-card>

          <P2hDetailCard
            v-if="shipment.pretrip_checklist?.detail"
            :checklist="shipment.pretrip_checklist"
            :title="t('shipments.p2h.berangkat')"
          />

          <P2hDetailCard
            v-if="shipment.p2h_pulang?.detail"
            :checklist="shipment.p2h_pulang"
            :title="t('shipments.p2h.pulang')"
          />

          <v-card>
            <v-card-title class="d-flex align-center flex-wrap ga-2">
              <span>{{ t('shipments.timeline') }}</span>

              <v-chip v-if="shipment.durasi_menit?.total !== null && shipment.durasi_menit?.total !== undefined" size="small" variant="tonal">
                {{ t('shipments.totalDuration') }}: {{ formatDuration(shipment.durasi_menit.total) }}
              </v-chip>

              <v-chip v-if="shipment.jarak_tempuh_km !== null && shipment.jarak_tempuh_km !== undefined" size="small" variant="tonal">
                {{ t('shipments.distanceTraveled') }}: {{ shipment.jarak_tempuh_km }} km
              </v-chip>

              <v-tooltip v-if="shipment.rute_deviasi_maks_km !== null && shipment.rute_deviasi_maks_km !== undefined" :text="t('shipments.routeDeviationHint')">
                <template #activator="{ props }">
                  <v-chip size="small" v-bind="props" variant="tonal">
                    {{ t('shipments.routeDeviation') }}: {{ shipment.rute_deviasi_maks_km }} km
                  </v-chip>
                </template>
              </v-tooltip>
            </v-card-title>

            <v-card-text>
              <v-timeline density="compact" side="end">
                <v-timeline-item
                  v-for="point in (shipment.progress_lengkap ?? shipment.progress)"
                  :key="point.status"
                  :dot-color="point.tercapai ? 'success' : 'grey'"
                  size="small"
                >
                  <div class="text-body-2" :class="point.tercapai ? '' : 'text-medium-emphasis'">{{ point.label }}</div>
                  <div v-if="point.waktu" class="text-caption text-medium-emphasis">{{ formatDateTime(point.waktu) }}</div>

                  <div v-if="stageDurationMinutes(point.status) !== null" class="text-caption text-medium-emphasis">
                    {{ t('shipments.stageDuration') }}: {{ formatDuration(stageDurationMinutes(point.status)) }}
                  </div>
                </v-timeline-item>
              </v-timeline>
            </v-card-text>
          </v-card>

          <v-card v-if="(shipment.jejak_lokasi?.length ?? 0) > 1" class="mt-4">
            <v-card-title>{{ t('shipments.gpsTrail') }}</v-card-title>

            <v-card-text>
              <div ref="trailMapEl" style="height: 320px; border-radius: 8px; overflow: hidden" />
            </v-card-text>
          </v-card>

          <v-card v-if="hasSlaData" class="mt-4">
            <v-card-title>{{ t('shipments.slaTitle') }}</v-card-title>

            <v-card-text>
              <v-row dense>
                <v-col cols="12" sm="6">
                  <div class="d-flex align-center ga-2 mb-1">
                    <strong>{{ t('shipments.slaLoading') }}</strong>

                    <v-chip v-if="shipment.sla?.terlambat_loading" color="error" size="x-small" variant="tonal">
                      {{ t('shipments.slaLate') }}
                    </v-chip>

                    <v-chip v-else-if="shipment.sla?.terlambat_loading === false" color="success" size="x-small" variant="tonal">
                      {{ t('shipments.slaOnTime') }}
                    </v-chip>
                  </div>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('shipments.slaEstimasi') }}: {{ shipment.sla?.estimasi_loading ? formatDateTime(shipment.sla.estimasi_loading) : '-' }}
                  </div>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('shipments.slaAktual') }}: {{ shipment.sla?.aktual_loading ? formatDateTime(shipment.sla.aktual_loading) : '-' }}
                  </div>

                  <div v-if="shipment.sla?.selisih_loading_menit !== null && shipment.sla?.selisih_loading_menit !== undefined" class="text-caption" :class="shipment.sla.terlambat_loading ? 'text-error' : 'text-success'">
                    {{ t('shipments.slaSelisih') }}: {{ formatDuration(Math.abs(shipment.sla.selisih_loading_menit)) }} {{ shipment.sla.terlambat_loading ? t('shipments.slaTerlambatSuffix') : t('shipments.slaLebihCepatSuffix') }}
                  </div>
                </v-col>

                <v-col cols="12" sm="6">
                  <div class="d-flex align-center ga-2 mb-1">
                    <strong>{{ t('shipments.slaTiba') }}</strong>

                    <v-chip v-if="shipment.sla?.terlambat_tiba" color="error" size="x-small" variant="tonal">
                      {{ t('shipments.slaLate') }}
                    </v-chip>

                    <v-chip v-else-if="shipment.sla?.terlambat_tiba === false" color="success" size="x-small" variant="tonal">
                      {{ t('shipments.slaOnTime') }}
                    </v-chip>
                  </div>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('shipments.slaEstimasi') }}: {{ shipment.sla?.estimasi_tiba ? formatDateTime(shipment.sla.estimasi_tiba) : '-' }}
                  </div>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('shipments.slaAktual') }}: {{ shipment.sla?.aktual_tiba ? formatDateTime(shipment.sla.aktual_tiba) : '-' }}
                  </div>

                  <div v-if="shipment.sla?.selisih_tiba_menit !== null && shipment.sla?.selisih_tiba_menit !== undefined" class="text-caption" :class="shipment.sla.terlambat_tiba ? 'text-error' : 'text-success'">
                    {{ t('shipments.slaSelisih') }}: {{ formatDuration(Math.abs(shipment.sla.selisih_tiba_menit)) }} {{ shipment.sla.terlambat_tiba ? t('shipments.slaTerlambatSuffix') : t('shipments.slaLebihCepatSuffix') }}
                  </div>
                </v-col>
              </v-row>
            </v-card-text>
          </v-card>

          <v-card v-if="shipment.perilaku" class="mt-4">
            <v-card-title class="d-flex align-center flex-wrap ga-2">
              <span>{{ t('shipments.behaviorIncidents') }}</span>

              <v-chip v-if="shipment.perilaku.is_insufficient_rest" color="error" size="small" variant="tonal">
                {{ t('shipments.insufficientRest') }}
              </v-chip>

              <v-chip v-if="shipment.perilaku.is_night_driving" color="warning" size="small" variant="tonal">
                {{ t('shipments.nightDriving') }}
              </v-chip>
            </v-card-title>

            <v-card-text>
              <v-row dense>
                <v-col cols="6">
                  <strong>{{ t('shipments.restHoursBeforeShift') }}</strong>
                  <div>{{ shipment.perilaku.rest_hours_before_shift !== null ? `${shipment.perilaku.rest_hours_before_shift} jam` : '-' }}</div>
                </v-col>

                <v-col cols="6">
                  <strong>{{ t('shipments.speedingEpisodes') }}</strong>
                  <div>{{ shipment.perilaku.speeding_episode_count }}</div>
                </v-col>
              </v-row>

              <div v-if="shipment.perilaku.harsh_driving_events.length > 0" class="mt-3">
                <strong>{{ t('shipments.harshDrivingEvents') }} ({{ shipment.perilaku.harsh_driving_events.length }})</strong>

                <div v-for="(event, index) in shipment.perilaku.harsh_driving_events" :key="index" class="text-body-2 text-medium-emphasis">
                  {{ event.type === 'pengereman' ? t('shipments.harshBraking') : t('shipments.harshAcceleration') }}
                  — {{ event.delta_speed_kmh }} km/h, {{ formatDateTime(event.recorded_at) }}
                </div>
              </div>

              <div v-if="shipment.perilaku.stops.length > 0" class="mt-3">
                <strong>{{ t('shipments.excessiveStops') }} ({{ shipment.perilaku.stops.length }})</strong>

                <div v-for="(stop, index) in shipment.perilaku.stops" :key="index" class="text-body-2 text-medium-emphasis">
                  {{ formatDuration(stop.duration_minutes) }}, {{ formatDateTime(stop.started_at) }}
                  <span v-if="stop.likely_app_backgrounded">({{ t('shipments.likelyAppBackgrounded') }})</span>
                </div>
              </div>

              <div
                v-if="shipment.perilaku.harsh_driving_events.length === 0 && shipment.perilaku.stops.length === 0 && !shipment.perilaku.is_insufficient_rest && !shipment.perilaku.is_night_driving && shipment.perilaku.speeding_episode_count === 0"
                class="text-body-2 text-medium-emphasis"
              >
                {{ t('shipments.noIncidents') }}
              </div>

              <v-alert
                v-if="shipment.perilaku.catatan_driver"
                class="mt-3"
                density="compact"
                :text="shipment.perilaku.catatan_driver"
                :title="t('shipments.driverContext')"
                type="info"
                variant="tonal"
              />
            </v-card-text>
          </v-card>
        </v-col>

        <v-col cols="12" md="6">
          <v-card class="mb-4">
            <v-card-title>{{ t('shipments.proofPhotos') }}</v-card-title>

            <v-card-text>
              <v-row v-if="shipment.foto?.length" dense>
                <v-col v-for="photo in shipment.foto" :key="photo.id" cols="6" sm="4">
                  <v-card :href="photo.url" target="_blank" variant="outlined">
                    <div class="position-relative">
                      <v-img aspect-ratio="1.4" cover :src="photo.url" />

                      <v-tooltip v-if="photo.lokasi_valid === false" :text="t('shipments.locationFlagHint', { distance: Math.round(photo.jarak_dari_tujuan_meter ?? 0) })">
                        <template #activator="{ props }">
                          <v-icon
                            v-bind="props"
                            class="position-absolute"
                            color="error"
                            icon="mdi-map-marker-alert"
                            size="small"
                            style="top: 4px; right: 4px; background: rgba(0,0,0,0.6); border-radius: 50%; padding: 2px"
                          />
                        </template>
                      </v-tooltip>
                    </div>

                    <v-card-text class="pa-2 text-caption text-truncate">{{ t(`enums.jenisFoto.${photo.jenis_foto}`) }}</v-card-text>
                  </v-card>
                </v-col>
              </v-row>

              <div v-else class="text-body-2 text-medium-emphasis">{{ t('shipments.noPhotos') }}</div>
            </v-card-text>
          </v-card>

          <v-card>
            <v-card-title>{{ t('shipments.signature') }}</v-card-title>

            <v-card-text>
              <template v-if="shipment.tanda_tangan">
                <v-img class="mb-3" max-height="160" :src="shipment.tanda_tangan.url" />

                <v-row dense>
                  <v-col cols="6"><strong>{{ t('shipments.receivedBy') }}</strong><div>{{ shipment.tanda_tangan.nama_penerima }}</div></v-col>
                  <v-col v-if="shipment.tanda_tangan.jabatan_penerima" cols="6"><strong>{{ t('shipments.position') }}</strong><div>{{ shipment.tanda_tangan.jabatan_penerima }}</div></v-col>
                  <v-col cols="12"><strong>{{ t('shipments.signedAt') }}</strong><div>{{ formatDateTime(shipment.tanda_tangan.signed_at) }}</div></v-col>
                </v-row>
              </template>

              <div v-else class="text-body-2 text-medium-emphasis">{{ t('shipments.noSignature') }}</div>
            </v-card-text>
          </v-card>

          <!-- Cuma tampil kalau memang pernah ada koreksi — tidak menambah kartu kosong untuk shipment yang tidak pernah diubah. -->
          <v-card v-if="auditLog.length > 0" class="mt-4">
            <v-card-title>{{ t('shipments.auditLog') }}</v-card-title>

            <v-card-text>
              <div v-for="(entry, index) in auditLog" :key="index" class="mb-2">
                <div class="text-body-2">
                  <strong>{{ t(auditFieldLabels[entry.field] ?? entry.field) }}</strong>:
                  {{ entry.old_value ?? '-' }} → {{ entry.new_value ?? '-' }}
                </div>

                <div class="text-caption text-medium-emphasis">{{ formatDateTime(entry.recorded_at) }}</div>
              </div>
            </v-card-text>
          </v-card>
        </v-col>
      </v-row>
    </div>
  </div>
</template>
