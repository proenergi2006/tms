<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useTheme } from 'vuetify'
  import { driverScoringApi } from '@/api/driverScoring'
  import { CATEGORIES, formatScore, gradeColor, scoreColor } from '@/utils/driverScoring'

  const props = defineProps({ period: { type: String, required: true } })
  const emit = defineEmits(['open-events'])
  const { t } = useI18n()
  const theme = useTheme()

  const loading = ref(true)
  const failed = ref(false)
  const result = ref({ summary: null, data: [] })
  const search = ref('')

  async function load () {
    loading.value = true
    try {
      result.value = (await driverScoringApi.ranking({ period: props.period })).data
      failed.value = false
    } catch {
      failed.value = true
    } finally {
      loading.value = false
    }
  }
  onMounted(load)

  const summary = computed(() => result.value.summary)
  const rows = computed(() => {
    const query = search.value.trim().toLowerCase()

    return result.value.data.filter(r => !query || `${r.driver_name} ${r.branch ?? ''}`.toLowerCase().includes(query))
  })

  // Kolom kategori yang belum diukur sama sekali (mis. Safety/Efisiensi sebelum ada perangkat) disembunyikan.
  const visibleCategories = computed(() => CATEGORIES.filter(c => result.value.data.some(r => r.scores?.[c] !== null && r.scores?.[c] !== undefined)))

  const headers = computed(() => [
    { title: t('driverScoring.col.rank'), key: 'rank', align: 'center', width: 60 },
    { title: t('driverScoring.col.driver'), key: 'driver_name' },
    { title: t('driverScoring.col.branch'), key: 'branch' },
    { title: t('driverScoring.col.trips'), key: 'trips', align: 'end' },
    { title: t('driverScoring.col.km'), key: 'km', align: 'end' },
    ...visibleCategories.value.map(c => ({ title: t(`driverScoring.category.${c}`), key: `cat_${c}`, align: 'center', sortable: false })),
    { title: t('driverScoring.col.final'), key: 'final_score', align: 'center' },
    { title: t('driverScoring.col.grade'), key: 'grade', align: 'center' },
    { title: t('driverScoring.col.eventsScored'), key: 'event_count', align: 'end' },
    { title: t('driverScoring.col.status'), key: 'status' },
  ])

  const chartColors = computed(() => theme.current.value.colors)
  const baseChart = computed(() => ({
    chart: { toolbar: { show: false }, foreColor: chartColors.value['on-surface'], fontFamily: 'inherit', background: 'transparent' },
    theme: { mode: theme.current.value.dark ? 'dark' : 'light' },
    grid: { borderColor: `${chartColors.value['on-surface']}22` },
    dataLabels: { enabled: true },
    legend: { show: false },
  }))

  const gradeChart = computed(() => {
    const dist = summary.value?.grade_distribution ?? {}
    const grades = ['A', 'B', 'C', 'D', 'E']

    return {
      series: [{ name: t('driverScoring.col.driver'), data: grades.map(g => dist[g] ?? 0) }],
      options: {
        ...baseChart.value,
        colors: grades.map(g => chartColors.value[gradeColor(g)] ?? '#FB8C00'),
        plotOptions: { bar: { distributed: true, borderRadius: 4, columnWidth: '55%' } },
        xaxis: { categories: grades },
        yaxis: { labels: { formatter: v => Math.round(v) }, forceNiceScale: true },
      },
    }
  })

  const branchChart = computed(() => {
    const branches = (summary.value?.branches ?? []).filter(b => b.average_score !== null)

    return {
      series: [{ name: t('driverScoring.col.final'), data: branches.map(b => b.average_score) }],
      options: {
        ...baseChart.value,
        colors: [chartColors.value.primary],
        plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '55%' } },
        xaxis: { categories: branches.map(b => b.branch), min: 0, max: 100 },
      },
      empty: branches.length === 0,
    }
  })

  const kpis = computed(() => summary.value
    ? [
      { key: 'avg', icon: 'mdi-star-outline', color: scoreColor(summary.value.average_score), value: formatScore(summary.value.average_score) },
      { key: 'ranked', icon: 'mdi-account-check-outline', color: 'primary', value: `${summary.value.ranked}/${summary.value.drivers}` },
      { key: 'pending', icon: 'mdi-clipboard-clock-outline', color: summary.value.pending_events > 0 ? 'warning' : 'success', value: summary.value.pending_events, click: true },
      { key: 'zero', icon: 'mdi-alert-octagon-outline', color: summary.value.zero_tolerance > 0 ? 'error' : 'success', value: summary.value.zero_tolerance },
      { key: 'km', icon: 'mdi-road-variant', color: 'info', value: Number(summary.value.total_km).toLocaleString() },
    ]
    : [])
</script>

