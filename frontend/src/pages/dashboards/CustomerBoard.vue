<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useTheme } from 'vuetify'
  import { logisticsApi } from '@/api/logistics'
  import KpiCard from '@/components/KpiCard.vue'
  import { useAuthStore } from '@/stores/auth'
  import { baseChart, num, pct } from '@/utils/charts'
  import { formatDate } from '@/utils/format'

  // Customer Experience: scorecard layanan per customer (OTIF, losses, laytime, akurasi ETA, e-POD, komplain).
  const props = defineProps({ branchId: { type: Number, default: null }, period: { type: String, required: true } })
  const emit = defineEmits(['simulation'])
  const { t } = useI18n()
  const theme = useTheme()
  const auth = useAuthStore()
  const canManage = computed(() => auth.hasPermission('complaint.manage'))

  const data = ref(null)
  const loading = ref(true)
  const complaints = ref([])

  async function load () {
    loading.value = true
    try {
      data.value = (await logisticsApi.dashboard('customer', { branch_id: props.branchId ?? undefined, period: props.period })).data.data
      complaints.value = (await logisticsApi.complaints({ per_page: 8 })).data.data
      emit('simulation', !!data.value.simulation)
    } finally {
      loading.value = false
    }
  }
  onMounted(load)

  const k = computed(() => data.value?.kpis)
  const tg = computed(() => data.value?.targets ?? {})
  const colors = computed(() => theme.current.value.colors)
  const bad = (v, target, higherIsBetter = true) => v !== null && (higherIsBetter ? v < target : v > target)

  const etaChart = computed(() => {
    const w = data.value?.weekly_eta ?? []

    return {
      series: [{ name: t('lg.cust.etaAccuracy'), data: w.map(x => x.eta_accuracy_pct) }],
      options: {
        ...baseChart(theme),
        colors: [colors.value.primary],
        stroke: { width: 3 },
        markers: { size: 5 },
        dataLabels: { enabled: true, formatter: v => (v === null ? '' : `${v}%`) },
        xaxis: { categories: w.map(x => x.week) },
        yaxis: { min: 40, max: 100, labels: { formatter: v => `${v}%` } },
        annotations: { yaxis: [{ y: tg.value.eta_accuracy_pct, borderColor: colors.value.success, strokeDashArray: 4, label: { text: t('lg.target', { v: `${tg.value.eta_accuracy_pct}%` }), style: { color: '#fff', background: colors.value.success } } }] },
      },
    }
  })
  const typeChart = computed(() => {
    const e = Object.entries(data.value?.complaint_types ?? {})

    return {
      series: [{ name: t('lg.cust.complaints'), data: e.map(([, n]) => n) }],
      options: { ...baseChart(theme), colors: [colors.value.primary], plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '60%' } }, dataLabels: { enabled: true }, xaxis: { categories: e.map(([key]) => t(`lg.cust.type.${key}`)) } },
      empty: e.length === 0,
    }
  })

  // Komplain
  const dlg = ref(false)
  const form = ref({ customer: '', no_spj: '', type: 'keterlambatan', description: '' })
  const saving = ref(false)
  const err = ref('')
  const types = ['keterlambatan', 'selisih_volume', 'dokumen_pod', 'perilaku_driver', 'lainnya']
  async function save () {
    saving.value = true
    err.value = ''
    try {
      await logisticsApi.addComplaint(form.value)
      dlg.value = false
      form.value = { customer: '', no_spj: '', type: 'keterlambatan', description: '' }
      await load()
    } catch (error) {
      err.value = error.response?.data?.message ?? 'Error'
    } finally {
      saving.value = false
    }
  }
  async function close (c) {
    const resolution = globalThis.prompt(t('lg.cust.resolution'))
    if (resolution) {
      await logisticsApi.closeComplaint(c.id, resolution)
      await load()
    }
  }
</script>

