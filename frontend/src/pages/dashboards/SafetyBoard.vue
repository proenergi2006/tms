<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useTheme } from 'vuetify'
  import { logisticsApi } from '@/api/logistics'
  import KpiCard from '@/components/KpiCard.vue'
  import { useAuthStore } from '@/stores/auth'
  import { baseChart, num, pct } from '@/utils/charts'
  import { formatDate } from '@/utils/format'

  // Driver Safety: skor mingguan per driver, ranking 5 terbaik/terbawah (+Δ minggu), tren event per 100 km,
  // komposisi event, kepatuhan P2H, dan tindak lanjut coaching.
  const props = defineProps({ branchId: { type: Number, default: null } })
  const emit = defineEmits(['simulation'])
  const { t } = useI18n()
  const theme = useTheme()
  const auth = useAuthStore()
  const canCoach = computed(() => auth.hasPermission('driver-score.review'))

  const data = ref(null)
  const loading = ref(true)
  const weekDate = ref(null)

  async function load () {
    loading.value = true
    try {
      data.value = (await logisticsApi.dashboard('safety', { branch_id: props.branchId ?? undefined, date: weekDate.value ?? undefined })).data.data
      emit('simulation', !!data.value.simulation)
    } finally {
      loading.value = false
    }
  }
  onMounted(load)

  const k = computed(() => data.value?.kpis)
  const tg = computed(() => data.value?.targets ?? {})
  const colors = computed(() => theme.current.value.colors)

  const trend = computed(() => {
    const d = data.value?.trend ?? []
    const markers = (data.value?.markers ?? []).map(m => {
      const idx = d.findIndex(w => w.week_start >= m.date)

      return idx === -1 ? null : { x: d[idx].week, borderColor: colors.value.warning, label: { text: m.label, style: { color: '#fff', background: colors.value.warning } } }
    }).filter(Boolean)

    return {
      series: [{ name: t('lg.safety.eventsPer100'), data: d.map(w => w.events_per_100km) }],
      options: {
        ...baseChart(theme),
        colors: [colors.value.primary],
        stroke: { width: 3 },
        markers: { size: 5 },
        dataLabels: { enabled: true, formatter: v => (v === null ? '' : Number(v).toFixed(1)) },
        xaxis: { categories: d.map(w => w.week) },
        yaxis: { min: 0, labels: { formatter: v => Number(v).toFixed(1) } },
        annotations: { xaxis: markers },
      },
    }
  })

  const COMP_COLOR = { distraksi: '#8FA8D6', harsh_braking: '#1B2A4A', overspeed: '#E0A030', fcw: '#EF7B2E', kantuk: '#D32F2F', lainnya: '#9E9E9E' }

  // Ranking driver
  function scoreColor (v) {
    if (v >= 90) return 'success'
    if (v >= (tg.value.safety_good_score ?? 80)) return 'info'

    return v >= 60 ? 'warning' : 'error'
  }

  // Coaching
  const dlg = ref(false)
  const target = ref(null)
  const reason = ref('')
  const doneDlg = ref(false)
  const doneItem = ref(null)
  const result = ref('')

  function startCoach (d) {
    target.value = d
    reason.value = t('lg.safety.defaultReason', { score: d.score })
    dlg.value = true
  }
  async function saveCoach () {
    await logisticsApi.addCoaching({ syop_driver_id: target.value.syop_driver_id, reason: reason.value })
    dlg.value = false
    await load()
  }
  async function finishCoach () {
    if (!result.value.trim()) return
    await logisticsApi.completeCoaching(doneItem.value.id, result.value)
    doneDlg.value = false
    result.value = ''
    await load()
  }
  const coachColor = s => (s === 'OVERDUE' ? 'error' : (s === 'DONE' ? 'success' : 'warning'))
</script>

