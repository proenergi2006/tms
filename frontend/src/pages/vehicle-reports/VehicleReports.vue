<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { logisticsApi } from '@/api/logistics'
  import { downloadBlob } from '@/utils/download'

  // Laporan kendaraan mengikuti 31 laporan di McEasy. Data diambil dari API McEasy atau dari data TMS;
  // laporan yang datanya tidak disediakan McEasy tetap tampil dengan alasannya.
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

  const statusLabel = { ready: 'Tersedia', soon: 'Segera', na: 'Tidak tersedia' }
  const statusColor = { ready: 'success', soon: 'warning', na: 'grey' }

  const groups = computed(() => {
    const q = search.value.trim().toLowerCase()
    const map = new Map()
    for (const r of reports.value) {
      if (q && !r.title.toLowerCase().includes(q) && !r.desc.toLowerCase().includes(q)) continue
      if (!map.has(r.group)) map.set(r.group, [])
      map.get(r.group).push(r)
    }
    return [...map.entries()].map(([name, items]) => ({ name, items }))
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
      error.value = error_.response?.data?.message ?? 'Laporan tidak bisa dimuat.'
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
      error.value = 'Unduhan gagal.'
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
      error.value = 'Daftar laporan tidak bisa dimuat.'
    }
  })
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-3 mb-4">
      <div class="text-h5 font-weight-bold">
        <v-btn
          v-if="active"
          class="mr-1"
          icon="mdi-arrow-left"
          variant="text"
          @click="active = null"
        />
        {{ active ? active.title : 'Laporan Kendaraan' }}
      </div>

      <v-spacer />

      <v-text-field
        v-if="!active"
        v-model="search"
        clearable
        density="compact"
        hide-details
        label="Cari laporan"
        prepend-inner-icon="mdi-magnify"
        style="max-width: 320px"
        variant="outlined"
      />
    </div>

    <v-alert v-if="error" class="mb-4" type="error" variant="tonal">{{ error }}</v-alert>

    <!-- Daftar laporan -->
    <template v-if="!active">
      <div v-for="g in groups" :key="g.name" class="mb-6">
        <div class="text-subtitle-1 font-weight-bold mb-2">{{ g.name }}</div>

        <v-row dense>
          <v-col
            v-for="r in g.items"
            :key="r.key"
            cols="12"
            md="4"
            sm="6"
          >
            <v-card class="h-100" :disabled="false" variant="outlined" @click="open(r)">
              <v-card-text>
                <div class="d-flex align-start ga-2">
                  <div class="font-weight-medium flex-grow-1">{{ r.title }}</div>
                  <v-chip :color="statusColor[r.status]" size="x-small" variant="tonal">{{ statusLabel[r.status] }}</v-chip>
                </div>

                <div class="text-body-2 text-medium-emphasis mt-1">{{ r.desc }}</div>
              </v-card-text>
            </v-card>
          </v-col>
        </v-row>
      </div>

      <div v-if="reports.length > 0 && groups.length === 0" class="text-medium-emphasis">Tidak ada laporan yang cocok.</div>
    </template>

    <!-- Satu laporan -->
    <template v-else>
      <div class="text-body-2 text-medium-emphasis mb-3">{{ active.desc }}</div>

      <v-card v-if="active.status === 'ready'" class="mb-4" variant="outlined">
        <v-card-text class="d-flex flex-wrap align-center ga-3">
          <template v-if="has('range')">
            <v-text-field
              v-model="from"
              density="compact"
              hide-details
              label="Dari"
              style="max-width: 170px"
              type="date"
              variant="outlined"
            />

            <v-text-field
              v-model="to"
              density="compact"
              hide-details
              label="Sampai"
              style="max-width: 170px"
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
            label="Unit (semua)"
            style="max-width: 200px"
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
            label="Geolokasi (semua)"
            style="max-width: 240px"
            variant="outlined"
          />

          <v-btn color="primary" :loading="loading" prepend-icon="mdi-refresh" @click="load">Tampilkan</v-btn>

          <v-btn
            :disabled="!result || result.rows.length === 0"
            :loading="exporting"
            prepend-icon="mdi-download"
            variant="outlined"
            @click="exportCsv"
          >
            Unduh CSV
          </v-btn>
        </v-card-text>
      </v-card>

      <v-progress-linear v-if="loading" class="mb-3" indeterminate />

      <template v-if="result">
        <v-alert
          v-if="result.note"
          class="mb-3"
          density="compact"
          :type="active.status === 'ready' ? 'info' : 'warning'"
          variant="tonal"
        >
          {{ result.note }}
        </v-alert>

        <v-row v-if="result.summary.length > 0" class="mb-1" dense>
          <v-col v-for="s in result.summary" :key="s.label" cols="6" md="3">
            <v-card variant="tonal">
              <v-card-text>
                <div class="text-caption">{{ s.label }}</div>
                <div class="text-h6">{{ s.value }}</div>
              </v-card-text>
            </v-card>
          </v-col>
        </v-row>

        <v-card v-if="active.status === 'ready'" variant="outlined">
          <v-table density="compact" fixed-header height="560">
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
                <td class="text-center text-medium-emphasis py-6" :colspan="Math.max(1, result.columns.length)">Tidak ada data pada periode ini.</td>
              </tr>
            </tbody>
          </v-table>
        </v-card>

        <div v-if="result.truncated" class="text-caption text-medium-emphasis mt-2">Menampilkan 2.000 baris pertama. Persempit periode atau unit.</div>
      </template>
    </template>
  </div>
</template>
