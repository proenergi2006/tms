<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'

  // Notifikasi McEasy: SEMUA kode alert dari GET /notifications apa adanya (hanya-baca),
  // termasuk yang belum dipetakan ke alert TMS.
  const { t, locale } = useI18n()
  const day = d => d.toISOString().slice(0, 10)
  const today = new Date()
  const from = ref(day(new Date(today.getTime() - 86_400_000)))
  const to = ref(day(today))
  const plate = ref(null)
  const code = ref(null)
  const units = ref([])
  const catalog = ref([])
  const rows = ref([])
  const total = ref(0)
  const page = ref(1)
  const perPage = ref(25)
  const loading = ref(false)
  const note = ref('')
  const error = ref('')

  const headers = computed(() => [
    { title: t('mcNotif.time'), key: 'at', sortable: false },
    { title: t('mcNotif.plate'), key: 'plate', sortable: false },
    { title: t('mcNotif.alert'), key: 'name', sortable: false },
    { title: t('mcNotif.driver'), key: 'driver', sortable: false },
    { title: t('mcNotif.value'), key: 'value', sortable: false },
    { title: t('mcNotif.location'), key: 'geofence', sortable: false },
    { title: t('mcNotif.media'), key: 'media', sortable: false },
    { title: t('mcNotif.tms'), key: 'mapped', sortable: false },
  ])

  const codeItems = computed(() => catalog.value.map(c => ({ title: `${c.code} · ${c.name}`, value: c.code })))
  const mappedCount = computed(() => catalog.value.filter(c => c.mapped).length)
  const fmt = iso => (iso ? new Date(iso).toLocaleString(locale.value === 'en' ? 'en-US' : 'id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '-')
  // Ikon + warna per kelompok kode alert McEasy.
  const GROUPS = [
    { key: 'sos', codes: [11], icon: 'mdi-alarm-light', color: '#D32F2F' },
    { key: 'behavior', codes: [8, 23, 24, 25], icon: 'mdi-speedometer', color: '#EF6C00' },
    { key: 'dms', codes: [49, 50, 51, 52, 53, 54, 55, 56, 110, 111, 112], icon: 'mdi-face-recognition', color: '#8E24AA' },
    { key: 'adas', codes: [90, 91, 92, 134], icon: 'mdi-car-brake-alert', color: '#1E88E5' },
    { key: 'device', codes: [1, 2, 3, 10, 18, 153, 154], icon: 'mdi-chip', color: '#546E7A' },
    { key: 'online', codes: [118, 12], icon: 'mdi-lan-connect', color: '#00897B' },
    { key: 'fuel', codes: [13, 14], icon: 'mdi-gas-station', color: '#F9A825' },
    { key: 'geo', codes: [7, 104, 15, 16, 117], icon: 'mdi-map-marker-radius', color: '#3949AB' },
    { key: 'door', codes: [4, 5, 19, 17, 21, 22], icon: 'mdi-door-open', color: '#6D4C41' },
  ]
  const meta = c => GROUPS.find(g => g.codes.includes(c)) ?? { key: 'other', icon: 'mdi-bell-outline', color: '#78909C' }
  const withMedia = computed(() => rows.value.filter(r => r.photo || r.video).length)
  const unmapped = computed(() => rows.value.filter(r => !r.mapped).length)
  const kpis = computed(() => [
    { icon: 'mdi-bell-ring', color: '#3949AB', value: total.value, label: t('mcNotif.kpiTotal') },
    { icon: 'mdi-check-decagram', color: '#43A047', value: rows.value.length - unmapped.value, label: t('mcNotif.kpiMapped') },
    { icon: 'mdi-help-rhombus', color: '#FB8C00', value: unmapped.value, label: t('mcNotif.kpiUnmapped') },
    { icon: 'mdi-video-image', color: '#8E24AA', value: withMedia.value, label: t('mcNotif.kpiMedia') },
  ])
  const mapUrl = r => `https://www.google.com/maps?q=${r.lat},${r.lng}`

  async function load () {
    loading.value = true
    error.value = ''
    try {
      const { data } = await logisticsApi.mceasyNotifications({
        from: from.value, to: to.value, plate: plate.value || undefined, alert_code: code.value ?? undefined,
        page: page.value, per_page: perPage.value,
      })
      rows.value = data.data.rows
      total.value = data.data.total
      note.value = data.data.note || ''
      if (data.data.catalog?.length) catalog.value = data.data.catalog
    } catch (error_) {
      rows.value = []
      total.value = 0
      error.value = error_.response?.data?.message || t('mcNotif.loadFailed')
    } finally {
      loading.value = false
    }
  }

  function apply () {
    page.value = 1
    load()
  }

  onMounted(async () => {
    try {
      units.value = (await logisticsApi.trailUnits()).data.data
    } catch {
      units.value = []
    }
    await load()
  })
</script>

<template>
  <div>
    <v-sheet class="mn-hero pa-5 mb-4 text-white" rounded="lg">
      <div class="d-flex align-center flex-wrap ga-3">
        <v-avatar color="white" size="52" variant="flat"><v-icon color="#3949AB" icon="mdi-bell-ring-outline" size="30" /></v-avatar>

        <div class="flex-grow-1">
          <h1 class="text-h5 font-weight-bold">{{ t('mcNotif.title') }}</h1>
          <div class="text-body-2" style="opacity: 0.9">{{ t('mcNotif.subtitle', { total: catalog.length, mapped: mappedCount }) }}</div>
        </div>

        <v-btn
          color="white"
          :loading="loading"
          prepend-icon="mdi-refresh"
          variant="flat"
          @click="load"
        >{{ t('mcNotif.refresh') }}</v-btn>
      </div>
    </v-sheet>

    <v-row class="mb-1" dense>
      <v-col v-for="k in kpis" :key="k.label" cols="6" md="3">
        <v-sheet class="mn-kpi pa-4 d-flex align-center ga-3" rounded="lg" :style="{ '--accent': k.color }">
          <v-avatar :color="k.color" size="42" variant="tonal"><v-icon :icon="k.icon" /></v-avatar>

          <div>
            <div class="text-h5 font-weight-bold">{{ k.value.toLocaleString(locale === 'en' ? 'en-US' : 'id-ID') }}</div>
            <div class="text-caption text-medium-emphasis">{{ k.label }}</div>
          </div>
        </v-sheet>
      </v-col>
    </v-row>

    <div class="text-caption text-medium-emphasis mb-4">{{ t('mcNotif.kpiHint') }}</div>

    <v-card class="mb-4 mn-filters">
      <v-card-text>
        <v-row dense>
          <v-col cols="6" md="2"><v-text-field
            v-model="from"
            density="compact"
            hide-details
            :label="t('mcNotif.from')"
            type="date"
            @update:model-value="apply"
          /></v-col>

          <v-col cols="6" md="2"><v-text-field
            v-model="to"
            density="compact"
            hide-details
            :label="t('mcNotif.to')"
            type="date"
            @update:model-value="apply"
          /></v-col>

          <v-col cols="12" md="3"><v-autocomplete
            v-model="plate"
            clearable
            density="compact"
            hide-details
            :items="units"
            :label="t('mcNotif.plate')"
            @update:model-value="apply"
          /></v-col>

          <v-col cols="12" md="5"><v-autocomplete
            v-model="code"
            clearable
            density="compact"
            hide-details
            :items="codeItems"
            :label="t('mcNotif.code')"
            @update:model-value="apply"
          /></v-col>
        </v-row>
      </v-card-text>
    </v-card>

    <v-alert v-if="error" class="mb-4" type="error" variant="tonal">{{ error }}</v-alert>
    <v-alert v-else-if="note" class="mb-4" type="info" variant="tonal">{{ note }}</v-alert>

    <v-card class="mn-table">
      <v-data-table-server
        v-model:items-per-page="perPage"
        v-model:page="page"
        density="comfortable"
        :headers="headers"
        :items="rows"
        :items-length="total"
        :items-per-page-options="[25, 50, 100]"
        :loading="loading"
        :no-data-text="t('mcNotif.empty')"
        @update:options="load"
      >
        <template #item.at="{ item }"><span class="text-no-wrap">{{ fmt(item.at) }}</span></template>

        <template #item.plate="{ item }">
          <v-chip prepend-icon="mdi-truck-outline" size="small" variant="outlined">{{ item.plate }}</v-chip>
        </template>

        <template #item.name="{ item }">
          <div class="d-flex align-center ga-3">
            <v-avatar :color="meta(item.code).color" size="34" variant="tonal"><v-icon :icon="meta(item.code).icon" size="20" /></v-avatar>

            <div>
              <div class="font-weight-medium">{{ item.name }}</div>
              <div class="text-caption text-medium-emphasis">#{{ item.code }}<span v-if="item.category"> · {{ item.category }}</span></div>
            </div>
          </div>
        </template>

        <template #item.driver="{ item }">{{ item.driver || '-' }}</template>

        <template #item.value="{ item }">
          <span v-if="item.actual || item.threshold">{{ item.actual || '-' }} <span class="text-medium-emphasis">/ {{ item.threshold || '-' }}</span></span>
          <span v-else>-</span>
        </template>

        <template #item.geofence="{ item }">
          <span v-if="item.geofence" class="me-2">{{ item.geofence }}</span>
          <a v-if="item.lat && item.lng" :href="mapUrl(item)" rel="noopener" target="_blank"><v-icon icon="mdi-map-marker" size="small" /></a>
          <span v-if="!item.geofence && !(item.lat && item.lng)">-</span>
        </template>

        <template #item.media="{ item }">
          <v-btn
            v-if="item.photo"
            :href="item.photo"
            icon="mdi-image-outline"
            rel="noopener"
            size="x-small"
            target="_blank"
            variant="text"
          />

          <v-btn
            v-if="item.video"
            :href="item.video"
            icon="mdi-video-outline"
            rel="noopener"
            size="x-small"
            target="_blank"
            variant="text"
          />

          <span v-if="!item.photo && !item.video">-</span>
        </template>

        <template #item.mapped="{ item }">
          <v-chip :color="item.mapped ? 'success' : 'grey'" size="small" variant="tonal">{{ item.mapped ? t('mcNotif.mapped') : t('mcNotif.notMapped') }}</v-chip>
        </template>
      </v-data-table-server>
    </v-card>
  </div>
</template>

<style scoped>
.mn-hero {
  background: linear-gradient(120deg, #3949ab 0%, #5e35b1 55%, #00897b 100%);
}
.mn-kpi {
  border-left: 4px solid var(--accent);
  background: rgba(var(--v-theme-on-surface), 0.04);
}
.mn-table :deep(tbody tr:nth-child(even)) {
  background: rgba(var(--v-theme-on-surface), 0.03);
}
.mn-table :deep(tbody tr:hover) {
  background: rgba(var(--v-theme-primary), 0.08);
}
.mn-table :deep(th) {
  font-weight: 600 !important;
  white-space: nowrap;
}
</style>
