<script setup>
  import { onMounted, ref, watch } from 'vue'
  import { logisticsApi } from '@/api/logistics'
  import ClipPlayerDialog from '@/components/ClipPlayerDialog.vue'
  import { formatDateTime } from '@/utils/format'

  // Galeri video/foto kejadian dari alert kendaraan. McEasy tidak menyediakan API daftar "Vehicle Media",
  // jadi yang tampil di sini hanya media yang menempel pada alert.
  const items = ref([])
  const plates = ref([])
  const types = ref([])
  const webUrl = ref('')
  const total = ref(0)
  const page = ref(1)
  const lastPage = ref(1)
  const plate = ref(null)
  const type = ref(null)
  const from = ref('')
  const to = ref('')
  const loading = ref(false)
  const error = ref('')

  async function load () {
    loading.value = true
    error.value = ''
    try {
      const { data } = await logisticsApi.media({
        plate: plate.value ?? undefined, type: type.value ?? undefined, from: from.value || undefined, to: to.value || undefined, page: page.value,
      })
      items.value = data.data
      thumbs.value = {}
      plates.value = data.plates
      types.value = data.types
      webUrl.value = data.web_url
      total.value = data.meta.total
      lastPage.value = data.meta.last_page
    } catch (error_) {
      error.value = error_.response?.data?.message ?? 'Media tidak bisa dimuat.'
    } finally {
      loading.value = false
    }
  }
  onMounted(load)
  watch(page, load)
  watch([plate, type, from, to], () => {
    if (page.value === 1) load()
    else page.value = 1
  })

  // Tautan vendor cepat kedaluwarsa: minta yang segar setiap kali dibuka.
  const clip = ref({ show: false, url: '', title: '' })
  const photo = ref({ show: false, url: '', title: '', failed: false, loading: false })

  // Thumbnail dimuat saat kartu terlihat: foto kejadian bila ada, selain itu cuplikan awal video.
  const thumbs = ref({})
  async function loadThumb (m, visible) {
    if (!visible || thumbs.value[m.id]) return
    thumbs.value[m.id] = {}
    try {
      const d = (await logisticsApi.mediaItem(m.id)).data.data
      thumbs.value[m.id] = d.photo ? { photo: d.photo, video: d.video } : { video: d.video }
    } catch {
      thumbs.value[m.id] = { failed: true }
    }
  }
  function thumbFailed (id) {
    const t = thumbs.value[id]
    thumbs.value[id] = t.photo ? { video: t.video } : { failed: true }
  }

  async function playVideo (m) {
    clip.value = { show: true, url: '', title: `${m.plate} · ${m.title}` }
    try {
      clip.value.url = (await logisticsApi.mediaItem(m.id)).data.data.video ?? ''
    } catch {
      clip.value.show = false
      error.value = 'Video tidak bisa diambil.'
    }
  }

  async function showPhoto (m) {
    photo.value = { show: true, url: '', title: `${m.plate} · ${m.title}`, failed: false, loading: true }
    try {
      photo.value.url = (await logisticsApi.mediaItem(m.id)).data.data.photo ?? ''
      photo.value.failed = !photo.value.url
    } catch {
      photo.value.failed = true
    } finally {
      photo.value.loading = false
    }
  }
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-2 mb-1">
      <h1 class="text-h5 font-weight-bold">Media Kendaraan</h1>
      <v-spacer />

      <v-btn
        v-if="webUrl"
        :href="webUrl"
        prepend-icon="mdi-open-in-new"
        rel="noopener"
        target="_blank"
        variant="tonal"
      >Buka di McEasy</v-btn>
    </div>

    <div class="text-body-2 text-medium-emphasis mb-3">Video dan foto dari kejadian (alert) kendaraan. Media yang diambil manual di McEasy hanya bisa dilihat di aplikasi McEasy.</div>

    <div class="d-flex flex-wrap ga-2 mb-3">
      <v-select
        v-model="plate"
        clearable
        density="compact"
        hide-details
        :items="plates"
        label="Unit"
        max-width="220"
        min-width="180"
      />

      <v-select
        v-model="type"
        clearable
        density="compact"
        hide-details
        :items="types"
        label="Jenis kejadian"
        max-width="300"
        min-width="220"
      />

      <v-text-field
        v-model="from"
        clearable
        density="compact"
        hide-details
        label="Dari"
        style="max-width: 200px"
        type="date"
      />

      <v-text-field
        v-model="to"
        clearable
        density="compact"
        hide-details
        label="Sampai"
        style="max-width: 200px"
        type="date"
      />
    </div>

    <v-alert v-if="error" class="mb-3" type="warning" variant="tonal">{{ error }}</v-alert>
    <v-progress-linear v-if="loading" class="mb-2" indeterminate />

    <div v-if="!loading && items.length === 0" class="text-medium-emphasis pa-6">Belum ada media pada filter ini.</div>

    <v-row dense>
      <v-col
        v-for="m in items"
        :key="m.id"
        cols="12"
        lg="3"
        md="4"
        sm="6"
      >
        <v-card class="h-100 d-flex flex-column">
          <div v-intersect="visible => loadThumb(m, visible)" class="media-thumb" @click="m.has_video ? playVideo(m) : showPhoto(m)">
            <img v-if="thumbs[m.id]?.photo" alt="" :src="thumbs[m.id].photo" @error="thumbFailed(m.id)">

            <video
              v-else-if="thumbs[m.id]?.video"
              muted
              playsinline
              preload="metadata"
              :src="`${thumbs[m.id].video}#t=0.5`"
              @error="thumbFailed(m.id)"
            />

            <v-icon class="media-icon" color="white" :icon="m.has_video ? 'mdi-play-circle-outline' : 'mdi-image-outline'" size="56" />
          </div>

          <v-card-text class="flex-grow-1">
            <div class="font-weight-bold">{{ m.plate }}</div>
            <div class="text-body-2">{{ m.title }}</div>
            <div class="text-caption text-medium-emphasis">{{ formatDateTime(m.occurred_at) }}</div>
          </v-card-text>

          <v-card-actions class="flex-wrap">
            <v-btn v-if="m.has_video" size="small" variant="tonal" @click="playVideo(m)">Video</v-btn>
            <v-btn v-if="m.has_photo" size="small" variant="tonal" @click="showPhoto(m)">Foto</v-btn>
            <v-btn size="small" :to="{ path: '/video-history', query: { plate: m.plate, at: m.occurred_at } }" variant="text">Riwayat video</v-btn>
          </v-card-actions>
        </v-card>
      </v-col>
    </v-row>

    <div v-if="lastPage > 1" class="mt-3">
      <v-pagination v-model="page" :length="lastPage" :total-visible="7" />
    </div>

    <div v-if="total > 0" class="text-caption text-medium-emphasis text-center mt-1">{{ total }} kejadian bermedia</div>

    <ClipPlayerDialog v-model="clip.show" :title="clip.title" :url="clip.url" />

    <v-dialog v-model="photo.show" max-width="820">
      <v-card>
        <v-card-title class="d-flex align-center ga-2">
          <v-icon icon="mdi-image-outline" />
          <span class="text-truncate">{{ photo.title }}</span>
          <v-spacer />
          <v-btn icon="mdi-close" variant="text" @click="photo.show = false" />
        </v-card-title>

        <v-card-text>
          <v-progress-linear v-if="photo.loading" indeterminate />
          <v-alert v-else-if="photo.failed" type="warning" variant="tonal">Foto tidak bisa diambil dari McEasy.</v-alert>
          <v-img v-else max-height="70vh" :src="photo.url" @error="photo.failed = true" />
        </v-card-text>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.media-thumb { position: relative; aspect-ratio: 16 / 9; background: #1B2A4A; display: flex; align-items: center; justify-content: center; cursor: pointer; overflow: hidden; }
.media-thumb img, .media-thumb video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; pointer-events: none; }
.media-icon { position: relative; filter: drop-shadow(0 0 6px rgba(0, 0, 0, .7)); }
</style>
