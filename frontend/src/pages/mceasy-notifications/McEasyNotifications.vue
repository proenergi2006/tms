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
    <div class="d-flex align-center mb-1">
      <v-icon class="me-2" color="primary" icon="mdi-bell-ring-outline" />
      <h1 class="text-h5">{{ t('mcNotif.title') }}</h1>
    </div>

    <div class="text-body-2 text-medium-emphasis mb-4">{{ t('mcNotif.subtitle', { total: catalog.length, mapped: mappedCount }) }}</div>

    <v-card class="mb-4">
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

    <v-card>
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
        <template #item.at="{ item }">{{ fmt(item.at) }}</template>

        <template #item.name="{ item }">
          <div class="font-weight-medium">{{ item.name }}</div>
          <div class="text-caption text-medium-emphasis">#{{ item.code }}<span v-if="item.category"> · {{ item.category }}</span></div>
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
