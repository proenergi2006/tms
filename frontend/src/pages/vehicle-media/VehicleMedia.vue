<script setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { formatDateTime } from '@/utils/format'

  // Galeri video/foto kejadian dari alert kendaraan. McEasy tidak menyediakan API daftar "Vehicle Media",
  // jadi yang tampil di sini hanya media yang menempel pada alert.
  const { t } = useI18n()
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
      const status = error_.response?.status
      error.value = error_.response?.data?.message ?? `${t('vehicleMedia.loadFailed')}${status ? ` (HTTP ${status})` : ''}`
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

  const coords = m => (m.latitude !== null && m.longitude !== null ? `${m.latitude.toFixed(5)}, ${m.longitude.toFixed(5)}` : null)
  const mapUrl = m => `https://www.google.com/maps?q=${m.latitude},${m.longitude}`

  // Thumbnail dimuat saat kartu terlihat (foto kejadian, atau cuplikan awal video) beserta nama jalannya.
  // Dibatasi supaya galeri tidak menghabiskan proses server: 4 thumbnail sekaligus, alamat satu per satu.
  function limited (max) {
    let active = 0
    const queue = []
    const next = () => {
      if (active >= max || queue.length === 0) return
      active++
      queue.shift()().finally(() => {
        active--
        next()
      })
    }

    return task => {
      queue.push(task)
      next()
    }
  }
  const thumbQueue = limited(4)
  const addressQueue = limited(1)

  const thumbs = ref({})
  const addresses = ref({})
  async function fetchAddress (id) {
    try {
      addresses.value[id] = (await logisticsApi.mediaAddress(id)).data.data.address ?? ''
    } catch { /* nama jalan hanya pelengkap */ }
  }
  function loadThumb (m, visible) {
    if (!visible || thumbs.value[m.id]) return
    thumbs.value[m.id] = {}
    thumbQueue(async () => {
      try {
        const d = (await logisticsApi.mediaItem(m.id)).data.data
        thumbs.value[m.id] = d.photo ? { photo: d.photo, video: d.video } : { video: d.video }
      } catch {
        thumbs.value[m.id] = { failed: true }
      }
    })
    if (!m.address) addressQueue(() => fetchAddress(m.id))
  }
  function thumbFailed (id) {
    const th = thumbs.value[id]
    thumbs.value[id] = th.photo ? { video: th.video } : { failed: true }
  }
  const street = m => addresses.value[m.id] || m.address || m.geofence || ''

  // Jendela detail: media + informasi kejadian. Tautan vendor cepat kedaluwarsa, jadi diminta yang segar.
  const detail = ref({ show: false, item: null, video: '', photo: '', view: 'video', loading: false, failed: false })
  async function openDetail (m) {
    detail.value = { show: true, item: m, video: '', photo: '', view: m.has_video ? 'video' : 'photo', loading: true, failed: false }
    if (!street(m)) fetchAddress(m.id)
    try {
      const d = (await logisticsApi.mediaItem(m.id)).data.data
      if (detail.value.item?.id !== m.id) return
      Object.assign(detail.value, { video: d.video ?? '', photo: d.photo ?? '' })
      detail.value.failed = !(detail.value.view === 'video' ? d.video : d.photo)
    } catch {
      detail.value.failed = true
    } finally {
      detail.value.loading = false
    }
  }
  watch(() => detail.value.view, () => {
    detail.value.failed = false
  })
  const detailRows = computed(() => {
    const m = detail.value.item
    if (!m) return []

    return [
      [t('vehicleMedia.savedAt'), formatDateTime(m.occurred_at)],
      [t('vehicleMedia.location'), addresses.value[m.id] || m.address || coords(m) || '-'],
      [t('vehicleMedia.geofence'), m.geofence || '-'],
      [t('vehicleMedia.driver'), m.driver_name || '-'],
      [t('vehicleMedia.vehicleType'), m.vehicle_type || '-'],
      [t('vehicleMedia.cameraLabel'), m.channel ? t('vehicleMedia.camera', { n: m.channel }) : '-'],
    ]
  })
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-2 mb-1">
      <h1 class="text-h5 font-weight-bold">{{ t('vehicleMedia.title') }}</h1>
      <v-spacer />

      <v-btn
        v-if="webUrl"
        :href="webUrl"
        prepend-icon="mdi-open-in-new"
        rel="noopener"
        target="_blank"
        variant="tonal"
      >{{ t('vehicleMedia.openMcEasy') }}</v-btn>
    </div>

    <div class="text-body-2 text-medium-emphasis mb-3">{{ t('vehicleMedia.subtitle') }}</div>

    <div class="d-flex flex-wrap ga-2 mb-3">
      <v-select
        v-model="plate"
        clearable
        density="compact"
        hide-details
        :items="plates"
        :label="t('vehicleMedia.unit')"
        max-width="220"
        min-width="180"
      />

      <v-select
        v-model="type"
        clearable
        density="compact"
        hide-details
        :items="types"
        :label="t('vehicleMedia.eventType')"
        max-width="300"
        min-width="220"
      />

      <v-text-field
        v-model="from"
        clearable
        density="compact"
        hide-details
        :label="t('vehicleMedia.from')"
        style="max-width: 200px"
        type="date"
      />

      <v-text-field
        v-model="to"
        clearable
        density="compact"
        hide-details
        :label="t('vehicleMedia.to')"
        style="max-width: 200px"
        type="date"
      />
    </div>

    <v-alert v-if="error" class="mb-3" type="warning" variant="tonal">{{ error }}</v-alert>
    <v-progress-linear v-if="loading" class="mb-2" indeterminate />

    <div v-if="!loading && items.length === 0" class="text-medium-emphasis pa-6">{{ t('vehicleMedia.empty') }}</div>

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
          <div v-intersect="visible => loadThumb(m, visible)" class="media-thumb" @click="openDetail(m)">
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

            <v-chip
              v-if="m.channel"
              class="media-channel"
              color="black"
              size="small"
              variant="flat"
            >{{ t('vehicleMedia.camera', { n: m.channel }) }}</v-chip>
          </div>

          <v-card-text class="flex-grow-1">
            <div class="font-weight-bold">{{ m.plate }}</div>
            <div class="text-body-2">{{ m.title }}</div>
            <div class="text-caption text-medium-emphasis">{{ formatDateTime(m.occurred_at) }}</div>

            <div v-if="street(m)" class="text-caption d-flex ga-1 mt-1">
              <v-icon icon="mdi-map-marker-outline" size="14" />
              <span>{{ street(m) }}</span>
            </div>
          </v-card-text>

          <v-card-actions class="flex-wrap">
            <v-btn size="small" variant="tonal" @click="openDetail(m)">{{ t('vehicleMedia.detail') }}</v-btn>
            <v-btn size="small" :to="{ path: '/video-history', query: { plate: m.plate, at: m.occurred_at } }" variant="text">{{ t('vehicleMedia.videoHistory') }}</v-btn>
          </v-card-actions>
        </v-card>
      </v-col>
    </v-row>

    <div v-if="lastPage > 1" class="mt-3">
      <v-pagination v-model="page" :length="lastPage" :total-visible="7" />
    </div>

    <div v-if="total > 0" class="text-caption text-medium-emphasis text-center mt-1">{{ t('vehicleMedia.total', { n: total }) }}</div>

    <v-dialog v-model="detail.show" max-width="1000">
      <v-card v-if="detail.item">
        <v-card-title class="d-flex align-center ga-2">
          <span class="text-truncate">{{ detail.item.plate }} - {{ detail.item.title }}</span>
          <v-spacer />
          <v-btn icon="mdi-close" variant="text" @click="detail.show = false" />
        </v-card-title>

        <v-card-text>
          <v-row>
            <v-col cols="12" md="8">
              <v-btn-toggle
                v-if="detail.item.has_video && detail.item.has_photo"
                v-model="detail.view"
                class="mb-2"
                density="compact"
                mandatory
                variant="outlined"
              >
                <v-btn value="video">{{ t('vehicleMedia.video') }}</v-btn>
                <v-btn value="photo">{{ t('vehicleMedia.photo') }}</v-btn>
              </v-btn-toggle>

              <v-progress-linear v-if="detail.loading" indeterminate />

              <template v-else>
                <v-alert v-if="detail.failed" type="warning" variant="tonal">
                  {{ t('vehicleMedia.mediaFailed') }}
                  <v-btn
                    v-if="detail.view === 'video' && detail.video"
                    class="ml-2"
                    :href="detail.video"
                    rel="noopener"
                    size="small"
                    target="_blank"
                    variant="text"
                  >{{ t('vehicleMedia.newTab') }}</v-btn>
                </v-alert>

                <video
                  v-else-if="detail.view === 'video' && detail.video"
                  autoplay
                  class="detail-media"
                  controls
                  playsinline
                  :src="detail.video"
                  @error="detail.failed = true"
                />

                <img
                  v-else-if="detail.photo"
                  alt=""
                  class="detail-media"
                  :src="detail.photo"
                  @error="detail.failed = true"
                >
              </template>
            </v-col>

            <v-col cols="12" md="4">
              <div class="text-subtitle-1 font-weight-bold mb-2">{{ t('vehicleMedia.info') }}</div>

              <div v-for="[label, value] in detailRows" :key="label" class="mb-3">
                <div class="text-caption text-medium-emphasis">{{ label }}</div>
                <div class="text-body-2">{{ value }}</div>
              </div>

              <v-btn
                v-if="coords(detail.item)"
                :href="mapUrl(detail.item)"
                prepend-icon="mdi-map-marker-outline"
                rel="noopener"
                size="small"
                target="_blank"
                variant="tonal"
              >{{ t('vehicleMedia.viewOnMap') }}</v-btn>
            </v-col>
          </v-row>
        </v-card-text>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.media-thumb { position: relative; aspect-ratio: 16 / 9; background: #1B2A4A; display: flex; align-items: center; justify-content: center; cursor: pointer; overflow: hidden; }
.media-thumb img, .media-thumb video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; pointer-events: none; }
.media-channel { position: absolute; left: 8px; top: 8px; }
.detail-media { display: block; width: 100%; max-height: 70vh; background: #000; border-radius: 8px; object-fit: contain; }
.media-icon { position: relative; filter: drop-shadow(0 0 6px rgba(0, 0, 0, .7)); }
</style>
