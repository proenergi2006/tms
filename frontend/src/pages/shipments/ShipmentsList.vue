<script setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRouter } from 'vue-router'
  import { shipmentApi } from '@/api/shipment'
  import StatusChip from '@/components/StatusChip.vue'
  import { downloadBlob } from '@/utils/download'
  import { formatDate } from '@/utils/format'
  import { downloadShipmentPdf } from '@/utils/shipmentPdf'

  // Daftar Pengiriman — proxy OSPOD (repo terpisah, lihat
  // App\Modules\Shipment di backend TMS). Pencarian & rentang tanggal
  // DIKIRIM ke OSPOD lewat query string (server-side, lihat
  // TmsController::shipments di OSPOD) — bukan lagi filter di klien atas
  // satu halaman yang sudah termuat.
  const router = useRouter()
  const { t } = useI18n()

  const shipments = ref([])
  const loading = ref(false)
  const unreachable = ref(false)
  const search = ref('')
  const status = ref(null)
  const dateFrom = ref(null)
  const dateTo = ref(null)
  const page = ref(1)
  const lastPage = ref(1)
  const itemsPerPage = ref(20)
  const total = ref(0)

  const summary = ref({ aktif: null, selesai: null })

  const statusOptions = ['open', 'mulai', 'tiba_terminal', 'mulai_loading', 'selesai_muat', 'tiba_customer', 'mulai_bongkar', 'selesai', 'sampai_pool']

  async function load () {
    loading.value = true
    unreachable.value = false
    try {
      const { data } = await shipmentApi.list({
        status: status.value || undefined,
        search: search.value || undefined,
        date_from: dateFrom.value || undefined,
        date_to: dateTo.value || undefined,
        page: page.value,
        per_page: itemsPerPage.value,
      })
      shipments.value = data.data
      lastPage.value = data.meta?.last_page ?? 1
      total.value = data.meta?.total ?? data.data.length
    } catch {
      unreachable.value = true
      shipments.value = []
    } finally {
      loading.value = false
    }
  }

  // Ringkasan (dua panggilan ringan per_page=1, cuma baca meta.total) —
  // dulu sama sekali tidak ada angka rekap di halaman Pengiriman, beda
  // dengan Beranda app driver yang sudah punya "Tugas aktif"/"Selesai".
  // Tidak ikut kena filter search/tanggal/status yang sedang aktif di
  // daftar (selalu rekap keseluruhan), supaya jadi acuan tetap.
  async function loadSummary () {
    try {
      const [aktifRes, selesaiRes] = await Promise.all([
        shipmentApi.list({ status: 'open', per_page: 1 }),
        shipmentApi.list({ status: 'selesai', per_page: 1 }),
      ])
      summary.value = {
        aktif: aktifRes.data.meta?.total ?? null,
        selesai: selesaiRes.data.meta?.total ?? null,
      }
    } catch {
      summary.value = { aktif: null, selesai: null }
    }
  }

  // Laporan bulk periode tanggal muat — pakai filter status/search/tanggal
  // yang SEDANG AKTIF di layar (bukan cuma satu halaman yang sedang
  // ditampilkan; backend mengambil SELURUH halaman yang cocok, lihat
  // ShipmentController::export). date_from/date_to WAJIB diisi dulu supaya
  // tidak diam-diam menarik seluruh riwayat pengiriman tanpa batas.
  const exporting = ref(false)
  const exportError = ref(null)
  async function exportReport (format) {
    if (!dateFrom.value || !dateTo.value) {
      exportError.value = t('shipments.exportNeedsDateRange')
      return
    }
    exportError.value = null
    exporting.value = true
    try {
      const { data } = await shipmentApi.export({
        status: status.value || undefined,
        search: search.value || undefined,
        date_from: dateFrom.value,
        date_to: dateTo.value,
        format,
      })
      downloadBlob(data, `laporan-pengiriman.${format}`)
    } catch {
      exportError.value = t('shipments.exportFailed')
    } finally {
      exporting.value = false
    }
  }

  watch([status, dateFrom, dateTo, page], load)
  watch(itemsPerPage, () => {
    if (page.value === 1) {
      load()
    } else {
      page.value = 1
    }
  })

  const headers = computed(() => [
    { title: t('shipments.col.no'), key: 'no', sortable: false, align: 'center', cellProps: { class: 'nw' } },
    { title: t('shipments.col.doNo'), key: 'nomor_do', sortable: false, cellProps: { class: 'nw' } },
    { title: t('shipments.col.spj'), key: 'no_spj', sortable: false, cellProps: { class: 'nw' } },
    { title: t('shipments.col.loadDate'), key: 'tanggal_loading', sortable: false, cellProps: { class: 'nw' } },
    { title: t('shipments.col.customer'), key: 'customer', sortable: false, cellProps: { class: 'wrap' } },
    { title: t('shipments.col.driver'), key: 'driver', sortable: false, cellProps: { class: 'wrap' } },
    { title: t('shipments.col.vehicle'), key: 'kendaraan', sortable: false, cellProps: { class: 'nw' } },
    { title: t('shipments.col.product'), key: 'produk', sortable: false, cellProps: { class: 'wrap' } },
    { title: t('shipments.col.loadVolume'), key: 'volume_muatan_liter', sortable: false, align: 'end', cellProps: { class: 'nw' } },
    { title: t('shipments.col.realized'), key: 'realisasi_volume_liter', sortable: false, align: 'end', cellProps: { class: 'nw' } },
    { title: t('shipments.col.diff'), key: 'selisih', sortable: false, align: 'end', cellProps: { class: 'nw' } },
    { title: t('shipments.col.status'), key: 'status', sortable: false, cellProps: { class: 'nw' } },
    { title: t('shipments.col.sla'), key: 'sla', sortable: false },
    { title: t('shipments.col.actions'), key: 'actions', sortable: false, align: 'center', fixed: 'end', cellProps: { class: 'nw' } },
  ])
  const liter = v => (v === null || v === undefined ? '-' : Number(v).toLocaleString('id-ID'))
  const selisih = s => (s.realisasi_volume_liter != null && s.volume_muatan_liter != null ? Number(s.realisasi_volume_liter) - Number(s.volume_muatan_liter) : null)

  // PDF per trip: ambil detail lengkap dulu (foto, P2H, tanda tangan tidak ada di baris daftar).
  const pdfBusy = ref(null)
  async function printPdf (item) {
    pdfBusy.value = item.id_dsd
    exportError.value = null
    try {
      const { data } = await shipmentApi.detail(item.id_dsd)
      await downloadShipmentPdf(data)
    } catch {
      exportError.value = t('shipments.pdfFailed')
    } finally {
      pdfBusy.value = null
    }
  }

  // Pencarian di-debounce (400ms) — mengetik tiap huruf tidak memicu request
  // baru tiap keystroke, dan kembali ke halaman 1 (hasil pencarian baru
  // belum tentu punya sebanyak itu halaman).
  let searchTimer = null
  watch(search, () => {
    clearTimeout(searchTimer)
    searchTimer = setTimeout(() => {
      if (page.value === 1) {
        load()
      } else {
        page.value = 1
      }
    }, 400)
  })
  onBeforeUnmount(() => clearTimeout(searchTimer))

  onMounted(() => {
    load()
    loadSummary()
  })
