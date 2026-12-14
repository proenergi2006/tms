<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { downloadBlob } from '@/utils/download'

  // Laporan kendaraan mengikuti 31 laporan di McEasy. Data diambil dari API McEasy atau dari data TMS;
  // laporan yang datanya tidak disediakan McEasy tetap tampil dengan alasannya.
  const { t } = useI18n()
  const reports = ref([])
  const plates = ref([])
  const geofences = ref([])
  const search = ref('')
  const active = ref(null)
  const plate = ref(null)
  const geofenceId = ref(null)
  const today = new Date()
  const iso = d => new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().slice(0, 10)
  const from = ref(iso(new Date(today.getTime() - 6 * 86_400_000)))
  const to = ref(iso(today))
  const result = ref(null)
  const loading = ref(false)
  const exporting = ref(false)
  const error = ref('')

  const groupMeta = {
    'Pengiriman': { icon: 'mdi-truck-delivery-outline', color: 'indigo', hex: '#3f51b5' },
    'Kendaraan': { icon: 'mdi-truck-outline', color: 'blue', hex: '#2196f3' },
    'Geolokasi': { icon: 'mdi-map-marker-radius-outline', color: 'teal', hex: '#009688' },
    'Peringatan': { icon: 'mdi-alert-outline', color: 'deep-orange', hex: '#ff5722' },
    'Servis': { icon: 'mdi-wrench-outline', color: 'brown', hex: '#795548' },
    'Bahan Bakar': { icon: 'mdi-gas-station-outline', color: 'amber-darken-2', hex: '#ffa000' },
    'Temperatur': { icon: 'mdi-thermometer', color: 'red', hex: '#f44336' },
    'Pintu': { icon: 'mdi-door-open', color: 'blue-grey', hex: '#607d8b' },
    'Power Take Off (PTO)': { icon: 'mdi-engine-outline', color: 'purple', hex: '#9c27b0' },
    'Pengemudi': { icon: 'mdi-account-tie-outline', color: 'green', hex: '#4caf50' },
  }
  const meta = key => groupMeta[key] ?? { icon: 'mdi-file-chart-outline', color: 'primary' }
  const summaryIcons = ['mdi-chart-box-outline', 'mdi-counter', 'mdi-sigma', 'mdi-clock-outline']
  const readyCount = computed(() => reports.value.filter(r => r.status === 'ready').length)

  const statusColor = { ready: 'success', soon: 'warning', na: 'grey' }

  const groups = computed(() => {
    const q = search.value.trim().toLowerCase()
    const map = new Map()
    for (const r of reports.value) {
      if (q && !r.title.toLowerCase().includes(q) && !r.desc.toLowerCase().includes(q)) continue
      if (!map.has(r.group_key)) map.set(r.group_key, { name: r.group, items: [] })
      map.get(r.group_key).items.push(r)
    }
    return [...map.entries()].map(([key, v]) => ({ key, name: v.name, items: v.items }))
  })
  const has = f => active.value?.filters?.includes(f)

  function params () {
    return { from: from.value, to: to.value, plate: plate.value ?? undefined, geofence_id: geofenceId.value ?? undefined }
  }

  async function open (report) {
    active.value = report
    result.value = null
    error.value = ''
    if (report.status === 'ready') {
      await load()
    } else {
      result.value = { columns: [], rows: [], summary: [], note: report.note, truncated: false }
    }
  }

  async function load () {
    if (!active.value) return
    loading.value = true
    error.value = ''
    try {
      const { data } = await logisticsApi.report(active.value.key, params())
      result.value = data.data
    } catch (error_) {
      result.value = null
      error.value = error_.response?.data?.message ?? t('vehicleReports.loadFailed')
    } finally {
      loading.value = false
    }
  }

  async function exportCsv () {
    exporting.value = true
    try {
      const { data } = await logisticsApi.reportCsv(active.value.key, params())
      downloadBlob(data, `laporan-${active.value.key}-${from.value}-${to.value}.csv`)
    } catch {
      error.value = t('vehicleReports.downloadFailed')
    } finally {
      exporting.value = false
    }
  }

  onMounted(async () => {
    try {
      const { data } = await logisticsApi.reportCatalog()
      reports.value = data.data.reports
      plates.value = data.data.plates
      geofences.value = data.data.geofences
    } catch {
      error.value = t('vehicleReports.catalogFailed')
    }
  })
</script>

