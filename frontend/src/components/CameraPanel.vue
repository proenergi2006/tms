<script setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { logisticsApi } from '@/api/logistics'
  import { formatDateTime } from '@/utils/format'

  // Panel kamera Control Tower: tidak bergantung pada pengiriman. Video baru dimuat saat diminta
  // (hemat kuota unit, dan setiap akses kamera tercatat di server). Untuk puluhan unit: cari, saring,
  // urut (alert dulu, lalu online), bagi halaman, dan batasi jumlah video yang terbuka bersamaan.
  const MAX_OPEN = 4
  const PER_PAGE = 12

  const cameras = ref([])
  const open = ref({}) // plat → { url, type } atau { error }
  const search = ref('')
  const filter = ref('all')
  const page = ref(1)
  let timer = null

  const openCount = computed(() => Object.keys(open.value).length)
  const counts = computed(() => ({
    all: cameras.value.length,
    online: cameras.value.filter(c => c.online).length,
    offline: cameras.value.filter(c => !c.online).length,
    alert: cameras.value.filter(c => c.open_alerts > 0).length,
  }))

  const rank = c => (c.open_alerts > 0 ? 0 : (c.online ? 1 : 2))
  const filtered = computed(() => {
    const needle = search.value.trim().toLowerCase()

    return cameras.value
      .filter(c => !needle || c.plate.toLowerCase().includes(needle))
      .filter(c => filter.value === 'all'
        || (filter.value === 'online' && c.online)
        || (filter.value === 'offline' && !c.online)
        || (filter.value === 'alert' && c.open_alerts > 0))
      .toSorted((a, b) => rank(a) - rank(b) || a.plate.localeCompare(b.plate))
  })
  const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
  const shown = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
  // Kartu yang sedang dibuka selalu tampil di atas, di mana pun halamannya.
  const openCards = computed(() => cameras.value.filter(c => open.value[c.plate]))
  const listed = computed(() => shown.value.filter(c => !open.value[c.plate]))

  watch([search, filter], () => {
    page.value = 1
  })
  watch(pages, n => {
    if (page.value > n) page.value = n
  })

  async function load () {
    try {
      cameras.value = (await logisticsApi.cameras()).data.data
    } catch {
      cameras.value = []
    }
  }

  function close (plate) {
    const next = { ...open.value }
    delete next[plate]
    open.value = next
  }

  async function watchCamera (plate) {
    if (openCount.value >= MAX_OPEN) return
    try {
      const info = (await logisticsApi.liveStream(plate)).data.data
      const stream = info.streams[0]
      open.value = { ...open.value, [plate]: stream ?? { error: 'Alamat kamera belum diatur di server.' } }
    } catch (error) {
      open.value = { ...open.value, [plate]: { error: error.response?.data?.message ?? 'Kamera tidak bisa dimuat.' } }
    }
  }

  onMounted(() => {
    load()
    timer = setInterval(load, 60_000)
  })
  onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div v-if="cameras.length > 0" class="cam-wrap">
    <div class="cam-bar">
      <v-icon icon="mdi-cctv" />
      <b>Kamera</b>

      <v-text-field
        v-model="search"
        class="cam-search"
        clearable
        density="compact"
        hide-details
        placeholder="Cari plat"
        prepend-inner-icon="mdi-magnify"
        variant="outlined"
      />

      <v-chip
        v-for="f in ['all', 'online', 'offline', 'alert']"
        :key="f"
        :color="filter === f ? (f === 'alert' ? 'error' : 'primary') : undefined"
        size="small"
        :variant="filter === f ? 'flat' : 'tonal'"
        @click="filter = f"
      >{{ { all: 'Semua', online: 'Online', offline: 'Offline', alert: 'Ada alert' }[f] }} · {{ counts[f] }}</v-chip>
    </div>

    <div v-if="openCount >= MAX_OPEN" class="cam-limit">Maksimal {{ MAX_OPEN }} video terbuka bersamaan. Tutup salah satu untuk membuka yang lain.</div>

    <div v-if="openCards.length > 0" class="cam-open">
      <div v-for="c in openCards" :key="c.plate" class="cam cam--open">
        <div class="cam-head">
          <v-icon icon="mdi-cctv" size="18" />
          <b>{{ c.plate }}</b>
          <v-chip :color="c.online ? 'success' : undefined" size="x-small" variant="flat">{{ c.online ? 'Online' : 'Offline' }}</v-chip>
          <v-spacer />
          <v-btn size="x-small" variant="text" @click="close(c.plate)">Tutup</v-btn>
        </div>

        <div v-if="open[c.plate].error" class="cam-msg">{{ open[c.plate].error }}</div>

        <template v-else>
          <div v-if="!c.online" class="cam-msg">Kamera sedang offline, video mungkin tidak tampil.</div>
          <iframe allow="autoplay; fullscreen" class="cam-frame" :src="open[c.plate].url" :title="`Kamera ${c.plate}`" />
        </template>
      </div>
    </div>

    <div v-if="filtered.length === 0" class="cam-msg">Tidak ada unit yang cocok.</div>

    <div class="cam-panel">
      <div v-for="c in listed" :key="c.plate" class="cam">
        <div class="cam-head">
          <v-icon icon="mdi-cctv" size="18" />
          <b>{{ c.plate }}</b>
          <v-chip :color="c.online ? 'success' : undefined" size="x-small" variant="flat">{{ c.online ? 'Online' : 'Offline' }}</v-chip>

          <v-chip
            v-if="c.open_alerts > 0"
            color="error"
            size="x-small"
            variant="flat"
          >{{ c.open_alerts }} alert</v-chip>

          <v-spacer />

          <v-btn
            color="error"
            :disabled="openCount >= MAX_OPEN"
            prepend-icon="mdi-play"
            size="x-small"
            variant="tonal"
            @click="watchCamera(c.plate)"
          >Tonton</v-btn>
        </div>

        <div v-if="!c.online && c.last_seen_at" class="cam-seen">Terakhir terlihat {{ formatDateTime(c.last_seen_at) }}</div>
      </div>
    </div>

    <div v-if="pages > 1" class="cam-pager">
      <v-btn
        density="comfortable"
        :disabled="page <= 1"
        icon="mdi-chevron-left"
        variant="text"
        @click="page--"
      />

      <span>Halaman {{ page }}/{{ pages }} · {{ filtered.length }} unit</span>

      <v-btn
        density="comfortable"
        :disabled="page >= pages"
        icon="mdi-chevron-right"
        variant="text"
        @click="page++"
      />
    </div>
  </div>
</template>

<style scoped>
.cam-wrap { margin-bottom: 8px; }
.cam-bar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 8px; }
.cam-search { max-width: 220px; }
.cam-limit { color: #fcd34d; font-size: 12.5px; margin-bottom: 6px; }
.cam-open { display: grid; grid-template-columns: repeat(auto-fit, minmax(480px, 1fr)); gap: 10px; margin-bottom: 10px; }
.cam-panel { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 8px; }
.cam { background: #111b2e; border: 2px solid #1f2d4a; border-radius: 10px; overflow: hidden; }
.cam-head { display: flex; align-items: center; gap: 8px; padding: 6px 10px; font-size: 13px; }
.cam-seen { color: #94a3b8; font-size: 11.5px; padding: 0 10px 6px; }
.cam-msg { color: #fcd34d; font-size: 12.5px; padding: 6px 10px; }
.cam-frame { width: 100%; height: 55vh; border: 0; display: block; background: #000; }
.cam-pager { display: flex; align-items: center; justify-content: center; gap: 10px; color: #94a3b8; font-size: 13px; margin-top: 8px; }
</style>
