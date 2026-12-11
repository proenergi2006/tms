<script setup>
  import { onBeforeUnmount, onMounted, ref } from 'vue'
  import { logisticsApi } from '@/api/logistics'
  import { formatDateTime } from '@/utils/format'

  // Panel kamera Control Tower: tidak bergantung pada pengiriman. Video baru dimuat saat diminta
  // (hemat kuota unit, dan setiap akses kamera tercatat di server).
  const cameras = ref([])
  const open = ref({}) // plat → { url, type } atau { error }
  let timer = null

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
  <div v-if="cameras.length > 0" class="cam-panel">
    <div v-for="c in cameras" :key="c.plate" class="cam" :class="{ 'cam--open': open[c.plate] }">
      <div class="cam-head">
        <v-icon icon="mdi-cctv" size="18" />
        <b>{{ c.plate }}</b>

        <v-chip :color="c.online ? 'success' : undefined" size="x-small" variant="flat">{{ c.online ? 'Online' : 'Offline' }}</v-chip>
        <span v-if="!c.online && c.last_seen_at" class="cam-seen">terakhir {{ formatDateTime(c.last_seen_at) }}</span>
        <v-spacer />

        <v-btn v-if="open[c.plate]" size="x-small" variant="text" @click="close(c.plate)">Tutup</v-btn>

        <v-btn
          v-else
          color="error"
          prepend-icon="mdi-play"
          size="x-small"
          variant="tonal"
          @click="watchCamera(c.plate)"
        >Tonton</v-btn>
      </div>

      <template v-if="open[c.plate]">
        <div v-if="open[c.plate].error" class="cam-msg">{{ open[c.plate].error }}</div>

        <template v-else>
          <div v-if="!c.online" class="cam-msg">Kamera sedang offline, video mungkin tidak tampil.</div>
          <iframe allow="autoplay; fullscreen" class="cam-frame" :src="open[c.plate].url" :title="`Kamera ${c.plate}`" />
        </template>
      </template>
    </div>
  </div>
</template>

<style scoped>
.cam-panel { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 10px; margin-bottom: 8px; }
.cam { background: #111b2e; border: 2px solid #1f2d4a; border-radius: 10px; overflow: hidden; }
.cam--open { grid-column: 1 / -1; }
.cam-head { display: flex; align-items: center; gap: 8px; padding: 6px 10px; font-size: 13px; }
.cam-seen { color: #94a3b8; font-size: 11.5px; }
.cam-msg { color: #fcd34d; font-size: 12.5px; padding: 6px 10px; }
.cam-frame { width: 100%; height: 70vh; border: 0; display: block; background: #000; }
</style>
