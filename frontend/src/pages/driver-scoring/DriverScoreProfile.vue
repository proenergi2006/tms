<script setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute } from 'vue-router'
  import { useTheme } from 'vuetify'
  import { driverScoringApi } from '@/api/driverScoring'
  import { CATEGORIES, formatScore, gradeColor, mapsLink, scoreColor } from '@/utils/driverScoring'
  import { formatDateTime } from '@/utils/format'

  // Profil driver (FR-DRV-06): skor per kategori, tren 6 bulan, skor per trip, event.
  const props = defineProps({ syopDriverId: { type: String, required: true } })
  const { t } = useI18n()
  const route = useRoute()
  const theme = useTheme()

  const period = computed(() => route.query.period ?? undefined)
  const loading = ref(true)
  const missing = ref(false)
  const data = ref(null)

  async function load () {
    loading.value = true
    try {
      data.value = (await driverScoringApi.driver(props.syopDriverId, { period: period.value })).data
      missing.value = false
    } catch {
      missing.value = true
    } finally {
      loading.value = false
    }
  }
  onMounted(load)
  watch(period, load)

  const tripHeaders = computed(() => [
    { title: t('driverScoring.col.time'), key: 'started_at' },
    { title: t('driverScoring.col.spj'), key: 'no_spj' },
    { title: t('driverScoring.col.customer'), key: 'customer' },
    { title: t('driverScoring.col.plate'), key: 'plate' },
    { title: t('driverScoring.col.km'), key: 'km', align: 'end' },
    ...['behavior', 'sop'].map(c => ({ title: t(`driverScoring.category.${c}`), key: `cat_${c}`, align: 'center', sortable: false })),
    { title: t('driverScoring.profile.tripPoints'), key: 'points', sortable: false },
    { title: t('driverScoring.col.final'), key: 'final_score', align: 'center' },
    { title: t('driverScoring.col.grade'), key: 'grade', align: 'center' },
  ])

  const trendChart = computed(() => {
    const colors = theme.current.value.colors
    const points = (data.value?.trend ?? []).filter(m => m.final_score !== null)

    return {
      series: [{ name: t('driverScoring.col.final'), data: points.map(m => m.final_score) }],
      options: {
        chart: { toolbar: { show: false }, foreColor: colors['on-surface'], fontFamily: 'inherit', background: 'transparent' },
        theme: { mode: theme.current.value.dark ? 'dark' : 'light' },
        colors: [colors.primary],
        stroke: { width: 3, curve: 'straight' },
        markers: { size: 5 },
        dataLabels: { enabled: true, formatter: v => Number(v).toFixed(1) },
        grid: { borderColor: `${colors['on-surface']}22` },
        xaxis: { categories: points.map(m => m.period) },
        yaxis: { min: 0, max: 100 },
      },
    }
  })

  function pointsText (trip) {
    return Object.entries(trip.points ?? {}).filter(([, v]) => v > 0).map(([k, v]) => `${t(`driverScoring.category.${k}`)} −${v}`).join(', ') || '-'
  }
</script>

