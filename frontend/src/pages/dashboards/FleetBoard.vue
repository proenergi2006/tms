<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useTheme } from 'vuetify'
  import { logisticsApi } from '@/api/logistics'
  import KpiCard from '@/components/KpiCard.vue'
  import { baseChart, num, pct } from '@/utils/charts'

  // Fleet Management: utilisasi, availability/MTTR, konsumsi BBM vs baseline, PnL per unit, penyebab WO.
  const props = defineProps({ branchId: { type: Number, default: null }, period: { type: String, required: true } })
  const emit = defineEmits(['simulation'])
  const { t } = useI18n()
  const theme = useTheme()

  const data = ref(null)
  const loading = ref(true)
  onMounted(async () => {
    try {
      data.value = (await logisticsApi.dashboard('fleet', { branch_id: props.branchId ?? undefined, period: props.period })).data.data
      emit('simulation', !!data.value.simulation)
    } finally {
      loading.value = false
    }
  })

  const k = computed(() => data.value?.kpis)
  const tg = computed(() => data.value?.targets ?? {})
  const colors = computed(() => theme.current.value.colors)
  const rupiah = v => `${num(v / 1_000_000)} jt`

  const utilChart = computed(() => {
    const rows = data.value?.utilization_by_branch ?? []

    return {
      series: [{ name: t('lg.fleet.utilization'), data: rows.map(r => r.utilization_pct) }],
      options: {
        ...baseChart(theme),
        colors: [colors.value.primary],
        plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '55%', distributed: true } },
        dataLabels: { enabled: true, formatter: v => `${v}%` },
        xaxis: { categories: rows.map(r => r.branch), min: 0, max: 100 },
        annotations: { xaxis: [{ x: tg.value.utilization_pct, borderColor: colors.value.success, strokeDashArray: 4, label: { text: `${t('lg.target', { v: `${tg.value.utilization_pct}%` })}`, style: { color: '#fff', background: colors.value.success } } }] },
        fill: { colors: rows.map(r => (r.utilization_pct >= tg.value.utilization_pct ? colors.value.primary : colors.value.warning)) },
      },
      empty: rows.length === 0,
    }
  })

  const fuelChart = computed(() => {
    const rows = data.value?.fuel_units ?? []
    const good = []
    const bad = []
    for (const [i, u] of rows.entries()) (u.over_pct > tg.value.fuel_over_pct ? bad : good).push({ x: i + 1, y: u.kml, plate: u.plate, over: u.over_pct })
    const baseline = rows.length > 0 ? rows[0].baseline : null

    return {
      series: [{ name: t('lg.fleet.normal'), data: good }, { name: t('lg.fleet.wastefulSeries'), data: bad }],
      options: {
        ...baseChart(theme),
        colors: [colors.value.primary, colors.value.error],
        legend: { show: true, position: 'bottom' },
        chart: { ...baseChart(theme).chart, type: 'scatter', zoom: { enabled: false } },
        markers: { size: 7 },
        xaxis: { type: 'numeric', title: { text: t('lg.fleet.unitIndex') }, labels: { formatter: v => Math.round(v) }, tickAmount: 8 },
        yaxis: { title: { text: 'km/L' }, labels: { formatter: v => Number(v).toFixed(1) } },
        tooltip: { ...baseChart(theme).tooltip, custom: ({ seriesIndex, dataPointIndex, w }) => {
          const p = w.config.series[seriesIndex].data[dataPointIndex]

          return `<div class="pa-2"><strong>${p.plate}</strong><br>${p.y} km/L<br>${p.over > 0 ? '−' : '+'}${Math.abs(p.over)}% vs baseline</div>`
        } },
        annotations: baseline ? { yaxis: [{ y: baseline, borderColor: colors.value.warning, strokeDashArray: 4, label: { text: `baseline ${baseline}`, style: { color: '#fff', background: colors.value.warning } } }] } : {},
      },
      empty: rows.length === 0,
    }
  })

  const woChart = computed(() => {
    const rows = data.value?.wo_causes ?? []

    return {
      series: [{ name: 'WO', data: rows.map(r => r.count) }],
      options: { ...baseChart(theme), colors: [colors.value.primary], plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '60%' } }, dataLabels: { enabled: true }, xaxis: { categories: rows.map(r => r.cause) } },
      empty: rows.length === 0,
    }
  })
</script>