<template>
  <div class="vr">
    <!-- Header -->
    <v-sheet class="vr-hero pa-5 mb-5 text-white" rounded="lg">
      <div class="d-flex align-center flex-wrap ga-3">
        <v-avatar color="white" size="48" variant="tonal">
          <v-icon :icon="active ? meta(active.group_key).icon : 'mdi-file-chart-outline'" size="28" />
        </v-avatar>

        <div>
          <div class="text-overline" style="opacity: 0.8">
            {{ active ? active.group : t('vehicleReports.hero') }}
          </div>

          <div class="text-h5 font-weight-bold">{{ active ? active.title : t('vehicleReports.title') }}</div>

          <div class="text-body-2" style="opacity: 0.85">
            {{ active ? active.desc : t('vehicleReports.readyOf', { ready: readyCount, total: reports.length }) }}
          </div>
        </div>

        <v-spacer />

        <v-btn
          v-if="active"
          color="white"
          prepend-icon="mdi-arrow-left"
          variant="tonal"
          @click="active = null"
        >
          {{ t('vehicleReports.all') }}
        </v-btn>

        <v-text-field
          v-else
          v-model="search"
          bg-color="white"
          clearable
          density="compact"
          hide-details
          :label="t('vehicleReports.search')"
          prepend-inner-icon="mdi-magnify"
          style="max-width: 320px"
          variant="solo"
        />
      </div>
    </v-sheet>

    <v-alert v-if="error" class="mb-4" type="error" variant="tonal">{{ error }}</v-alert>

    <!-- Daftar laporan -->
    <template v-if="!active">
      <div v-for="g in groups" :key="g.key" class="mb-6">
        <div class="d-flex align-center ga-2 mb-2">
          <v-avatar :color="meta(g.key).color" size="30" variant="tonal">
            <v-icon :icon="meta(g.key).icon" size="18" />
          </v-avatar>

          <div class="text-subtitle-1 font-weight-bold">{{ g.name }}</div>
          <v-chip size="x-small" variant="tonal">{{ g.items.length }}</v-chip>
        </div>

        <v-row dense>
          <v-col
            v-for="r in g.items"
            :key="r.key"
            cols="12"
            lg="4"
            sm="6"
          >
            <v-card
              class="vr-card h-100"
              :class="{ 'vr-card--off': r.status !== 'ready' }"
              :style="{ '--accent': meta(g.key).hex }"
              variant="outlined"
              @click="open(r)"
            >
              <v-card-text class="d-flex flex-column h-100">
                <div class="d-flex align-start ga-2">
                  <v-icon class="mt-1" :color="meta(g.key).color" :icon="meta(g.key).icon" size="20" />
                  <div class="font-weight-medium flex-grow-1">{{ r.title }}</div>
                </div>

                <div class="text-body-2 text-medium-emphasis mt-2 flex-grow-1">{{ r.desc }}</div>

                <div class="d-flex align-center mt-3">
                  <v-chip :color="statusColor[r.status]" size="x-small" variant="flat">{{ t(`vehicleReports.status.${r.status}`) }}</v-chip>
                  <v-chip v-if="r.source" class="ml-1" size="x-small" variant="tonal">{{ t(`vehicleReports.source.${r.source}`) }}</v-chip>
                  <v-spacer />
                  <v-icon class="vr-go" icon="mdi-arrow-right" size="18" />
                </div>
              </v-card-text>
            </v-card>
          </v-col>
        </v-row>
      </div>

      <div v-if="reports.length > 0 && groups.length === 0" class="text-center text-medium-emphasis py-10">
        <v-icon icon="mdi-file-search-outline" size="48" />
        <div>{{ t('vehicleReports.noMatch') }}</div>
      </div>
    </template>

    <!-- Satu laporan -->
    <template v-else>
      <v-card v-if="active.status === 'ready'" class="mb-4" variant="outlined">
        <v-card-text class="d-flex flex-wrap align-center ga-3">
          <template v-if="has('range')">
            <v-text-field
              v-model="from"
              density="compact"
              hide-details
              :label="t('vehicleReports.from')"
              prepend-inner-icon="mdi-calendar-start"
              style="max-width: 190px"
              type="date"
              variant="outlined"
            />

            <v-text-field
              v-model="to"
              density="compact"
              hide-details
              :label="t('vehicleReports.to')"
              prepend-inner-icon="mdi-calendar-end"
              style="max-width: 190px"
              type="date"
              variant="outlined"
            />
          </template>

          <v-autocomplete
            v-if="has('plate')"
            v-model="plate"
            clearable
            density="compact"
            hide-details
            :items="plates"
            :label="t('vehicleReports.unitAll')"
            prepend-inner-icon="mdi-truck-outline"
            style="max-width: 220px"
            variant="outlined"
          />

          <v-autocomplete
            v-if="has('geofence')"
            v-model="geofenceId"
            clearable
            density="compact"
            hide-details
            item-title="name"
            item-value="id"
            :items="geofences"
            :label="t('vehicleReports.geofenceAll')"
            prepend-inner-icon="mdi-map-marker-radius-outline"
            style="max-width: 260px"
            variant="outlined"
          />

          <v-spacer />
          <v-btn color="primary" :loading="loading" prepend-icon="mdi-magnify" @click="load">{{ t('vehicleReports.show') }}</v-btn>

          <v-btn
            color="success"
            :disabled="!result || result.rows.length === 0"
            :loading="exporting"
            prepend-icon="mdi-file-delimited-outline"
            variant="tonal"
            @click="exportCsv"
          >
            {{ t('vehicleReports.csv') }}
          </v-btn>
        </v-card-text>
      </v-card>

      <v-progress-linear
        v-if="loading"
        class="mb-3"
        color="primary"
        indeterminate
        rounded
      />

      <template v-if="result">
        <v-alert
          v-if="result.note"
          class="mb-4"
          density="comfortable"
          :icon="active.status === 'ready' ? 'mdi-information-outline' : 'mdi-cancel'"
          :type="active.status === 'ready' ? 'info' : 'warning'"
          variant="tonal"
        >
          {{ result.note }}
        </v-alert>

        <v-row v-if="result.summary.length > 0" class="mb-2" dense>
          <v-col v-for="(s, i) in result.summary" :key="s.label" cols="6" md="3">
            <v-card class="vr-kpi" variant="flat">
              <v-card-text class="d-flex align-center ga-3">
                <v-avatar :color="meta(active.group_key).color" size="40" variant="tonal">
                  <v-icon :icon="summaryIcons[i % summaryIcons.length]" />
                </v-avatar>

                <div>
                  <div class="text-caption text-medium-emphasis">{{ s.label }}</div>
                  <div class="text-h6 font-weight-bold">{{ s.value }}</div>
                </div>
              </v-card-text>
            </v-card>
          </v-col>
        </v-row>

        <v-card v-if="active.status === 'ready'" class="overflow-hidden" variant="outlined">
          <div class="d-flex align-center px-4 py-2 bg-surface-variant">
            <v-icon class="mr-2" icon="mdi-table" size="18" />
            <span class="text-body-2 font-weight-medium">{{ t('vehicleReports.rows', { n: result.rows.length }) }}</span>
            <v-spacer />
            <span class="text-caption text-medium-emphasis">{{ t('vehicleReports.range', { from: result.from, to: result.to }) }}</span>
          </div>

          <v-table class="vr-table" density="compact" fixed-header height="560">
            <thead>
              <tr>
                <th v-for="c in result.columns" :key="c.key" :class="c.align === 'end' ? 'text-end' : ''">{{ c.label }}</th>
              </tr>
            </thead>

            <tbody>
              <tr v-for="(row, i) in result.rows" :key="i">
                <td v-for="c in result.columns" :key="c.key" :class="c.align === 'end' ? 'text-end' : ''">{{ row[c.key] }}</td>
              </tr>

              <tr v-if="!loading && result.rows.length === 0">
                <td class="text-center text-medium-emphasis py-10" :colspan="Math.max(1, result.columns.length)">
                  <v-icon icon="mdi-database-off-outline" size="40" />
                  <div>{{ t('vehicleReports.noData') }}</div>
                </td>
              </tr>
            </tbody>
          </v-table>
        </v-card>

        <div v-else class="text-center text-medium-emphasis py-8">
          <v-icon icon="mdi-cancel" size="48" />
        </div>

        <div v-if="result.truncated" class="text-caption text-medium-emphasis mt-2">{{ t('vehicleReports.truncated') }}</div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.vr-hero {
  background: linear-gradient(120deg, rgb(var(--v-theme-primary)) 0%, #5c6bc0 55%, #26a69a 100%);
}
.vr-card {
  border-left: 4px solid var(--accent, rgb(var(--v-theme-primary)));
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}
.vr-card:hover {
  transform: translateY(-3px);
  box-shadow: 0 8px 20px rgba(0, 0, 0, 0.12);
}
.vr-card--off {
  opacity: 0.7;
}
.vr-go {
  opacity: 0;
  transition: opacity 0.15s ease, transform 0.15s ease;
}
.vr-card:hover .vr-go {
  opacity: 1;
  transform: translateX(3px);
}
.vr-kpi {
  background: rgba(var(--v-theme-on-surface), 0.04);
  border-radius: 12px;
}
.vr-table :deep(tbody tr:nth-child(even)) {
  background: rgba(var(--v-theme-on-surface), 0.03);
}
.vr-table :deep(tbody tr:hover) {
  background: rgba(var(--v-theme-primary), 0.08);
}
.vr-table :deep(th) {
  font-weight: 600 !important;
  white-space: nowrap;
}
</style>
