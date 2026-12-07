<script setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { driverScoringApi } from '@/api/driverScoring'
  import { useAuthStore } from '@/stores/auth'
  import { mapsLink } from '@/utils/driverScoring'
  import { formatDateTime } from '@/utils/format'

  // Antrean review event (FR-DRV-02): Tim Fleet menandai Valid / False alarm /
  // Dikecualikan. Hanya Valid yang mengurangi skor (BR-03).
  const props = defineProps({ period: { type: String, required: true } })
  const { t } = useI18n()
  const auth = useAuthStore()
  const canReview = computed(() => auth.hasPermission('driver-score.review'))

  const loading = ref(true)
  const items = ref([])
  const total = ref(0)
  const page = ref(1)
  const perPage = ref(20)
  const status = ref('NEW')
  const type = ref(null)
  const autoDays = ref(3)

  const TYPE_KEYS = [
    'speeding', 'harsh_braking', 'harsh_acceleration', 'insufficient_rest', 'long_stop', 'p2h_berangkat_missing', 'p2h_pulang_missing', 'pod_incomplete', 'late_delivery', 'route_deviation',
    'dms_fatigue_l1', 'dms_fatigue_l2', 'dms_phone', 'dms_smoking', 'dms_seatbelt', 'camera_blocked', 'adas_forward_collision', 'adas_lane_departure',
    'harsh_cornering', 'manhole_outside_geofence', 'bottom_loading_unauthorized', 'route_deviation', 'fuel_over_standard', 'idle_over_15_min',
  ]
  const typeItems = computed(() => TYPE_KEYS.map(k => ({ value: k, title: t(`driverScoring.type.${k}`) })))
  const statusItems = computed(() => [
    { value: null, title: t('driverScoring.review.allStatus') },
    ...['NEW', 'VALID', 'FALSE_ALARM', 'EXCLUDED'].map(s => ({ value: s, title: t(`driverScoring.status.${s}`) })),
  ])
  const STATUS_COLOR = { NEW: 'warning', VALID: 'error', FALSE_ALARM: 'success', EXCLUDED: 'default' }

  async function load () {
    loading.value = true
    try {
      const { data } = await driverScoringApi.events({ period: props.period, status: status.value ?? undefined, type: type.value ?? undefined, page: page.value, per_page: perPage.value })
      items.value = data.data
      total.value = data.meta.total
    } finally {
      loading.value = false
    }
  }
  onMounted(async () => {
    try {
      autoDays.value = (await driverScoringApi.config()).data.current.settings.auto_valid_days
    } catch { /* teks bantuan saja, tidak kritis */ }
    load()
  })
  watch([status, type], () => {
    page.value = 1
    load()
  })

  const headers = computed(() => [
    { title: t('driverScoring.col.time'), key: 'occurred_at', sortable: false },
    { title: t('driverScoring.col.driver'), key: 'driver_name', sortable: false },
    { title: t('driverScoring.col.type'), key: 'type', sortable: false },
    { title: t('driverScoring.col.detail'), key: 'detail', sortable: false },
    { title: t('driverScoring.col.spj'), key: 'no_spj', sortable: false },
    { title: t('driverScoring.col.status'), key: 'review_status', sortable: false },
    ...(canReview.value ? [{ title: t('driverScoring.col.action'), key: 'actions', sortable: false, align: 'end' }] : []),
  ])

  function detailText (e) {
    const parts = []
    if (e.speed_kmh) parts.push(`${Number(e.speed_kmh).toFixed(0)} km/j`)
    if (e.detail?.duration_minutes) parts.push(`${e.detail.duration_minutes} m`)
    if (e.detail?.rest_hours !== undefined && e.detail.rest_hours !== null) parts.push(`${e.detail.rest_hours} j`)
    if (e.detail?.likely_app_backgrounded) parts.push('app ditutup?')

    return parts.join(' · ') || '-'
  }

  // Dialog review
  const dialog = ref(false)
  const target = ref(null)
  const choice = ref('VALID')
  const note = ref('')
  const saving = ref(false)
  const error = ref('')

  function open (event, decision) {
    target.value = event
    choice.value = decision
    note.value = ''
    error.value = ''
    dialog.value = true
  }

  async function save () {
    if (choice.value !== 'VALID' && !note.value.trim()) {
      error.value = t('driverScoring.review.note')

      return
    }
    saving.value = true
    try {
      await driverScoringApi.review(target.value.id, { status: choice.value, note: note.value || null })
      dialog.value = false
      await load()
    } catch (error_) {
      error.value = error_.response?.data?.message ?? 'Error'
    } finally {
      saving.value = false
    }
  }