<template>
  <div>
    <v-progress-linear v-if="loading" indeterminate />

    <template v-if="data">
      <v-alert
        v-if="data.provisional?.pending_events > 0 || data.provisional?.km_from_mceasy > 0"
        class="mb-3"
        density="compact"
        type="info"
        variant="tonal"
      >
        <div v-if="data.provisional.pending_events > 0">{{ t('lg.safetyProvisional', { n: data.provisional.pending_events }) }}</div>
        <div v-if="data.provisional.km_from_mceasy > 0">{{ t('lg.safetyKmMceasy', { n: data.provisional.km_from_mceasy }) }}</div>
      </v-alert>

      <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.safety.week') }}: {{ formatDate(data.week_start) }} – {{ formatDate(data.week_end) }} · {{ t('lg.safety.formula') }}</div>

      <v-row dense>
        <v-col cols="6" md>
          <KpiCard icon="mdi-shield-star-outline" :label="t('lg.safety.avg')" :sub="k.prev_avg_score !== null ? t('lg.safety.lastWeek', { v: num(k.prev_avg_score, 0) }) : ''" :value="num(k.avg_score, 0)" />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="k.good_driver_pct !== null && k.good_driver_pct < tg.safety_good_driver_pct"
            icon="mdi-account-check-outline"
            :label="t('lg.safety.goodDrivers', { n: tg.safety_good_score })"
            :sub="t('lg.target', { v: `${tg.safety_good_driver_pct}%` })"
            :value="pct(k.good_driver_pct)"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="k.fatigue_events > 0"
            icon="mdi-sleep"
            :label="t('lg.safety.fatigue')"
            :sub="t('lg.safety.fatigueSub', { d: k.fatigue_drivers, n: k.fatigue_night_drivers })"
            :value="k.fatigue_events"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="k.p2h_compliance_pct !== null && k.p2h_compliance_pct < tg.p2h_compliance_pct"
            icon="mdi-clipboard-check-outline"
            :label="t('lg.safety.p2h')"
            :sub="t('lg.target', { v: `${tg.p2h_compliance_pct}%` })"
            :value="pct(k.p2h_compliance_pct)"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="k.work_hour_violations > 0"
            icon="mdi-clock-alert-outline"
            :label="t('lg.safety.workHours')"
            :sub="t('lg.safety.workHoursSub')"
            :value="k.work_hour_violations"
          />
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="7">
          <v-card class="pa-4">
            <div class="text-subtitle-1">{{ t('lg.safety.ranking') }} <span class="text-caption text-medium-emphasis">· {{ t('lg.safety.rankingSub', { n: k.drivers }) }}</span></div>

            <v-table class="mt-2" density="compact">
              <thead><tr><th>#</th><th>{{ t('driverScoring.col.driver') }}</th><th>{{ t('driverScoring.col.branch') }}</th><th style="width: 34%">Safety score</th><th class="text-end">{{ t('lg.safety.fatigueShort') }}</th><th class="text-end">Δ</th><th v-if="canCoach" /></tr></thead>

              <tbody>
                <tr v-for="(d, i) in data.top" :key="`t${d.syop_driver_id}`">
                  <td>{{ i + 1 }}</td>
                  <td><router-link class="text-decoration-none" :to="`/driver-scoring/${d.syop_driver_id}`">{{ d.name }}</router-link></td>
                  <td>{{ d.branch }}</td>
                  <td><div class="d-flex align-center ga-2"><v-progress-linear :color="scoreColor(d.score)" height="8" :model-value="d.score" rounded /><strong>{{ num(d.score) }}</strong></div></td>
                  <td class="text-end">{{ d.fatigue }}</td>
                  <td class="text-end" :class="d.delta > 0 ? 'text-success' : (d.delta < 0 ? 'text-error' : '')">{{ d.delta === null ? '—' : (d.delta > 0 ? '+' : '') + num(d.delta, 0) }}</td>
                  <td v-if="canCoach" />
                </tr>

                <tr v-if="data.bottom.length > 0"><td class="text-center text-medium-emphasis" colspan="7">… {{ t('lg.safety.needCoaching') }} …</td></tr>

                <tr v-for="(d, i) in data.bottom" :key="`b${d.syop_driver_id}`" class="bg-red-lighten-5-soft">
                  <td>{{ k.drivers - i }}</td>
                  <td><router-link class="text-decoration-none" :to="`/driver-scoring/${d.syop_driver_id}`">{{ d.name }}</router-link></td>
                  <td>{{ d.branch }}</td>
                  <td><div class="d-flex align-center ga-2"><v-progress-linear :color="scoreColor(d.score)" height="8" :model-value="d.score" rounded /><strong>{{ num(d.score) }}</strong></div></td>
                  <td class="text-end">{{ d.fatigue }}</td>
                  <td class="text-end" :class="d.delta > 0 ? 'text-success' : (d.delta < 0 ? 'text-error' : '')">{{ d.delta === null ? '—' : (d.delta > 0 ? '+' : '') + num(d.delta, 0) }}</td>
                  <td v-if="canCoach" class="text-end"><v-btn :disabled="d.has_coaching" size="x-small" variant="tonal" @click="startCoach(d)">{{ d.has_coaching ? t('lg.safety.hasCoaching') : t('lg.safety.coach') }}</v-btn></td>
                </tr>
              </tbody>
            </v-table>

            <v-alert
              v-if="data.decision"
              class="mt-3"
              density="compact"
              type="info"
              variant="tonal"
            >
              <strong>{{ t('lg.safety.decision') }}:</strong> {{ t('lg.safety.decisionText', { c: data.decision.coach_count, r: data.decision.reward_count }) }}
            </v-alert>
          </v-card>
        </v-col>

        <v-col cols="12" lg="5">
          <v-card class="pa-4 mb-4">
            <div class="text-subtitle-1">{{ t('lg.safety.trend') }}</div>
            <apexchart height="230" :options="trend.options" :series="trend.series" type="line" />
          </v-card>

          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">{{ t('lg.safety.composition') }}</div>
            <div v-if="data.composition.length === 0" class="text-medium-emphasis">{{ t('driverScoring.noData') }}</div>

            <div v-else>
              <div class="d-flex rounded overflow-hidden" style="height: 34px">
                <div
                  v-for="c in data.composition"
                  :key="c.key"
                  class="d-flex align-center justify-center text-white text-caption font-weight-bold"
                  :style="{ width: `${c.pct}%`, background: COMP_COLOR[c.key], minWidth: '28px' }"
                  :title="`${t(`lg.safety.comp.${c.key}`)}: ${c.count}`"
                >{{ c.pct }}%</div>
              </div>

              <div class="d-flex flex-wrap ga-3 mt-2 text-caption">
                <span v-for="c in data.composition" :key="c.key" class="d-flex align-center ga-1"><span class="comp-dot" :style="{ background: COMP_COLOR[c.key] }" />{{ t(`lg.safety.comp.${c.key}`) }} ({{ c.count }})</span>
              </div>
            </div>
          </v-card>
        </v-col>
      </v-row>

      <v-card class="mt-4">
        <div class="text-subtitle-1 pa-4 pb-0">{{ t('lg.safety.coachingTasks') }}</div>

        <v-table density="compact">
          <thead><tr><th>{{ t('driverScoring.col.driver') }}</th><th>{{ t('lg.safety.reason') }}</th><th>{{ t('lg.safety.due') }}</th><th>{{ t('driverScoring.col.status') }}</th><th v-if="canCoach" /></tr></thead>

          <tbody>
            <tr v-for="c in data.coaching" :key="c.id">
              <td>{{ c.driver_name }}</td><td>{{ c.reason }}</td><td>{{ formatDate(c.due_date) }}</td>
              <td><v-chip :color="coachColor(c.status)" size="x-small" variant="tonal">{{ t(`lg.safety.coachStatus.${c.status}`) }}</v-chip></td>
              <td v-if="canCoach" class="text-end"><v-btn size="x-small" variant="tonal" @click="doneItem = c; doneDlg = true">{{ t('lg.safety.finish') }}</v-btn></td>
            </tr>

            <tr v-if="data.coaching.length === 0"><td class="text-medium-emphasis" colspan="5">—</td></tr>
          </tbody>
        </v-table>
      </v-card>
    </template>

    <v-dialog v-model="dlg" max-width="460">
      <v-card v-if="target">
        <v-card-title>{{ t('lg.safety.coach') }}: {{ target.name }}</v-card-title>

        <v-card-text>
          <div class="text-caption mb-2">{{ t('lg.safety.dueHint') }}</div>
          <v-textarea v-model="reason" :label="t('lg.safety.reason')" rows="2" />
        </v-card-text>

        <v-card-actions><v-spacer /><v-btn @click="dlg = false">{{ t('common.cancel') }}</v-btn><v-btn color="primary" variant="flat" @click="saveCoach">{{ t('driverScoring.review.save') }}</v-btn></v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="doneDlg" max-width="460">
      <v-card>
        <v-card-title>{{ t('lg.safety.finish') }}</v-card-title>
        <v-card-text><v-textarea v-model="result" :label="t('lg.safety.result')" rows="2" /></v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="doneDlg = false">{{ t('common.cancel') }}</v-btn><v-btn color="primary" variant="flat" @click="finishCoach">{{ t('driverScoring.review.save') }}</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.comp-dot {
  border-radius: 2px;
  display: inline-block;
  height: 10px;
  width: 10px;
}

.bg-red-lighten-5-soft {
  background: rgba(var(--v-theme-error), 0.06);
}
</style>