<template>
  <div>
    <v-progress-linear v-if="loading" indeterminate />

    <template v-if="data">
      <v-row dense>
        <v-col cols="6" md>
          <KpiCard
            :alert="k.utilization_pct !== null && k.utilization_pct < tg.utilization_pct"
            icon="mdi-truck-fast-outline"
            :label="t('lg.fleet.utilization')"
            :sub="t('lg.target', { v: `${tg.utilization_pct}%` }) + ` · ${k.units} unit (${k.units_own} milik / ${k.units_rented} sewa)`"
            :value="pct(k.utilization_pct)"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="k.availability_pct !== null && k.availability_pct < tg.availability_pct"
            icon="mdi-check-decagram-outline"
            label="Availability"
            :sub="t('lg.target', { v: `≥ ${tg.availability_pct}%` })"
            :value="pct(k.availability_pct, 1)"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard icon="mdi-gas-station-outline" :label="t('lg.fleet.avgKml')" :sub="t('lg.fleet.avgKmlSub', { n: k.units_with_fuel_data })" :value="k.avg_kml === null ? '—' : `${num(k.avg_kml, 2)} km/L`" />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="k.wasteful_units > 0"
            icon="mdi-fuel"
            :label="t('lg.fleet.wasteful', { p: tg.fuel_over_pct })"
            :sub="t('lg.fleet.wastefulSub', { n: k.idle_heavy_units, h: tg.idle_hours_per_day })"
            :value="k.wasteful_units"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard icon="mdi-wrench-clock" label="MTTR" :sub="t('lg.fleet.mttrSub')" :value="k.mttr_days === null ? '—' : `${num(k.mttr_days, 1)} ${t('lg.day')}`" />
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="4">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1">{{ t('lg.fleet.utilByBranch') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.fleet.utilHint') }}</div>

            <apexchart
              v-if="!utilChart.empty"
              height="240"
              :options="utilChart.options"
              :series="utilChart.series"
              type="bar"
            />
          </v-card>
        </v-col>

        <v-col cols="12" lg="4">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1">{{ t('lg.fleet.fuelVsBaseline') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.fleet.fuelHint') }}</div>

            <apexchart
              v-if="!fuelChart.empty"
              height="260"
              :options="fuelChart.options"
              :series="fuelChart.series"
              type="scatter"
            />

            <div v-else class="text-medium-emphasis pa-4">{{ t('lg.fleet.noFuelData') }}</div>
          </v-card>
        </v-col>

        <v-col cols="12" lg="4">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-2">{{ t('lg.fleet.pnl') }} <span class="text-caption text-medium-emphasis">· Rp</span></div>

            <v-table v-if="data.pnl_count > 0" density="compact">
              <thead><tr><th>{{ t('lg.fleet.unit') }}</th><th class="text-end">{{ t('lg.fleet.revenue') }}</th><th class="text-end">{{ t('lg.fleet.cost') }}</th><th class="text-end">Margin</th></tr></thead>

              <tbody>
                <tr v-for="u in data.pnl_top" :key="`t${u.plate}`"><td>{{ u.plate }}</td><td class="text-end">{{ rupiah(u.revenue) }}</td><td class="text-end">{{ rupiah(u.cost) }}</td><td class="text-end text-success">+{{ rupiah(u.margin) }}</td></tr>
                <tr><td class="text-center text-medium-emphasis" colspan="4">… {{ data.pnl_count - 5 }} {{ t('lg.fleet.otherUnits') }} …</td></tr>
                <tr v-for="u in data.pnl_bottom" :key="`b${u.plate}`" :class="u.margin < 0 ? 'neg-row' : ''"><td>{{ u.plate }}</td><td class="text-end">{{ rupiah(u.revenue) }}</td><td class="text-end">{{ rupiah(u.cost) }}</td><td class="text-end" :class="u.margin < 0 ? 'text-error' : ''">{{ u.margin < 0 ? '−' : '+' }}{{ rupiah(Math.abs(u.margin)) }}</td></tr>
              </tbody>
            </v-table>

            <div v-else class="text-medium-emphasis">{{ t('lg.fleet.noPnl') }}</div>
          </v-card>
        </v-col>
      </v-row>

      <v-card class="pa-4 mt-3">
        <div class="d-flex align-center mb-1">
          <div class="text-subtitle-1">{{ t('lg.route.deviation') }}</div>

          <v-chip
            v-if="data.route_deviation.trips_on_route > 0"
            class="ml-2"
            :color="data.route_deviation.count > 0 ? 'warning' : 'success'"
            size="small"
            variant="tonal"
          >{{ t('lg.route.deviationSub', { n: data.route_deviation.count, m: data.route_deviation.trips_on_route }) }}</v-chip>
        </div>

        <div v-if="data.route_deviation.trips_on_route === 0" class="text-medium-emphasis">{{ t('lg.route.deviationNone') }}</div>

        <v-table v-else-if="data.route_deviation.rows.length > 0" density="compact">
          <thead><tr><th>SPJ</th><th>{{ t('lg.route.unit') }}</th><th>{{ t('lg.route.route') }}</th><th class="text-end">{{ t('lg.route.std') }}</th><th class="text-end">{{ t('lg.route.actual') }}</th><th class="text-end">%</th></tr></thead>

          <tbody>
            <tr v-for="r in data.route_deviation.rows" :key="r.no_spj">
              <td>{{ r.no_spj }}</td><td>{{ r.plate }}</td><td>{{ r.route }}</td><td class="text-end">{{ r.std_km }} km</td><td class="text-end">{{ r.km }} km</td><td class="text-end text-warning">+{{ r.deviation_pct }}%</td>
            </tr>
          </tbody>
        </v-table>
      </v-card>

      <v-row class="mt-1">
        <v-col cols="12" md="6">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-1">{{ t('lg.fleet.woCauses') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.fleet.woHint') }}</div>

            <apexchart
              v-if="!woChart.empty"
              height="230"
              :options="woChart.options"
              :series="woChart.series"
              type="bar"
            />

            <div v-else class="text-medium-emphasis">—</div>
          </v-card>
        </v-col>

        <v-col cols="12" md="6">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-2">{{ t('lg.insights') }}</div>

            <v-alert
              v-for="i in data.insights"
              :key="i"
              class="mb-2"
              density="compact"
              type="info"
              variant="tonal"
            >{{ i }}</v-alert>

            <div v-if="data.insights.length === 0" class="text-medium-emphasis">{{ t('lg.noInsights') }}</div>
          </v-card>
        </v-col>
      </v-row>
    </template>
  </div>
</template>

<style scoped>
.neg-row {
  background: rgba(var(--v-theme-error), 0.07);
}
</style>
