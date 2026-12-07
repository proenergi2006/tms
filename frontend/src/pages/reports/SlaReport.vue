<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { slaReportApi } from '@/api/shipment'
  import { downloadBlob } from '@/utils/download'
  import { formatDuration } from '@/utils/format'

  // Rekap keterlambatan loading/tiba per driver untuk periode tanggal muat —
  // murni agregasi dari field sla (estimasi vs aktual, dari
  // pro_po_detail.tgl_etl_po/tgl_eta_po vs pro_po_ds_detail.tanggal_loaded/
  // tanggal_delivered) yang SUDAH ADA per shipment (lihat SlaReportController
  // di backend), sebelumnya cuma bisa dilihat satu shipment per satu shipment
  // di ShipmentDetail tanpa rekap tren lintas periode/driver.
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
      const { data } = await slaReportApi.index({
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

  const summary = computed(() => {
    const shipmentCount = rows.value.reduce((sum, r) => sum + r.shipment_count, 0)
    const evaluated = rows.value.reduce((sum, r) => sum + r.loading_evaluated_count + r.tiba_evaluated_count, 0)
    const late = rows.value.reduce((sum, r) => sum + r.late_loading_count + r.late_tiba_count, 0)

    return {
      shipmentCount,
      late,
      latePercent: evaluated > 0 ? Math.round((late / evaluated) * 10_000) / 100 : null,
    }
  })

  function formatSelisih (minutes) {
    if (minutes === null || minutes === undefined) {
      return '-'
    }

    const suffix = minutes >= 0 ? t('shipments.slaTerlambatSuffix') : t('shipments.slaLebihCepatSuffix')
    return `${formatDuration(Math.abs(minutes))} ${suffix}`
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
      const { data } = await slaReportApi.export({
        date_from: dateFrom.value,
        date_to: dateTo.value,
        format,
      })
      downloadBlob(data, `laporan-sla-pengiriman.${format}`)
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
      <h1 class="text-h5">{{ t('reports.slaTitle') }}</h1>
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

    <div class="text-medium-emphasis mb-4">{{ t('reports.slaSubtitle') }}</div>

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
          <div class="text-caption text-medium-emphasis">{{ t('reports.shipmentCount') }}</div>
          <div class="text-h6">{{ summary.shipmentCount }}</div>
        </v-card-text></v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card><v-card-text>
          <div class="text-caption text-medium-emphasis">{{ t('reports.totalLate') }}</div>
          <div class="text-h6" :class="summary.late > 0 ? 'text-error' : 'text-success'">{{ summary.late }}</div>
        </v-card-text></v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card><v-card-text>
          <div class="text-caption text-medium-emphasis">{{ t('reports.lateDeliveryPercent') }}</div>

          <div class="text-h6" :class="(summary.latePercent ?? 0) > 0 ? 'text-error' : 'text-success'">
            {{ summary.latePercent !== null ? `${summary.latePercent}%` : '-' }}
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
            <th class="text-right">{{ t('reports.loadingLateCount') }}</th>
            <th class="text-right">{{ t('reports.avgSelisihLoading') }}</th>
            <th class="text-right">{{ t('reports.tibaLateCount') }}</th>
            <th class="text-right">{{ t('reports.avgSelisihTiba') }}</th>
            <th class="text-right">{{ t('reports.lateDeliveryPercent') }}</th>
          </tr>
        </thead>

        <tbody>
          <tr v-for="(row, index) in rows" :key="`${row.driver_nama}-${index}`">
            <td>{{ index + 1 }}</td>
            <td>{{ row.driver_nama }}</td>
            <td>{{ row.branch ?? '-' }}</td>
            <td class="text-right">{{ row.shipment_count }}</td>

            <td class="text-right">
              {{ row.late_loading_count }} / {{ row.loading_evaluated_count }}
            </td>

            <td class="text-right" :class="row.avg_selisih_loading_menit > 0 ? 'text-error' : 'text-success'">
              {{ formatSelisih(row.avg_selisih_loading_menit) }}
            </td>

            <td class="text-right">
              {{ row.late_tiba_count }} / {{ row.tiba_evaluated_count }}
            </td>

            <td class="text-right" :class="row.avg_selisih_tiba_menit > 0 ? 'text-error' : 'text-success'">
              {{ formatSelisih(row.avg_selisih_tiba_menit) }}
            </td>

            <td class="text-right" :class="(row.late_percent ?? 0) > 0 ? 'text-error' : 'text-success'">
              {{ row.late_percent !== null ? `${row.late_percent}%` : '-' }}
            </td>
          </tr>

          <tr v-if="rows.length === 0 && !loading">
            <td class="text-medium-emphasis" colspan="9">{{ t('reports.noData') }}</td>
          </tr>
        </tbody>
      </v-table>
    </v-card>
  </div>
</template>