</script>

<template>
  <div>
    <v-alert class="mb-3" density="compact" type="info" variant="tonal">{{ t('driverScoring.eventsHint', { days: autoDays }) }}</v-alert>

    <v-card>
      <div class="d-flex align-center flex-wrap ga-2 pa-4 pb-0">
        <v-select
          v-model="status"
          density="compact"
          hide-details
          :items="statusItems"
          max-width="200"
        />

        <v-select
          v-model="type"
          clearable
          density="compact"
          hide-details
          :items="typeItems"
          max-width="280"
          :placeholder="t('driverScoring.review.allType')"
        />
      </div>

      <v-data-table-server
        v-model:items-per-page="perPage"
        v-model:page="page"
        density="compact"
        :headers="headers"
        :items="items"
        :items-length="total"
        :loading="loading"
        @update:options="load"
      >
        <template #item.occurred_at="{ item }">{{ formatDateTime(item.occurred_at) }}</template>

        <template #item.driver_name="{ item }">
          <router-link class="text-decoration-none" :to="`/driver-scoring/${item.syop_driver_id}?period=${period}`">{{ item.driver_name ?? item.syop_driver_id }}</router-link>
        </template>

        <template #item.type="{ item }">
          {{ t(`driverScoring.type.${item.type}`) }}
          <v-chip class="ml-1" size="x-small" variant="outlined">L{{ item.level }}</v-chip>

          <v-chip
            v-if="item.source === 'vendor'"
            class="ml-1"
            color="info"
            size="x-small"
            variant="tonal"
          >{{ t('driverScoring.cfg.vendor') }}</v-chip>
        </template>

        <template #item.detail="{ item }">
          {{ detailText(item) }}
          <a
            v-if="mapsLink(item.latitude, item.longitude)"
            class="ml-1"
            :href="mapsLink(item.latitude, item.longitude)"
            rel="noopener"
            target="_blank"
            :title="t('driverScoring.openMap')"
          ><v-icon icon="mdi-map-marker-outline" size="small" /></a>
        </template>

        <template #item.no_spj="{ item }">
          <router-link v-if="item.id_dsd" class="text-decoration-none" :to="`/shipments/${item.id_dsd}`">{{ item.no_spj ?? item.id_dsd }}</router-link>
          <span v-else>-</span>
        </template>

        <template #item.review_status="{ item }">
          <v-chip :color="STATUS_COLOR[item.review_status]" size="small" variant="tonal">{{ t(`driverScoring.status.${item.review_status}`) }}</v-chip>
          <div v-if="item.review_note" class="text-caption text-medium-emphasis">{{ item.review_note }}</div>
        </template>

        <template #item.actions="{ item }">
          <v-btn color="error" size="x-small" variant="tonal" @click="open(item, 'VALID')">{{ t('driverScoring.review.valid') }}</v-btn>

          <v-btn
            class="mx-1"
            color="success"
            size="x-small"
            variant="tonal"
            @click="open(item, 'FALSE_ALARM')"
          >{{ t('driverScoring.review.falseAlarm') }}</v-btn>

          <v-btn size="x-small" variant="tonal" @click="open(item, 'EXCLUDED')">{{ t('driverScoring.review.excluded') }}</v-btn>
        </template>
      </v-data-table-server>
    </v-card>

    <v-dialog v-model="dialog" max-width="460">
      <v-card v-if="target">
        <v-card-title>{{ t('driverScoring.review.title') }}</v-card-title>

        <v-card-text>
          <div class="mb-2"><strong>{{ target.driver_name }}</strong> — {{ t(`driverScoring.type.${target.type}`) }} · {{ formatDateTime(target.occurred_at) }}</div>

          <v-btn-toggle
            v-model="choice"
            class="mb-3"
            color="primary"
            density="compact"
            mandatory
            variant="outlined"
          >
            <v-btn value="VALID">{{ t('driverScoring.review.valid') }}</v-btn>
            <v-btn value="FALSE_ALARM">{{ t('driverScoring.review.falseAlarm') }}</v-btn>
            <v-btn value="EXCLUDED">{{ t('driverScoring.review.excluded') }}</v-btn>
          </v-btn-toggle>

          <v-textarea v-model="note" :error-messages="error" :label="t('driverScoring.review.note')" rows="2" />
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn @click="dialog = false">{{ t('common.cancel') }}</v-btn>
          <v-btn color="primary" :loading="saving" variant="flat" @click="save">{{ t('driverScoring.review.save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>