<template>
  <div>
    <v-alert v-if="failed" class="mb-3" type="error" variant="tonal">{{ t('fleetMonitoring.loadError') }}</v-alert>

    <v-progress-linear v-if="loading" class="mb-3" indeterminate />

    <v-alert v-else-if="!summary || result.data.length === 0" type="info" variant="tonal">{{ t('driverScoring.noData') }}</v-alert>

    <template v-else>
      <v-alert
        v-if="summary.interim"
        class="mb-3"
        density="compact"
        type="warning"
        variant="tonal"
      >{{ t('driverScoring.interimHint', { km: summary.min_km_month }) }}</v-alert>

      <v-row dense>
        <v-col
          v-for="k in kpis"
          :key="k.key"
          cols="6"
          md
          sm="4"
        >
          <v-card :class="k.click ? 'cursor-pointer' : ''" @click="k.click && emit('open-events')">
            <div class="d-flex align-center pa-3 ga-3">
              <v-avatar :color="k.color" size="40" variant="tonal"><v-icon :icon="k.icon" /></v-avatar>

              <div>
                <div class="text-h5 font-weight-bold">{{ k.value }}</div>
                <div class="text-caption text-medium-emphasis">{{ t(`driverScoring.kpi.${k.key}`) }}</div>
              </div>
            </div>
          </v-card>
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" md="6">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-1">{{ t('driverScoring.chartGrade') }}</div>
            <div class="text-caption text-medium-emphasis mb-2">A ≥ 90 · B ≥ 80 · C ≥ 70 · D ≥ 60 · E &lt; 60</div>
            <apexchart height="220" :options="gradeChart.options" :series="gradeChart.series" type="bar" />
          </v-card>
        </v-col>

        <v-col cols="12" md="6">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">{{ t('driverScoring.chartBranch') }}</div>

            <apexchart
              v-if="!branchChart.empty"
              height="220"
              :options="branchChart.options"
              :series="branchChart.series"
              type="bar"
            />

            <div v-else class="text-medium-emphasis d-flex align-center justify-center" style="height: 220px">{{ t('driverScoring.unranked') }}</div>
          </v-card>
        </v-col>
      </v-row>

      <v-card class="mt-2">
        <div class="d-flex align-center pa-4 pb-0">
          <v-text-field
            v-model="search"
            clearable
            density="compact"
            hide-details
            max-width="280"
            :placeholder="t('fleetMonitoring.searchPlaceholder')"
            prepend-inner-icon="mdi-magnify"
            single-line
          />
        </div>

        <v-data-table
          class="ds-table"
          density="compact"
          :headers="headers"
          hover
          :items="rows"
          :items-per-page="25"
        >
          <template #item.rank="{ item }">
            <span v-if="item.rank" class="font-weight-bold">{{ item.rank }}</span>

            <v-tooltip v-else :text="item.provisional ? t('driverScoring.estimateHint') : t('driverScoring.insufficient', { km: 300 })">
              <template #activator="{ props: tip }"><v-icon v-bind="tip" color="grey" icon="mdi-minus-circle-outline" size="small" /></template>
            </v-tooltip>
          </template>

          <template #item.driver_name="{ item }">
            <router-link class="font-weight-medium text-decoration-none" :to="`/driver-scoring/${item.syop_driver_id}?period=${period}`">{{ item.driver_name }}</router-link>

            <v-tooltip v-if="item.provisional" :text="t('driverScoring.estimateHint')">
              <template #activator="{ props: tip }"><v-chip
                v-bind="tip"
                class="ml-2"
                color="warning"
                size="x-small"
                variant="tonal"
              >{{ t('driverScoring.estimate') }}</v-chip></template>
            </v-tooltip>

            <v-tooltip v-if="item.has_zero_tolerance" :text="t('driverScoring.zeroToleranceHint')">
              <template #activator="{ props: tip }"><v-icon
                v-bind="tip"
                class="ml-1"
                color="error"
                icon="mdi-alert-octagon"
                size="small"
              /></template>
            </v-tooltip>
          </template>

          <template #item.event_count="{ item }">
            <v-tooltip :text="t(item.provisional ? 'driverScoring.eventsEstimateHint' : 'driverScoring.eventsScoredHint', { s: item.scored_events, n: item.event_count })">
              <template #activator="{ props: tip }"><span v-bind="tip"><strong>{{ item.scored_events }}</strong> <span class="text-medium-emphasis">/ {{ item.event_count }}</span></span></template>
            </v-tooltip>
          </template>

          <template #item.km="{ item }">{{ Number(item.km).toLocaleString() }}</template>

          <template v-for="c in CATEGORIES" :key="c" #[`item.cat_${c}`]="{ item }">
            <v-chip v-if="item.scores?.[c] !== null && item.scores?.[c] !== undefined" :color="scoreColor(item.scores[c])" size="small" variant="tonal">{{ formatScore(item.scores[c]) }}</v-chip>
            <span v-else class="text-disabled">—</span>
          </template>

          <template #item.final_score="{ item }">
            <span class="font-weight-bold text-body-1">{{ formatScore(item.final_score) }}</span>
          </template>

          <template #item.grade="{ item }">
            <v-tooltip v-if="item.grade" :text="t(`driverScoring.gradeAction.${item.grade}`)">
              <template #activator="{ props: tip }"><v-chip v-bind="tip" :color="gradeColor(item.grade)" size="small" variant="flat">{{ item.grade }}</v-chip></template>
            </v-tooltip>
          </template>

          <template #item.status="{ item }">
            <v-chip :color="item.status === 'FINAL' ? 'success' : 'default'" size="x-small" variant="tonal">{{ t(`driverScoring.status.${item.status}`) }}</v-chip>
          </template>
        </v-data-table>
      </v-card>
    </template>
  </div>
</template>

<style scoped>
.cursor-pointer {
  cursor: pointer;
}

.ds-table :deep(td),
.ds-table :deep(th) {
  white-space: nowrap;
}
</style>
