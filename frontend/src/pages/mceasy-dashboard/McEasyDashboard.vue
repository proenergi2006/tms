<script setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useTheme } from 'vuetify'
  import { logisticsApi } from '@/api/logistics'
  import KpiCard from '@/components/KpiCard.vue'
  import { baseChart, num } from '@/utils/charts'
  import { formatDateTime } from '@/utils/format'

  // Dashboard bergaya McEasy yang dihitung dari API McEasy: Kendaraan, Rangkuman, Bahan Bakar.
  // Data diambil server dari /vehicles/statuses dan /trips (di-cache), bukan dari halaman McEasy.
  const props = defineProps({ branchId: { type: Number, default: null } })
  const theme = useTheme()
  const tab = ref('kendaraan')
  const overview = ref(null)
  const summary = ref(null)
  const month = ref(new Date().toISOString().slice(0, 7))
  const loading = ref(false)
  const error = ref('')
  let timer = null

  const STATE = {
    berjalan: { label: 'Berjalan', color: 'success', icon: 'mdi-truck-fast-outline' },
    diam: { label: 'Diam', color: 'warning', icon: 'mdi-truck-outline' },
    parkir: { label: 'Parkir', color: 'error', icon: 'mdi-parking' },
    offline: { label: 'Offline', color: 'grey', icon: 'mdi-wifi-off' },
  }

  async function loadOverview () {
    loading.value = true
    error.value = ''
    try {
      overview.value = (await logisticsApi.mceasyOverview({ branch_id: props.branchId ?? undefined })).data.data
    } catch {
      error.value = 'Data McEasy tidak bisa dimuat.'
    } finally {
      loading.value = false
    }
  }

  async function loadSummary () {
    loading.value = true
    error.value = ''
    try {
      summary.value = (await logisticsApi.mceasySummary({ month: month.value, branch_id: props.branchId ?? undefined })).data.data
    } catch {
      error.value = 'Data McEasy tidak bisa dimuat.'
    } finally {
      loading.value = false
    }
  }

  // Tab Bahan Bakar
  const isoDay = offset => new Date(Date.now() + 7 * 3_600_000 - offset * 86_400_000).toISOString().slice(0, 10) // tanggal WIB
  const fuel = ref(null)
  const fuelFrom = ref(isoDay(6))
  const fuelTo = ref(isoDay(0))
  const fuelType = ref(null)
  const fuelPlate = ref(null)
  const levelUnits = computed(() => (overview.value?.units ?? []).filter(u => fuel.value?.selected_plates?.includes(u.plate) ?? true))
  async function loadFuel () {
    loading.value = true
    error.value = ''
    try {
      fuel.value = (await logisticsApi.mceasyFuel({ from: fuelFrom.value, to: fuelTo.value, type: fuelType.value ?? undefined, plate: fuelPlate.value ?? undefined, branch_id: props.branchId ?? undefined })).data.data
    } catch (error_) {
      error.value = error_.response?.data?.message ?? 'Data BBM tidak bisa dimuat.'
    } finally {
      loading.value = false
    }
  }
  watch([fuelFrom, fuelTo, fuelType, fuelPlate], loadFuel)

  watch(tab, t => {
    if (t === 'rangkuman' && !summary.value) loadSummary()
    if (t === 'bbm' && !fuel.value) loadFuel()
  })
  watch(month, loadSummary)
  watch(() => props.branchId, () => {
    fuelType.value = null
    fuelPlate.value = null
    loadOverview()
    summary.value = null
    fuel.value = null
    if (tab.value === 'rangkuman') loadSummary()
    if (tab.value === 'bbm') loadFuel()
  })
  onMounted(() => {
    loadOverview()
    timer = setInterval(loadOverview, 120_000)
  })
  onBeforeUnmount(() => clearInterval(timer))

  const dayLabel = iso => new Date(`${iso}T00:00:00`).toLocaleDateString('id-ID', { weekday: 'short', day: '2-digit', month: 'short' })
  const hm = minutes => `${Math.floor(minutes / 60)} j ${minutes % 60} m`
  const hms = seconds => `${Math.floor(seconds / 3600)} j ${Math.floor((seconds % 3600) / 60)} m`

  function barChart (labels, data, name, color, horizontal = false) {
    return {
      series: [{ name, data }],
      options: { ...baseChart(theme), colors: [color], plotOptions: { bar: { horizontal, borderRadius: 3 } }, xaxis: { categories: labels }, dataLabels: { enabled: false } },
    }
  }
  function areaChart (labels, data, name, color) {
    return {
      series: [{ name, data }],
      options: { ...baseChart(theme), colors: [color], stroke: { curve: 'smooth', width: 3 }, fill: { type: 'gradient', gradient: { opacityFrom: 0.35, opacityTo: 0.05 } }, xaxis: { categories: labels }, markers: { size: 4 } },
    }
  }

  const perUnitKm = computed(() => barChart(overview.value?.per_unit.map(u => u.plate) ?? [], overview.value?.per_unit.map(u => u.distance_km) ?? [], 'Jarak (km)', '#0D47A1'))
  const perUnitMin = computed(() => barChart(overview.value?.per_unit.map(u => u.plate) ?? [], overview.value?.per_unit.map(u => u.drive_minutes) ?? [], 'Durasi (menit)', '#1B5E20'))
  const dailyKm = computed(() => areaChart(overview.value?.daily.map(d => dayLabel(d.date)) ?? [], overview.value?.daily.map(d => d.distance_km) ?? [], 'Total jarak (km)', '#0D47A1'))
  const dailyMin = computed(() => areaChart(overview.value?.daily.map(d => dayLabel(d.date)) ?? [], overview.value?.daily.map(d => d.drive_minutes) ?? [], 'Total durasi (menit)', '#1B5E20'))
  const monthsKm = computed(() => areaChart(summary.value?.months.map(m => m.label) ?? [], summary.value?.months.map(m => m.distance_km) ?? [], 'Total jarak (km)', '#0D47A1'))
  const monthsMin = computed(() => areaChart(summary.value?.months.map(m => m.label) ?? [], summary.value?.months.map(m => Math.round(m.moving_seconds / 60)) ?? [], 'Total durasi (menit)', '#1B5E20'))
  const liters = v => (v === null || v === undefined ? '-' : `${num(v, 2)} L`)
  const rupiah = v => (v === null || v === undefined ? '-' : `Rp ${num(v)}`)
  function pairChart (labels, standard, actual) {
    return {
      series: [{ name: 'Standar (L)', data: standard }, { name: 'Aktual dari log (L)', data: actual }],
      options: { ...baseChart(theme), colors: ['#0D47A1', '#F57C00'], plotOptions: { bar: { borderRadius: 3 } }, xaxis: { categories: labels }, dataLabels: { enabled: false } },
    }
  }
  const dailyFuel = computed(() => pairChart(fuel.value?.daily.map(d => dayLabel(d.date)) ?? [], fuel.value?.daily.map(d => d.standard) ?? [], fuel.value?.daily.map(d => d.actual) ?? []))
  const monthlyFuel = computed(() => pairChart(fuel.value?.months.map(m => m.label) ?? [], fuel.value?.months.map(m => m.standard) ?? [], fuel.value?.months.map(m => m.actual) ?? []))
  const monthlyKml = computed(() => barChart(fuel.value?.months.map(m => m.label) ?? [], fuel.value?.months.map(m => m.kml) ?? [], 'Efisiensi aktual (km/L)', '#1B5E20'))
  const monthlyUnits = computed(() => ({
    series: [{ name: 'Total kendaraan jalan', data: fuel.value?.months.map(m => m.vehicles) ?? [] }, { name: 'Tidak efisien', data: fuel.value?.months.map(m => m.inefficient) ?? [] }],
    options: { ...baseChart(theme), colors: ['#0D47A1', '#D32F2F'], xaxis: { categories: fuel.value?.months.map(m => m.label) ?? [] }, dataLabels: { enabled: false } },
  }))

  const fuelChart = computed(() => {
    const u = levelUnits.value.filter(x => x.fuel_pct !== null)

    return barChart(u.map(x => x.plate), u.map(x => x.fuel_liters), 'Level BBM (liter)', '#F57C00', true)
  })

  // Perubahan terhadap bulan sebelumnya (kartu Rangkuman).
  const cur = computed(() => summary.value?.months.at(-1))
  const prev = computed(() => summary.value?.months.at(-2))
  function delta (key, better = 'up') {
    if (!cur.value || !prev.value || !prev.value[key]) return ''
    const d = ((cur.value[key] - prev.value[key]) / prev.value[key]) * 100
    const word = d >= 0 ? 'naik' : 'turun'

    return `${num(Math.abs(d), 1)}% ${word} dari bulan lalu${better === 'up' && d < 0 ? ' ⚠' : ''}`
  }
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-2 mb-2">
      <span class="text-medium-emphasis text-body-2">Data dari API McEasy, diperbarui otomatis tiap 2 menit.</span>
      <v-spacer />

      <v-btn
        icon="mdi-refresh"
        :loading="loading"
        variant="text"
        @click="tab === 'rangkuman' ? loadSummary() : (tab === 'bbm' ? loadFuel() : loadOverview())"
      />
    </div>

    <v-alert
      v-if="overview && !overview.available"
      class="mb-3"
      type="info"
      variant="tonal"
    >McEasy belum terhubung (token API belum diisi di server).</v-alert>

    <v-alert
      v-if="error"
      class="mb-3"
      type="warning"
      variant="tonal"
    >{{ error }}</v-alert>

    <v-tabs v-model="tab" class="mb-4">
      <v-tab value="kendaraan">Kendaraan</v-tab>
      <v-tab value="rangkuman">Rangkuman</v-tab>
      <v-tab value="bbm">Bahan Bakar</v-tab>
    </v-tabs>

    <!-- KENDARAAN -->
    <div v-if="tab === 'kendaraan' && overview?.available">
      <v-row dense>
        <v-col v-for="(s, key) in STATE" :key="key" cols="6" md="3">
          <KpiCard
            :color="s.color"
            :icon="s.icon"
            :label="`Device ${s.label}`"
            :value="overview.counts[key]"
          />
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="8">
          <v-card class="pa-4">
            <div class="text-subtitle-1">Jarak Mengemudi per Unit</div>
            <div class="text-caption text-medium-emphasis mb-2">20 teratas, 7 hari terakhir</div>
            <div v-if="overview.per_unit.length === 0" class="text-medium-emphasis pa-6">Tidak ada data perjalanan.</div>

            <apexchart
              v-else
              height="280"
              :options="perUnitKm.options"
              :series="perUnitKm.series"
              type="bar"
            />
          </v-card>
        </v-col>

        <v-col cols="12" lg="4">
          <v-card class="pa-4">
            <div class="text-subtitle-1">Total Jarak Mengemudi</div>
            <div class="text-caption text-medium-emphasis mb-2">7 hari terakhir</div>
            <apexchart height="280" :options="dailyKm.options" :series="dailyKm.series" type="area" />
          </v-card>
        </v-col>

        <v-col cols="12" lg="8">
          <v-card class="pa-4">
            <div class="text-subtitle-1">Durasi Mengemudi per Unit</div>
            <div class="text-caption text-medium-emphasis mb-2">20 teratas, 7 hari terakhir</div>
            <div v-if="overview.per_unit.length === 0" class="text-medium-emphasis pa-6">Tidak ada data perjalanan.</div>

            <apexchart
              v-else
              height="280"
              :options="perUnitMin.options"
              :series="perUnitMin.series"
              type="bar"
            />
          </v-card>
        </v-col>

        <v-col cols="12" lg="4">
          <v-card class="pa-4">
            <div class="text-subtitle-1">Total Durasi Mengemudi</div>
            <div class="text-caption text-medium-emphasis mb-2">7 hari terakhir</div>
            <apexchart height="280" :options="dailyMin.options" :series="dailyMin.series" type="area" />
          </v-card>
        </v-col>

        <v-col cols="12">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">Status Unit</div>

            <v-table density="compact">
              <thead><tr><th>Plat</th><th>Status</th><th>Kecepatan</th><th>Terakhir terlihat</th></tr></thead>

              <tbody>
                <tr v-for="u in overview.units" :key="u.plate">
                  <td class="font-weight-medium">{{ u.plate }}</td>
                  <td><v-chip :color="STATE[u.state].color" size="x-small" variant="flat">{{ STATE[u.state].label }}</v-chip></td>
                  <td>{{ Math.round(u.speed) }} km/j</td>
                  <td>{{ u.last_seen_at ? formatDateTime(u.last_seen_at) : '-' }}</td>
                </tr>
              </tbody>
            </v-table>
          </v-card>
        </v-col>
      </v-row>
    </div>

    <!-- RANGKUMAN -->
    <div v-if="tab === 'rangkuman'">
      <v-text-field
        v-model="month"
        class="mb-4"
        density="compact"
        hide-details
        label="Periode"
        style="max-width: 220px"
        type="month"
      />

      <template v-if="summary?.available && cur">
        <div class="text-caption text-medium-emphasis mb-2">Bahan bakar dan biaya adalah perhitungan standar (jarak ÷ {{ num(summary.fuel_standard.kml, 1) }} km/L × Rp {{ num(summary.fuel_standard.price) }}/L), bukan pengukuran sensor.</div>

        <v-row dense>
          <v-col cols="6" md="3"><KpiCard
            color="primary"
            icon="mdi-map-marker-distance"
            label="Total Jarak"
            :sub="delta('distance_km')"
            :value="`${num(cur.distance_km, 2)} km`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="info"
            icon="mdi-routes"
            label="Total Trip"
            :sub="delta('trips')"
            :value="num(cur.trips)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="success"
            icon="mdi-speedometer"
            label="Kecepatan Rata-rata"
            :sub="delta('avg_speed')"
            :value="`${num(cur.avg_speed, 2)} km/j`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="warning"
            icon="mdi-engine"
            label="Durasi Bergerak"
            :sub="delta('moving_seconds')"
            :value="hms(cur.moving_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="orange"
            icon="mdi-timer-sand"
            label="Durasi Berhenti"
            :sub="delta('stop_seconds', 'down')"
            :value="hms(cur.stop_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="brown"
            icon="mdi-gas-station-outline"
            label="Total Bahan Bakar"
            :sub="delta('fuel_liters', 'down')"
            :value="`${num(cur.fuel_liters, 2)} L`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard color="teal" icon="mdi-leaf" label="Rata-rata Efisiensi" :value="`${num(summary.fuel_standard.kml, 1)} km/L`" /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="deep-orange"
            icon="mdi-cash-multiple"
            label="Biaya Bahan Bakar"
            :sub="`Rp ${num(cur.fuel_cost)} bulan ini`"
            :value="`Rp ${num(summary.fuel_standard.cost_per_km, 2)}/km`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="indigo"
            icon="mdi-engine-outline"
            label="Durasi Mesin Hidup"
            :sub="delta('engine_seconds')"
            :value="hms(cur.engine_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="amber"
            icon="mdi-engine-off-outline"
            label="Durasi Idle"
            :sub="delta('idle_seconds', 'down')"
            :value="hms(cur.idle_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard color="error" icon="mdi-speedometer-slow" label="Kecepatan Maks" :value="`${num(cur.max_speed)} km/j`" /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="primary"
            icon="mdi-truck-outline"
            label="Unit Aktif"
            :sub="`dari ${summary.units_count} unit`"
            :value="cur.active_units"
          /></v-col>
        </v-row>

        <v-row class="mt-1">
          <v-col cols="12" md="5">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Total Pelanggaran Pengemudi</div>

              <v-table density="compact">
                <thead><tr><th>Pelanggaran</th><th class="text-end">Total</th></tr></thead>

                <tbody>
                  <tr v-for="v in summary.violations" :key="v.key"><td>{{ v.label }}</td><td class="text-end">{{ v.total }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="7">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Analisa Informasi Perjalanan</div>

              <v-table density="compact">
                <thead><tr><th /><th v-for="m in summary.months" :key="m.month" class="text-end">{{ m.label }}</th></tr></thead>

                <tbody>
                  <tr><td>Utilisasi Kendaraan Jalan</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ m.active_units }} dari {{ summary.units_count }}</td></tr>
                  <tr><td>Total Trip</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.trips) }}</td></tr>
                  <tr><td>Total Jarak</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.distance_km, 2) }} km</td></tr>
                  <tr><td>Durasi Bergerak</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.moving_seconds) }}</td></tr>
                  <tr><td>Durasi Berhenti</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.stop_seconds) }}</td></tr>
                  <tr><td>Kecepatan Rata-rata</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.avg_speed, 2) }} km/j</td></tr>
                  <tr><td>Durasi Mesin Hidup</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.engine_seconds) }}</td></tr>
                  <tr><td>Durasi Idle</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.idle_seconds) }}</td></tr>
                  <tr><td>% Idle saat Mesin Hidup</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.idle_pct, 1) }}%</td></tr>
                  <tr><td>Total Bahan Bakar</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.fuel_liters, 2) }} L</td></tr>
                  <tr><td>Pengeluaran BBM</td><td v-for="m in summary.months" :key="m.month" class="text-end">Rp {{ num(m.fuel_cost) }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Total Durasi Mengemudi</div>
              <apexchart height="240" :options="monthsMin.options" :series="monthsMin.series" type="area" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Total Jarak Mengemudi</div>
              <apexchart height="240" :options="monthsKm.options" :series="monthsKm.series" type="area" />
            </v-card>
          </v-col>

          <v-col cols="12">
            <v-card class="pa-4">
              <div class="text-subtitle-1">Top 20 Jarak Mengemudi dan Bahan Bakar</div>
              <div class="text-caption text-medium-emphasis mb-2">{{ summary.months[0].label }} – {{ cur.label }}</div>
              <div v-if="summary.top_distance.length === 0" class="text-medium-emphasis">Tidak ada perjalanan di rentang ini.</div>

              <v-table v-else density="compact">
                <thead><tr><th>No</th><th>Plat Nomor</th><th class="text-end">Jarak (km)</th><th class="text-end">BBM (L)</th><th class="text-end">Durasi</th></tr></thead>

                <tbody>
                  <tr v-for="(r, i) in summary.top_distance" :key="r.plate">
                    <td>{{ i + 1 }}</td>
                    <td>{{ r.plate }}</td>
                    <td class="text-end">{{ num(r.distance_km, 2) }}</td>
                    <td class="text-end">{{ num(r.fuel_liters, 2) }}</td>
                    <td class="text-end">{{ hm(r.drive_minutes) }}</td>
                  </tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>
        </v-row>
      </template>

      <v-progress-linear v-else-if="loading" indeterminate />
    </div>

    <!-- BAHAN BAKAR -->
    <div v-if="tab === 'bbm'">
      <div class="d-flex flex-wrap ga-2 mb-3">
        <v-text-field
          v-model="fuelFrom"
          density="compact"
          hide-details
          label="Dari"
          style="max-width: 200px"
          type="date"
        />

        <v-text-field
          v-model="fuelTo"
          density="compact"
          hide-details
          label="Sampai"
          style="max-width: 200px"
          type="date"
        />

        <v-select
          v-model="fuelType"
          clearable
          density="compact"
          hide-details
          :items="fuel?.filters?.types ?? []"
          label="Jenis Kendaraan"
          max-width="260"
          min-width="200"
          placeholder="Semua jenis"
        />

        <v-select
          v-model="fuelPlate"
          clearable
          density="compact"
          hide-details
          :items="fuel?.filters?.plates ?? []"
          label="Unit"
          max-width="220"
          min-width="180"
          placeholder="Semua unit"
        />
      </div>

      <template v-if="fuel?.available">
        <div class="text-caption text-medium-emphasis mb-2">Standar = jarak GPS ÷ {{ num(fuel.standard.kml, 1) }} km/L × Rp {{ num(fuel.standard.price) }}/L. Aktual dan pengisian diambil dari log BBM TMS (Armada → unit → tab BBM).</div>

        <v-row dense>
          <v-col cols="6" md="3"><KpiCard color="primary" icon="mdi-map-marker-distance" label="Jarak Tempuh" :value="`${num(fuel.summary.distance_km, 2)} km`" /></v-col>

          <v-col cols="6" md="3"><KpiCard color="info" icon="mdi-timer-outline" label="Durasi Tempuh" :value="hms(fuel.summary.drive_seconds)" /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="success"
            icon="mdi-gas-station-outline"
            label="BBM Standar"
            :sub="rupiah(fuel.summary.standard_cost)"
            :value="liters(fuel.summary.standard_liters)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="warning"
            icon="mdi-gas-station"
            label="BBM Aktual (log)"
            :sub="rupiah(fuel.summary.actual_cost)"
            :value="liters(fuel.summary.actual_liters)"
          /></v-col>

          <v-col cols="12" md="6"><KpiCard
            :color="fuel.summary.diff_liters === null ? 'grey' : (fuel.summary.diff_liters < 0 ? 'error' : 'success')"
            icon="mdi-scale-balance"
            label="Selisih Standar − Aktual"
            :sub="fuel.summary.diff_liters === null ? 'belum ada log BBM di periode ini' : `${fuel.summary.diff_liters < 0 ? 'Boros' : 'Hemat'} · ${rupiah(fuel.summary.diff_cost)}`"
            :value="liters(fuel.summary.diff_liters)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="teal"
            icon="mdi-fuel"
            label="Total Pengisian"
            :sub="`${num(fuel.refills.liters, 2)} L · ${fuel.refills.vehicles} kendaraan`"
            :value="`${fuel.refills.count} kali`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="error"
            icon="mdi-alert-outline"
            label="Total Pelanggaran"
            :sub="`${fuel.violations.vehicles} kendaraan`"
            :value="`${fuel.violations.count} kali`"
          /></v-col>
        </v-row>

        <v-row class="mt-1">
          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Top 20 Penggunaan Bahan Bakar</div>
              <div v-if="fuel.top_usage.length === 0" class="text-medium-emphasis">Tidak ada pemakaian di periode ini.</div>

              <v-table v-else density="compact">
                <thead><tr><th>Plat</th><th class="text-end">Jarak</th><th class="text-end">Standar</th><th class="text-end">Aktual</th></tr></thead>

                <tbody>
                  <tr v-for="r in fuel.top_usage" :key="r.plate"><td>{{ r.plate }}</td><td class="text-end">{{ num(r.distance_km, 1) }} km</td><td class="text-end">{{ liters(r.standard) }}</td><td class="text-end">{{ liters(r.actual) }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Penggunaan Tidak Efisien</div>
              <div v-if="fuel.top_inefficient.length === 0" class="text-medium-emphasis">{{ fuel.summary.actual_liters === null ? 'Perlu log BBM untuk membandingkan.' : 'Tidak ada unit yang melebihi standar.' }}</div>

              <v-table v-else density="compact">
                <thead><tr><th>Plat</th><th class="text-end">Standar</th><th class="text-end">Aktual</th><th class="text-end">Selisih</th></tr></thead>

                <tbody>
                  <tr v-for="r in fuel.top_inefficient" :key="r.plate"><td>{{ r.plate }}</td><td class="text-end">{{ liters(r.standard) }}</td><td class="text-end">{{ liters(r.actual) }}</td><td class="text-end text-error">{{ liters(r.diff) }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Perbandingan Bahan Bakar Harian</div>
              <apexchart height="260" :options="dailyFuel.options" :series="dailyFuel.series" type="bar" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Perbandingan Bahan Bakar Bulanan</div>
              <apexchart height="260" :options="monthlyFuel.options" :series="monthlyFuel.series" type="bar" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Kendaraan Jalan vs Tidak Efisien</div>
              <apexchart height="240" :options="monthlyUnits.options" :series="monthlyUnits.series" type="bar" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">Efisiensi Bahan Bakar Bulanan</div>
              <apexchart height="240" :options="monthlyKml.options" :series="monthlyKml.series" type="bar" />
            </v-card>
          </v-col>
        </v-row>
      </template>

      <v-progress-linear v-else-if="loading" indeterminate />

      <v-row v-if="overview?.available" class="mt-1">
        <v-col cols="12">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">Level BBM Saat Ini (sensor tangki)</div>
            <div v-if="levelUnits.every(u => u.fuel_pct === null)" class="text-medium-emphasis pa-6">Belum ada unit dengan sensor BBM.</div>

            <template v-else>
              <apexchart :height="Math.max(160, levelUnits.length * 46)" :options="fuelChart.options" :series="fuelChart.series" type="bar" />

              <v-table density="compact">
                <thead><tr><th>Plat</th><th class="text-end">Level</th><th class="text-end">Kapasitas</th><th class="text-end">Terisi</th></tr></thead>

                <tbody>
                  <tr v-for="u in levelUnits" :key="u.plate">
                    <td>{{ u.plate }}</td>
                    <td class="text-end">{{ u.fuel_liters === null ? '-' : `${num(u.fuel_liters, 1)} L` }}</td>
                    <td class="text-end">{{ u.fuel_capacity === null ? '-' : `${num(u.fuel_capacity)} L` }}</td>
                    <td class="text-end">{{ u.fuel_pct === null ? '-' : `${u.fuel_pct}%` }}</td>
                  </tr>
                </tbody>
              </v-table>
            </template>
          </v-card>
        </v-col>

        <v-col cols="12">
          <v-alert density="compact" type="info" variant="tonal">Anomali dan peringatan pengurangan bahan bakar hanya ada di aplikasi McEasy, karena API-nya tidak menyediakan data itu.</v-alert>
        </v-col>
      </v-row>
    </div>
  </div>
</template>