<template>
  <div>
    <v-progress-linear v-if="loading" indeterminate />

    <template v-if="data">
      <v-row dense>
        <v-col cols="6" md>
          <KpiCard
            :alert="bad(k.eta_accuracy_pct, tg.eta_accuracy_pct)"
            icon="mdi-clock-check-outline"
            :label="t('lg.cust.etaAccuracyTol', { m: tg.eta_tolerance_minutes })"
            :sub="t('lg.target', { v: `${tg.eta_accuracy_pct}%` })"
            :value="pct(k.eta_accuracy_pct)"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="bad(k.epod_hours, tg.epod_hours, false)"
            icon="mdi-file-sign"
            :label="t('lg.cust.unloadToEpod')"
            :sub="t('lg.target', { v: `≤ ${tg.epod_hours} ${t('lg.hour')}` })"
            :value="k.epod_hours === null ? '—' : `${num(k.epod_hours, 1)} ${t('lg.hour')}`"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard icon="mdi-receipt-text-clock-outline" :label="t('lg.cust.podToInvoice')" :sub="t('lg.cust.invoicePending')" :value="k.pod_to_invoice_days === null ? '—' : `${num(k.pod_to_invoice_days, 1)} ${t('lg.day')}`" />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="bad(k.complaints_per_100, tg.complaint_per_100, false)"
            icon="mdi-message-alert-outline"
            :label="t('lg.cust.complaintPer100')"
            :sub="t('lg.target', { v: `≤ ${tg.complaint_per_100}` }) + ` · ${k.complaints}/${k.trips}`"
            :value="num(k.complaints_per_100, 1)"
          />
        </v-col>

        <v-col cols="6" md>
          <KpiCard
            :alert="bad(k.otif_pct, tg.otif_pct)"
            icon="mdi-package-variant-closed-check"
            label="OTIF"
            :sub="t('lg.target', { v: `${tg.otif_pct}%` })"
            :value="pct(k.otif_pct)"
          />
        </v-col>
      </v-row>

      <v-row class="mt-1">
        <v-col cols="12" lg="7">
          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">{{ t('lg.cust.scorecard') }} <span class="text-caption text-medium-emphasis">· {{ t('lg.cust.activeCustomers', { n: k.customers }) }}</span></div>

            <div class="table-scroll">
              <v-table density="compact">
                <thead>
                  <tr><th>{{ t('driverScoring.col.customer') }}</th><th>{{ t('lg.cust.segment') }}</th><th class="text-end">{{ t('lg.cust.volumeKl') }}</th><th class="text-end">OTIF</th><th class="text-end">Losses</th><th class="text-end">Laytime ({{ t('lg.hour') }})</th><th class="text-end">ETA</th><th class="text-end">e-POD ({{ t('lg.hour') }})</th><th class="text-end">{{ t('lg.cust.complaints') }}</th></tr>
                </thead>

                <tbody>
                  <tr v-for="r in data.rows" :key="r.customer" :class="(r.complaints > 2 || bad(r.otif_pct, tg.otif_pct)) ? 'hot-row' : ''">
                    <td class="font-weight-medium">{{ r.customer }}</td>
                    <td>{{ r.segment ? t(`lg.cust.seg.${r.segment}`) : '—' }}</td>
                    <td class="text-end">{{ num(r.volume_kl) }}</td>
                    <td class="text-end" :class="bad(r.otif_pct, tg.otif_pct) ? 'text-error font-weight-bold' : 'text-success'">{{ pct(r.otif_pct) }}</td>
                    <td class="text-end">{{ r.losses_pct === null ? '—' : `${num(r.losses_pct, 2)}%` }}</td>
                    <td class="text-end" :class="bad(r.laytime_hours, tg.laytime_limit_hours, false) ? 'text-error font-weight-bold' : ''">{{ num(r.laytime_hours, 1) }}</td>
                    <td class="text-end" :class="bad(r.eta_accuracy_pct, tg.eta_accuracy_pct) ? 'text-error font-weight-bold' : 'text-success'">{{ pct(r.eta_accuracy_pct) }}</td>
                    <td class="text-end">{{ num(r.epod_hours, 1) }}</td>
                    <td class="text-end" :class="r.complaints > 2 ? 'text-error font-weight-bold' : ''">{{ r.complaints }}</td>
                  </tr>

                  <tr v-if="data.rows.length === 0"><td class="text-medium-emphasis" colspan="9">{{ t('driverScoring.noData') }}</td></tr>
                </tbody>
              </v-table>
            </div>

            <v-alert
              v-for="i in data.insights"
              :key="i"
              class="mt-3"
              density="compact"
              type="info"
              variant="tonal"
            ><strong>Insight:</strong> {{ i }}</v-alert>
          </v-card>
        </v-col>

        <v-col cols="12" lg="5">
          <v-card class="pa-4 mb-4">
            <div class="text-subtitle-1">{{ t('lg.cust.etaWeekly') }}</div>
            <apexchart height="220" :options="etaChart.options" :series="etaChart.series" type="line" />
          </v-card>

          <v-card class="pa-4">
            <div class="text-subtitle-1 mb-2">{{ t('lg.cust.complaintTypes') }}</div>

            <apexchart
              v-if="!typeChart.empty"
              height="170"
              :options="typeChart.options"
              :series="typeChart.series"
              type="bar"
            />

            <div v-else class="text-medium-emphasis">—</div>
          </v-card>
        </v-col>
      </v-row>

      <v-card class="mt-4">
        <div class="d-flex align-center pa-4 pb-0">
          <div class="text-subtitle-1">{{ t('lg.cust.recentComplaints') }}</div>
          <v-spacer />

          <v-btn
            v-if="canManage"
            color="primary"
            prepend-icon="mdi-plus"
            variant="tonal"
            @click="dlg = true"
          >{{ t('lg.cust.addComplaint') }}</v-btn>
        </div>

        <v-table density="compact">
          <thead><tr><th>{{ t('driverScoring.col.time') }}</th><th>{{ t('driverScoring.col.customer') }}</th><th>{{ t('driverScoring.col.type') }}</th><th>SPJ</th><th>{{ t('driverScoring.col.status') }}</th><th v-if="canManage" /></tr></thead>

          <tbody>
            <tr v-for="c in complaints" :key="c.id">
              <td>{{ formatDate(c.reported_at) }}</td><td>{{ c.customer }}</td><td>{{ t(`lg.cust.type.${c.type}`) }}</td><td>{{ c.no_spj ?? '—' }}</td>
              <td><v-chip :color="c.status === 'open' ? 'warning' : 'success'" size="x-small" variant="tonal">{{ t(`lg.cust.cstatus.${c.status}`) }}</v-chip></td>
              <td v-if="canManage" class="text-end"><v-btn v-if="c.status === 'open'" size="x-small" variant="tonal" @click="close(c)">{{ t('lg.cust.closeComplaint') }}</v-btn></td>
            </tr>

            <tr v-if="complaints.length === 0"><td class="text-medium-emphasis" colspan="6">—</td></tr>
          </tbody>
        </v-table>
      </v-card>
    </template>

    <v-dialog v-model="dlg" max-width="480">
      <v-card>
        <v-card-title>{{ t('lg.cust.addComplaint') }}</v-card-title>

        <v-card-text>
          <v-text-field v-model="form.customer" :label="t('driverScoring.col.customer')" />
          <v-text-field v-model="form.no_spj" hint="Opsional — menautkan ke trip, cabang & driver" :label="t('lg.cust.spjOptional')" persistent-hint />
          <v-select v-model="form.type" class="mt-3" :items="types.map(x => ({ value: x, title: t(`lg.cust.type.${x}`) }))" :label="t('driverScoring.col.type')" />
          <v-textarea v-model="form.description" :error-messages="err" :label="t('lg.cust.description')" rows="2" />
        </v-card-text>

        <v-card-actions><v-spacer /><v-btn @click="dlg = false">{{ t('common.cancel') }}</v-btn><v-btn color="primary" :loading="saving" variant="flat" @click="save">{{ t('driverScoring.review.save') }}</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.hot-row {
  background: rgba(var(--v-theme-error), 0.06);
}

.table-scroll {
  overflow-x: auto;
}
</style>