<template>
  <div>
    <v-btn class="mb-2" prepend-icon="mdi-arrow-left" variant="text" @click="$router.push('/driver-scoring')">{{ t('driverScoring.profile.back') }}</v-btn>

    <v-progress-linear v-if="loading" indeterminate />
    <v-alert v-else-if="missing" type="warning" variant="tonal">{{ t('driverScoring.profile.notFound') }}</v-alert>

    <template v-else>
      <div class="d-flex align-center ga-3 mb-3">
        <v-avatar color="primary" size="48" variant="tonal"><v-icon icon="mdi-account" /></v-avatar>

        <div>
          <h1 class="text-h5">{{ data.driver.name }}</h1>
          <div class="text-medium-emphasis">{{ data.driver.branch ?? '-' }} · {{ data.period }}</div>
        </div>

        <v-spacer />

        <template v-if="data.current">
          <div class="text-h4 font-weight-bold">{{ formatScore(data.current.final_score) }}</div>
          <v-chip v-if="data.current.grade" :color="gradeColor(data.current.grade)" size="large" variant="flat">{{ data.current.grade }}</v-chip>
          <v-chip :color="data.current.status === 'FINAL' ? 'success' : 'default'" variant="tonal">{{ t(`driverScoring.status.${data.current.status}`) }}</v-chip>
        </template>
      </div>

      <v-alert
        v-if="data.current?.has_zero_tolerance"
        class="mb-3"
        icon="mdi-alert-octagon"
        type="error"
        variant="tonal"
      >{{ t('driverScoring.zeroToleranceHint') }}</v-alert>

      <v-alert
        v-if="data.current?.grade"
        class="mb-3"
        density="compact"
        :type="['D', 'E'].includes(data.current.grade) ? 'warning' : 'info'"
        variant="tonal"
      >{{ t(`driverScoring.gradeAction.${data.current.grade}`) }}</v-alert>

      <v-row v-if="data.current" dense>
        <v-col v-for="c in CATEGORIES" :key="c" cols="6" md="3">
          <v-card class="pa-3">
            <div class="text-caption text-medium-emphasis">{{ t(`driverScoring.category.${c}`) }}</div>

            <div v-if="data.current.scores?.[c] !== null && data.current.scores?.[c] !== undefined">
              <div class="text-h5 font-weight-bold">{{ formatScore(data.current.scores[c]) }}</div>
              <v-progress-linear :color="scoreColor(data.current.scores[c])" height="6" :model-value="data.current.scores[c]" rounded />
            </div>

            <div v-else class="text-body-2 text-disabled mt-1">{{ c === 'safety' || c === 'efficiency' ? t('driverScoring.categoryPending') : t('driverScoring.notMeasured') }}</div>
          </v-card>
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" md="5">
          <v-card class="pa-4 fill-height">
            <div class="text-subtitle-1 mb-1">{{ t('driverScoring.profile.trend') }}</div>

            <apexchart
              v-if="trendChart.series[0].data.length > 0"
              height="240"
              :options="trendChart.options"
              :series="trendChart.series"
              type="line"
            />
          </v-card>
        </v-col>

        <v-col cols="12" md="7">
          <v-card class="fill-height">
            <div class="text-subtitle-1 pa-4 pb-0">{{ t('driverScoring.profile.events') }}</div>

            <div class="ds-events">
              <v-table density="compact">
                <tbody>
                  <tr v-for="e in data.events" :key="e.id">
                    <td>{{ formatDateTime(e.occurred_at) }}</td>
                    <td>{{ t(`driverScoring.type.${e.type}`) }}<span v-if="e.speed_kmh"> · {{ Number(e.speed_kmh).toFixed(0) }} km/j</span></td>
                    <td><v-chip :color="{ NEW: 'warning', VALID: 'error', FALSE_ALARM: 'success', EXCLUDED: 'default' }[e.review_status]" size="x-small" variant="tonal">{{ t(`driverScoring.status.${e.review_status}`) }}</v-chip></td>
                    <td><a v-if="mapsLink(e.latitude, e.longitude)" :href="mapsLink(e.latitude, e.longitude)" rel="noopener" target="_blank"><v-icon icon="mdi-map-marker-outline" size="small" /></a></td>
                  </tr>

                  <tr v-if="data.events.length === 0"><td class="text-medium-emphasis">—</td></tr>
                </tbody>
              </v-table>
            </div>
          </v-card>
        </v-col>
      </v-row>

      <v-card class="mt-4">
        <div class="text-subtitle-1 pa-4 pb-0">{{ t('driverScoring.profile.trips') }}</div>

        <v-data-table
          class="ds-table"
          density="compact"
          :headers="tripHeaders"
          :items="data.trips"
          :items-per-page="10"
        >
          <template #item.started_at="{ item }">{{ formatDateTime(item.started_at) }}</template>

          <template #item.no_spj="{ item }">
            <router-link class="text-decoration-none" :to="`/shipments/${item.id_dsd}`">{{ item.no_spj ?? item.id_dsd }}</router-link>

            <v-icon
              v-if="item.has_zero_tolerance"
              class="ml-1"
              color="error"
              icon="mdi-alert-octagon"
              size="small"
            />
          </template>

          <template v-for="c in ['behavior', 'sop']" :key="c" #[`item.cat_${c}`]="{ item }">
            <v-chip v-if="item.scores?.[c] !== null && item.scores?.[c] !== undefined" :color="scoreColor(item.scores[c])" size="small" variant="tonal">{{ formatScore(item.scores[c]) }}</v-chip>
            <span v-else class="text-disabled">—</span>
          </template>

          <template #item.points="{ item }">{{ pointsText(item) }}</template>
          <template #item.final_score="{ item }"><span class="font-weight-bold">{{ formatScore(item.final_score) }}</span></template>
          <template #item.grade="{ item }"><v-chip v-if="item.grade" :color="gradeColor(item.grade)" size="small" variant="flat">{{ item.grade }}</v-chip></template>
        </v-data-table>
      </v-card>
    </template>
  </div>
</template>

<style scoped>
.ds-events {
  max-height: 280px;
  overflow-y: auto;
}

.ds-table :deep(td),
.ds-table :deep(th) {
  white-space: nowrap;
}
</style>