</script>

<template>
  <div>
    <div class="d-flex align-center mb-4 flex-wrap ga-2">
      <h1 class="text-h5">{{ t('shipments.title') }}</h1>
      <v-spacer />

      <v-text-field
        v-model="search"
        density="compact"
        hide-details
        max-width="240"
        :placeholder="t('shipments.searchPlaceholder')"
        prepend-inner-icon="mdi-magnify"
        single-line
      />

      <v-text-field
        v-model="dateFrom"
        density="compact"
        hide-details
        :label="t('shipments.dateFrom')"
        max-width="170"
        type="date"
      />

      <v-text-field
        v-model="dateTo"
        density="compact"
        hide-details
        :label="t('shipments.dateTo')"
        max-width="170"
        type="date"
      />

      <v-select
        v-model="status"
        clearable
        density="compact"
        hide-details
        :items="statusOptions.map(s => ({ title: t(`enums.status.${s}`), value: s }))"
        max-width="180"
        :placeholder="t('shipments.filterAll')"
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
      <v-col cols="6" sm="3">
        <v-card>
          <v-card-text>
            <div class="text-caption text-medium-emphasis">{{ t('shipments.summaryActive') }}</div>
            <div class="text-h5">{{ summary.aktif ?? '-' }}</div>
          </v-card-text>
        </v-card>
      </v-col>

      <v-col cols="6" sm="3">
        <v-card>
          <v-card-text>
            <div class="text-caption text-medium-emphasis">{{ t('shipments.summaryCompleted') }}</div>
            <div class="text-h5">{{ summary.selesai ?? '-' }}</div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <div class="text-medium-emphasis mb-4">{{ t('shipments.subtitle') }}</div>

    <v-alert v-if="unreachable" class="mb-4" type="warning" variant="tonal">{{ t('shipments.unreachable') }}</v-alert>

    <v-card>
      <v-data-table-server
        v-model:items-per-page="itemsPerPage"
        v-model:page="page"
        class="shipments-table"
        density="compact"
        fixed-header
        :headers="headers"
        hover
        :items="shipments"
        :items-length="total"
        :items-per-page-options="[10, 20, 50, 100]"
        :loading="loading"
        :no-data-text="t('shipments.noShipments')"
        @click:row="(_, { item }) => router.push(`/shipments/${item.id_dsd}`)"
      >
        <template #item.no="{ index }">{{ (page - 1) * itemsPerPage + index + 1 }}</template>
        <template #item.nomor_do="{ item }"><strong>{{ item.nomor_do ?? `#${item.id_dsd}` }}</strong></template>
        <template #item.no_spj="{ item }">{{ item.no_spj ?? '-' }}</template>
        <template #item.tanggal_loading="{ item }">{{ item.tanggal_loading ? formatDate(item.tanggal_loading) : '-' }}</template>
        <template #item.customer="{ item }">{{ item.customer ?? '-' }}</template>
        <template #item.driver="{ item }">{{ item.driver?.nama ?? '-' }}</template>
        <template #item.kendaraan="{ item }">{{ item.kendaraan ?? '-' }}</template>
        <template #item.produk="{ item }">{{ item.produk?.jenis ?? '-' }}</template>
        <template #item.volume_muatan_liter="{ item }">{{ liter(item.volume_muatan_liter) }}</template>
        <template #item.realisasi_volume_liter="{ item }">{{ liter(item.realisasi_volume_liter) }}</template>

        <template #item.selisih="{ item }">
          <span v-if="selisih(item) !== null" :class="selisih(item) === 0 ? 'text-success' : 'text-error'">{{ selisih(item) > 0 ? '+' : '' }}{{ liter(selisih(item)) }}</span>
          <span v-else>-</span>
        </template>

        <template #item.status="{ item }"><StatusChip :status="item.status_detail ?? item.status" /></template>

        <template #item.sla="{ item }">
          <v-chip v-if="item.sla?.terlambat_loading || item.sla?.terlambat_tiba" color="error" size="small" variant="tonal">{{ t('shipments.slaLate') }}</v-chip>
          <span v-else>-</span>
        </template>

        <template #item.actions="{ item }">
          <v-btn
            density="comfortable"
            icon="mdi-eye-outline"
            :title="t('shipments.viewDetail')"
            variant="text"
            @click.stop="router.push(`/shipments/${item.id_dsd}`)"
          />

          <v-btn
            density="comfortable"
            icon="mdi-file-pdf-box"
            :loading="pdfBusy === item.id_dsd"
            :title="t('shipments.printPdf')"
            variant="text"
            @click.stop="printPdf(item)"
          />
        </template>
      </v-data-table-server>
    </v-card>
  </div>
</template>

<style scoped>
.shipments-table :deep(td),
.shipments-table :deep(th) {
  font-size: 0.8125rem;
  padding-inline: 8px !important;
}
.shipments-table :deep(.nw) {
  white-space: nowrap;
}
.shipments-table :deep(.wrap) {
  min-width: 120px;
  max-width: 190px;
}
</style>
