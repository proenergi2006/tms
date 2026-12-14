<script setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useTheme } from 'vuetify'
  import { logisticsApi } from '@/api/logistics'
  import KpiCard from '@/components/KpiCard.vue'
  import { baseChart, num } from '@/utils/charts'
  import { formatDateTime } from '@/utils/format'

  // Dashboard bergaya McEasy yang dihitung dari API McEasy: Kendaraan, Rangkuman, Bahan Bakar.
  // Data diambil server dari /vehicles/statuses dan /trips (di-cache), bukan dari halaman McEasy.
  const props = defineProps({ branchId: { type: Number, default: null } })
  const theme = useTheme()
  const { t, locale } = useI18n()
  const tab = ref('kendaraan')
  const overview = ref(null)
  const summary = ref(null)
  const month = ref(new Date().toISOString().slice(0, 7))
  const loading = ref(false)
  const error = ref('')
  let timer = null

  const STATE = {
    berjalan: { color: 'success', icon: 'mdi-truck-fast-outline' },
    diam: { color: 'warning', icon: 'mdi-truck-outline' },
    parkir: { color: 'error', icon: 'mdi-parking' },
    offline: { color: 'grey', icon: 'mdi-wifi-off' },
  }

  async function loadOverview () {
    loading.value = true
    error.value = ''
    try {
      overview.value = (await logisticsApi.mceasyOverview({ branch_id: props.branchId ?? undefined })).data.data
    } catch {
      error.value = t('mc.loadFailed')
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
      error.value = t('mc.loadFailed')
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
      error.value = error_.response?.data?.message ?? t('mc.fuelLoadFailed')
    } finally {
      loading.value = false
    }
  }
  watch([fuelFrom, fuelTo, fuelType, fuelPlate], loadFuel)

  watch(tab, name => {
    if (name === 'rangkuman' && !summary.value) loadSummary()
    if (name === 'bbm' && !fuel.value) loadFuel()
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

  const dayLabel = iso => new Date(`${iso}T00:00:00`).toLocaleDateString(locale.value === 'en' ? 'en-US' : 'id-ID', { weekday: 'short', day: '2-digit', month: 'short' })
  const hm = minutes => `${Math.floor(minutes / 60)} ${t('mc.hShort')} ${minutes % 60} ${t('mc.mShort')}`
  const hms = seconds => `${Math.floor(seconds / 3600)} ${t('mc.hShort')} ${Math.floor((seconds % 3600) / 60)} ${t('mc.mShort')}`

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

  const perUnitKm = computed(() => barChart(overview.value?.per_unit.map(u => u.plate) ?? [], overview.value?.per_unit.map(u => u.distance_km) ?? [], t('mc.distanceUnit'), '#0D47A1'))
  const perUnitMin = computed(() => barChart(overview.value?.per_unit.map(u => u.plate) ?? [], overview.value?.per_unit.map(u => u.drive_minutes) ?? [], t('mc.durationMin'), '#1B5E20'))
  const dailyKm = computed(() => areaChart(overview.value?.daily.map(d => dayLabel(d.date)) ?? [], overview.value?.daily.map(d => d.distance_km) ?? [], t('mc.totalDistanceKm'), '#0D47A1'))
  const dailyMin = computed(() => areaChart(overview.value?.daily.map(d => dayLabel(d.date)) ?? [], overview.value?.daily.map(d => d.drive_minutes) ?? [], t('mc.totalDurationMin'), '#1B5E20'))
  const monthsKm = computed(() => areaChart(summary.value?.months.map(m => m.label) ?? [], summary.value?.months.map(m => m.distance_km) ?? [], t('mc.totalDistanceKm'), '#0D47A1'))
  const monthsMin = computed(() => areaChart(summary.value?.months.map(m => m.label) ?? [], summary.value?.months.map(m => Math.round(m.moving_seconds / 60)) ?? [], t('mc.totalDurationMin'), '#1B5E20'))
  const liters = v => (v === null || v === undefined ? '-' : `${num(v, 2)} L`)
  const rupiah = v => (v === null || v === undefined ? '-' : `Rp ${num(v)}`)
  function pairChart (labels, standard, actual) {
    return {
      series: [{ name: t('mc.standardL'), data: standard }, { name: t('mc.actualL'), data: actual }],
      options: { ...baseChart(theme), colors: ['#0D47A1', '#F57C00'], plotOptions: { bar: { borderRadius: 3 } }, xaxis: { categories: labels }, dataLabels: { enabled: false } },
    }
  }
  const dailyFuel = computed(() => pairChart(fuel.value?.daily.map(d => dayLabel(d.date)) ?? [], fuel.value?.daily.map(d => d.standard) ?? [], fuel.value?.daily.map(d => d.actual) ?? []))
  const monthlyFuel = computed(() => pairChart(fuel.value?.months.map(m => m.label) ?? [], fuel.value?.months.map(m => m.standard) ?? [], fuel.value?.months.map(m => m.actual) ?? []))
  const monthlyKml = computed(() => barChart(fuel.value?.months.map(m => m.label) ?? [], fuel.value?.months.map(m => m.kml) ?? [], t('mc.actualKml'), '#1B5E20'))
  const monthlyUnits = computed(() => ({
    series: [{ name: t('mc.vehiclesRunning'), data: fuel.value?.months.map(m => m.vehicles) ?? [] }, { name: t('mc.inefficient'), data: fuel.value?.months.map(m => m.inefficient) ?? [] }],
    options: { ...baseChart(theme), colors: ['#0D47A1', '#D32F2F'], xaxis: { categories: fuel.value?.months.map(m => m.label) ?? [] }, dataLabels: { enabled: false } },
  }))

  const fuelChart = computed(() => {
    const u = levelUnits.value.filter(x => x.fuel_pct !== null)

    return barChart(u.map(x => x.plate), u.map(x => x.fuel_liters), t('mc.fuelLevelL'), '#F57C00', true)
  })

  // Perubahan terhadap bulan sebelumnya (kartu Rangkuman).
  const cur = computed(() => summary.value?.months.at(-1))
  const prev = computed(() => summary.value?.months.at(-2))
  function delta (key, better = 'up') {
    if (!cur.value || !prev.value || !prev.value[key]) return ''
    const d = ((cur.value[key] - prev.value[key]) / prev.value[key]) * 100
    const word = d >= 0 ? t('mc.up') : t('mc.down')

    return `${t('mc.vsLastMonth', { pct: num(Math.abs(d), 1), word })}${better === 'up' && d < 0 ? ' ⚠' : ''}`
  }
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-2 mb-2">
      <span class="text-medium-emphasis text-body-2">{{ t('mc.dataNote') }}</span>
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
    >{{ t('mc.notConnected') }}</v-alert>

    <v-alert
      v-if="error"
      class="mb-3"
      type="warning"
      variant="tonal"
    >{{ error }}</v-alert>

    <v-tabs v-model="tab" class="mb-4">
      <v-tab value="kendaraan">{{ t('mc.tabVehicle') }}</v-tab>
      <v-tab value="rangkuman">{{ t('mc.tabSummary') }}</v-tab>
      <v-tab value="bbm">{{ t('mc.tabFuel') }}</v-tab>
    </v-tabs>

    <!-- KENDARAAN -->
    <div v-if="tab === 'kendaraan' && overview?.available">
      <v-row dense>
        <v-col v-for="(s, key) in STATE" :key="key" cols="6" md="3">
          <KpiCard
            :color="s.color"
            :icon="s.icon"
            :label="t('mc.device', { state: t(`mc.state.${key}`) })"
            :value="overview.counts[key]"
          />
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="8">
          <v-card class="pa-4">
            <div class="text-subtitle-1">{{ t('mc.distancePerUnit') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('mc.top20Last7') }}</div>
            <div v-if="overview.per_unit.length === 0" class="text-medium-emphasis pa-6">{{ t('mc.noTrips') }}</div>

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
            <div class="text-subtitle-1">{{ t('mc.totalDistanceDriving') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('mc.last7') }}</div>
            <apexchart height="280" :options="dailyKm.options" :series="dailyKm.series" type="area" />
          </v-card>
        </v-col>

        <v-col cols="12" lg="8">
          <v-card class="pa-4">
            <div class="text-subtitle-1">{{ t('mc.durationPerUnit') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('mc.top20Last7') }}</div>
            <div v-if="overview.per_unit.length === 0" class="text-medium-emphasis pa-6">{{ t('mc.noTrips') }}</div>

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
            <div class="text-subtitle-1">{{ t('mc.totalDurationDriving') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('mc.last7') }}</div>
            <apexchart height="280" :options="dailyMin.options" :series="dailyMin.series" type="area" />
          </v-card>
        </v-col>

        <v-col cols="12">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">{{ t('mc.unitStatus') }}</div>

            <v-table density="compact">
              <thead><tr><th>{{ t('mc.thPlate') }}</th><th>{{ t('mc.thStatus') }}</th><th>{{ t('mc.thSpeed') }}</th><th>{{ t('mc.thLastSeen') }}</th></tr></thead>

              <tbody>
                <tr v-for="u in overview.units" :key="u.plate">
                  <td class="font-weight-medium">{{ u.plate }}</td>
                  <td><v-chip :color="STATE[u.state].color" size="x-small" variant="flat">{{ t(`mc.state.${u.state}`) }}</v-chip></td>
                  <td>{{ Math.round(u.speed) }} {{ t('mc.kmh') }}</td>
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
        :label="t('mc.period')"
        style="max-width: 220px"
        type="month"
      />

      <template v-if="summary?.available && cur">
        <div class="text-caption text-medium-emphasis mb-2">{{ t('mc.summaryNote', { kml: num(summary.fuel_standard.kml, 1), price: num(summary.fuel_standard.price) }) }}</div>

        <v-row dense>
          <v-col cols="6" md="3"><KpiCard
            color="primary"
            icon="mdi-map-marker-distance"
            :label="t('mc.kTotalDistance')"
            :sub="delta('distance_km')"
            :value="`${num(cur.distance_km, 2)} km`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="info"
            icon="mdi-routes"
            :label="t('mc.kTotalTrips')"
            :sub="delta('trips')"
            :value="num(cur.trips)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="success"
            icon="mdi-speedometer"
            :label="t('mc.kAvgSpeed')"
            :sub="delta('avg_speed')"
            :value="`${num(cur.avg_speed, 2)} ${t('mc.kmh')}`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="warning"
            icon="mdi-engine"
            :label="t('mc.kMoving')"
            :sub="delta('moving_seconds')"
            :value="hms(cur.moving_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="orange"
            icon="mdi-timer-sand"
            :label="t('mc.kStopped')"
            :sub="delta('stop_seconds', 'down')"
            :value="hms(cur.stop_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="brown"
            icon="mdi-gas-station-outline"
            :label="t('mc.kTotalFuel')"
            :sub="delta('fuel_liters', 'down')"
            :value="`${num(cur.fuel_liters, 2)} L`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard color="teal" icon="mdi-leaf" :label="t('mc.kEfficiency')" :value="`${num(summary.fuel_standard.kml, 1)} km/L`" /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="deep-orange"
            icon="mdi-cash-multiple"
            :label="t('mc.kFuelCost')"
            :sub="t('mc.costThisMonth', { cost: num(cur.fuel_cost) })"
            :value="`Rp ${num(summary.fuel_standard.cost_per_km, 2)}/km`"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="indigo"
            icon="mdi-engine-outline"
            :label="t('mc.kEngineOn')"
            :sub="delta('engine_seconds')"
            :value="hms(cur.engine_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="amber"
            icon="mdi-engine-off-outline"
            :label="t('mc.kIdle')"
            :sub="delta('idle_seconds', 'down')"
            :value="hms(cur.idle_seconds)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard color="error" icon="mdi-speedometer-slow" :label="t('mc.kMaxSpeed')" :value="`${num(cur.max_speed)} ${t('mc.kmh')}`" /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="primary"
            icon="mdi-truck-outline"
            :label="t('mc.kActiveUnits')"
            :sub="t('mc.ofUnits', { n: summary.units_count })"
            :value="cur.active_units"
          /></v-col>
        </v-row>

        <v-row class="mt-1">
          <v-col cols="12" md="5">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.violationsTitle') }}</div>

              <v-table density="compact">
                <thead><tr><th>{{ t('mc.thViolation') }}</th><th class="text-end">{{ t('mc.thTotal') }}</th></tr></thead>

                <tbody>
                  <tr v-for="v in summary.violations" :key="v.key"><td>{{ v.label }}</td><td class="text-end">{{ v.total }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="7">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.tripAnalysis') }}</div>

              <v-table density="compact">
                <thead><tr><th /><th v-for="m in summary.months" :key="m.month" class="text-end">{{ m.label }}</th></tr></thead>

                <tbody>
                  <tr><td>{{ t('mc.rUtilization') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ t('mc.rOf', { a: m.active_units, b: summary.units_count }) }}</td></tr>
                  <tr><td>{{ t('mc.kTotalTrips') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.trips) }}</td></tr>
                  <tr><td>{{ t('mc.kTotalDistance') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.distance_km, 2) }} km</td></tr>
                  <tr><td>{{ t('mc.kMoving') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.moving_seconds) }}</td></tr>
                  <tr><td>{{ t('mc.kStopped') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.stop_seconds) }}</td></tr>
                  <tr><td>{{ t('mc.kAvgSpeed') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.avg_speed, 2) }} {{ t('mc.kmh') }}</td></tr>
                  <tr><td>{{ t('mc.kEngineOn') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.engine_seconds) }}</td></tr>
                  <tr><td>{{ t('mc.kIdle') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ hms(m.idle_seconds) }}</td></tr>
                  <tr><td>{{ t('mc.rIdlePct') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.idle_pct, 1) }}%</td></tr>
                  <tr><td>{{ t('mc.kTotalFuel') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">{{ num(m.fuel_liters, 2) }} L</td></tr>
                  <tr><td>{{ t('mc.rFuelSpend') }}</td><td v-for="m in summary.months" :key="m.month" class="text-end">Rp {{ num(m.fuel_cost) }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.totalDurationDriving') }}</div>
              <apexchart height="240" :options="monthsMin.options" :series="monthsMin.series" type="area" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.totalDistanceDriving') }}</div>
              <apexchart height="240" :options="monthsKm.options" :series="monthsKm.series" type="area" />
            </v-card>
          </v-col>

          <v-col cols="12">
            <v-card class="pa-4">
              <div class="text-subtitle-1">{{ t('mc.top20Title') }}</div>
              <div class="text-caption text-medium-emphasis mb-2">{{ summary.months[0].label }} – {{ cur.label }}</div>
              <div v-if="summary.top_distance.length === 0" class="text-medium-emphasis">{{ t('mc.noTripsRange') }}</div>

              <v-table v-else density="compact">
                <thead><tr><th>{{ t('mc.thNo') }}</th><th>{{ t('mc.thPlateNo') }}</th><th class="text-end">{{ t('mc.thDistKm') }}</th><th class="text-end">{{ t('mc.thFuelL') }}</th><th class="text-end">{{ t('mc.thDuration') }}</th></tr></thead>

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
          :label="t('mc.from')"
          style="max-width: 200px"
          type="date"
        />

        <v-text-field
          v-model="fuelTo"
          density="compact"
          hide-details
          :label="t('mc.to')"
          style="max-width: 200px"
          type="date"
        />

        <v-select
          v-model="fuelType"
          clearable
          density="compact"
          hide-details
          :items="fuel?.filters?.types ?? []"
          :label="t('mc.vehicleType')"
          max-width="260"
          min-width="200"
          :placeholder="t('mc.allTypes')"
        />

        <v-select
          v-model="fuelPlate"
          clearable
          density="compact"
          hide-details
          :items="fuel?.filters?.plates ?? []"
          :label="t('mc.unit')"
          max-width="220"
          min-width="180"
          :placeholder="t('mc.allUnits')"
        />
      </div>

      <template v-if="fuel?.available">
        <div class="text-caption text-medium-emphasis mb-2">{{ t('mc.fuelNote', { kml: num(fuel.standard.kml, 1), price: num(fuel.standard.price) }) }}</div>

        <v-row dense>
          <v-col cols="6" md="3"><KpiCard color="primary" icon="mdi-map-marker-distance" :label="t('mc.kDistance')" :value="`${num(fuel.summary.distance_km, 2)} km`" /></v-col>

          <v-col cols="6" md="3"><KpiCard color="info" icon="mdi-timer-outline" :label="t('mc.kDrive')" :value="hms(fuel.summary.drive_seconds)" /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="success"
            icon="mdi-gas-station-outline"
            :label="t('mc.kStandard')"
            :sub="rupiah(fuel.summary.standard_cost)"
            :value="liters(fuel.summary.standard_liters)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="warning"
            icon="mdi-gas-station"
            :label="t('mc.kActual')"
            :sub="rupiah(fuel.summary.actual_cost)"
            :value="liters(fuel.summary.actual_liters)"
          /></v-col>

          <v-col cols="12" md="6"><KpiCard
            :color="fuel.summary.diff_liters === null ? 'grey' : (fuel.summary.diff_liters < 0 ? 'error' : 'success')"
            icon="mdi-scale-balance"
            :label="t('mc.kDiff')"
            :sub="fuel.summary.diff_liters === null ? t('mc.noLogs') : `${fuel.summary.diff_liters < 0 ? t('mc.overuse') : t('mc.saving')} · ${rupiah(fuel.summary.diff_cost)}`"
            :value="liters(fuel.summary.diff_liters)"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="teal"
            icon="mdi-fuel"
            :label="t('mc.kRefills')"
            :sub="t('mc.refillSub', { l: num(fuel.refills.liters, 2), n: fuel.refills.vehicles })"
            :value="t('mc.times', { n: fuel.refills.count })"
          /></v-col>

          <v-col cols="6" md="3"><KpiCard
            color="error"
            icon="mdi-alert-outline"
            :label="t('mc.kViolations')"
            :sub="t('mc.vehiclesN', { n: fuel.violations.vehicles })"
            :value="t('mc.times', { n: fuel.violations.count })"
          /></v-col>
        </v-row>

        <v-row class="mt-1">
          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.topUsage') }}</div>
              <div v-if="fuel.top_usage.length === 0" class="text-medium-emphasis">{{ t('mc.noUsage') }}</div>

              <v-table v-else density="compact">
                <thead><tr><th>{{ t('mc.thPlate') }}</th><th class="text-end">{{ t('mc.thDistance') }}</th><th class="text-end">{{ t('mc.thStandard') }}</th><th class="text-end">{{ t('mc.thActual') }}</th></tr></thead>

                <tbody>
                  <tr v-for="r in fuel.top_usage" :key="r.plate"><td>{{ r.plate }}</td><td class="text-end">{{ num(r.distance_km, 1) }} km</td><td class="text-end">{{ liters(r.standard) }}</td><td class="text-end">{{ liters(r.actual) }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.inefficientTitle') }}</div>
              <div v-if="fuel.top_inefficient.length === 0" class="text-medium-emphasis">{{ fuel.summary.actual_liters === null ? t('mc.needLogs') : t('mc.noneOver') }}</div>

              <v-table v-else density="compact">
                <thead><tr><th>{{ t('mc.thPlate') }}</th><th class="text-end">{{ t('mc.thStandard') }}</th><th class="text-end">{{ t('mc.thActual') }}</th><th class="text-end">{{ t('mc.thDiff') }}</th></tr></thead>

                <tbody>
                  <tr v-for="r in fuel.top_inefficient" :key="r.plate"><td>{{ r.plate }}</td><td class="text-end">{{ liters(r.standard) }}</td><td class="text-end">{{ liters(r.actual) }}</td><td class="text-end text-error">{{ liters(r.diff) }}</td></tr>
                </tbody>
              </v-table>
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.dailyCompare') }}</div>
              <apexchart height="260" :options="dailyFuel.options" :series="dailyFuel.series" type="bar" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.monthlyCompare') }}</div>
              <apexchart height="260" :options="monthlyFuel.options" :series="monthlyFuel.series" type="bar" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.runningVsInefficient') }}</div>
              <apexchart height="240" :options="monthlyUnits.options" :series="monthlyUnits.series" type="bar" />
            </v-card>
          </v-col>

          <v-col cols="12" md="6">
            <v-card class="pa-4">
              <div class="text-subtitle-1 mb-2">{{ t('mc.monthlyEfficiency') }}</div>
              <apexchart height="240" :options="monthlyKml.options" :series="monthlyKml.series" type="bar" />
            </v-card>
          </v-col>
        </v-row>
      </template>

      <v-progress-linear v-else-if="loading" indeterminate />

      <v-row v-if="overview?.available" class="mt-1">
        <v-col cols="12">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">{{ t('mc.levelNow') }}</div>
            <div v-if="levelUnits.every(u => u.fuel_pct === null)" class="text-medium-emphasis pa-6">{{ t('mc.noSensor') }}</div>

            <template v-else>
              <apexchart :height="Math.max(160, levelUnits.length * 46)" :options="fuelChart.options" :series="fuelChart.series" type="bar" />

              <v-table density="compact">
                <thead><tr><th>{{ t('mc.thPlate') }}</th><th class="text-end">{{ t('mc.thLevel') }}</th><th class="text-end">{{ t('mc.thCapacity') }}</th><th class="text-end">{{ t('mc.thFilled') }}</th></tr></thead>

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
          <v-alert density="compact" type="info" variant="tonal">{{ t('mc.anomalyNote') }}</v-alert>
        </v-col>
      </v-row>
    </div>
  </div>
</template>
