<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { fuelLossReportApi } from '@/api/shipment'
  import { downloadBlob } from '@/utils/download'

  // Rekap losses/susut BBM per driver untuk periode tanggal muat — murni
  // agregasi dari selisih volume_muatan_liter vs realisasi_volume_liter yang
  // SUDAH ADA per shipment (lihat FuelLossReportController), sebelumnya cuma
  // bisa dilihat satu shipment per satu shipment tanpa rekap lintas periode.
  const { t } = useI18n()
  const rows = ref([])
  const loading = ref(false)
  const unreachable = ref(false)
  const exporting = ref(false)

  const dateFrom = ref('')
  const dateTo = ref('')

  async function load () {
    loading.value = true
    unreachable.value = false
    try {
      const { data } = await fuelLossReportApi.index({
        date_from: dateFrom.value || undefined,
        date_to: dateTo.value || undefined,
      })
      rows.value = data.data
    } catch {
      unreachable.value = true
      rows.value = []
    } finally {
      loading.value = false
    }
  }

  onMounted(load)

  const summary = computed(() => ({
    totalMuatan: rows.value.reduce((sum, r) => sum + r.total_muatan_liter, 0),
    totalRealisasi: rows.value.reduce((sum, r) => sum + r.total_realisasi_liter, 0),
    totalSelisih: rows.value.reduce((sum, r) => sum + r.total_selisih_liter, 0),
  }))

  function formatLiter (value) {
    return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(value)} L`
  }

  const exportError = ref(null)
  async function exportReport (format) {
    if (!dateFrom.value || !dateTo.value) {
      exportError.value = t('shipments.exportNeedsDateRange')
      return
    }
    exportError.value = null
    exporting.value = true
    try {
      const { data } = await fuelLossReportApi.export({
        date_from: dateFrom.value,
        date_to: dateTo.value,
        format,
      })
      downloadBlob(data, `laporan-losses-bbm.${format}`)
    } catch {
      exportError.value = t('shipments.exportFailed')
    } finally {
      exporting.value = false
    }
  }
</script>

<template>
  <div>
    <div class="d-flex align-center mb-4 flex-wrap ga-2">
      <h1 class="text-h5">{{ t('reports.fuelLossTitle') }}</h1>
      <v-spacer />

      <v-text-field
        v-model="dateFrom"
        density="compact"
        hide-details
        :label="t('shipments.dateFrom')"
        max-width="170"
        type="date"
        @change="load"
      />

      <v-text-field
        v-model="dateTo"
        density="compact"
        hide-details
        :label="t('shipments.dateTo')"
        max-width="170"
        type="date"
        @change="load"
      />

      <v-menu>
        <template #activator="{ props: menuProps }">
          <v-btn :loading="exporting" prepend-icon="mdi-download" variant="tonal" v-bind="menuProps">
            {{ t('common.export') }}
          </v-btn>
        </template>

        <v-list density="compact">
          <v-list-item prepend-icon="mdi-file-excel" :title="t('shipments.exportExcel')" @click="exportReport('xlsx')" />
          <v-list-item prepend-icon="mdi-file-delimited" :title="t('shipments.exportCsv')" @click="exportReport('csv')" />
        </v-list>
      </v-menu>
    </div>

    <div class="text-medium-emphasis mb-4">{{ t('reports.fuelLossSubtitle') }}</div>

    <v-alert v-if="unreachable" class="mb-4" type="warning" variant="tonal">{{ t('shipments.unreachable') }}</v-alert>

    <v-alert
      v-if="exportError"
      class="mb-4"
      closable
      type="warning"
      variant="tonal"
      @click:close="exportError = null"
    >
      {{ exportError }}
    </v-alert>

    <v-row class="mb-2">
      <v-col cols="12" md="4">
        <v-card><v-card-text>
          <div class="text-caption text-medium-emphasis">{{ t('reports.totalMuatan') }}</div>
          <div class="text-h6">{{ formatLiter(summary.totalMuatan) }}</div>
        </v-card-text></v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card><v-card-text>
          <div class="text-caption text-medium-emphasis">{{ t('reports.totalRealisasi') }}</div>
          <div class="text-h6">{{ formatLiter(summary.totalRealisasi) }}</div>
        </v-card-text></v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card><v-card-text>
          <div class="text-caption text-medium-emphasis">{{ t('reports.totalSelisih') }}</div>

          <div class="text-h6" :class="summary.totalSelisih >= 0 ? 'text-success' : 'text-error'">
            {{ formatLiter(summary.totalSelisih) }}
          </div>
        </v-card-text></v-card>
      </v-col>
    </v-row>

    <v-card :loading="loading">
      <v-table>
        <thead>
          <tr>
            <th>{{ t('common.rowNo') }}</th>
            <th>{{ t('shipments.driver') }}</th>
            <th>{{ t('common.branch') }}</th>
            <th class="text-right">{{ t('reports.shipmentCount') }}</th>
            <th class="text-right">{{ t('reports.totalMuatan') }}</th>
            <th class="text-right">{{ t('reports.totalRealisasi') }}</th>
            <th class="text-right">{{ t('reports.totalSelisih') }}</th>
            <th class="text-right">{{ t('reports.lossPercent') }}</th>
          </tr>
        </thead>

        <tbody>
          <tr v-for="(row, index) in rows" :key="`${row.driver_nama}-${index}`">
            <td>{{ index + 1 }}</td>
            <td>{{ row.driver_nama }}</td>
            <td>{{ row.branch ?? '-' }}</td>
            <td class="text-right">{{ row.shipment_count }}</td>
            <td class="text-right">{{ formatLiter(row.total_muatan_liter) }}</td>
            <td class="text-right">{{ formatLiter(row.total_realisasi_liter) }}</td>

            <td class="text-right" :class="row.total_selisih_liter >= 0 ? 'text-success' : 'text-error'">
              {{ formatLiter(row.total_selisih_liter) }}
            </td>

            <td class="text-right" :class="row.total_selisih_liter >= 0 ? 'text-success' : 'text-error'">
              {{ row.loss_percent !== null ? `${row.loss_percent}%` : '-' }}
            </td>
          </tr>

          <tr v-if="rows.length === 0 && !loading">
            <td class="text-medium-emphasis" colspan="8">{{ t('reports.noData') }}</td>
          </tr>
        </tbody>
      </v-table>
    </v-card>
  </div>
</template>
