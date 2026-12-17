<script setup>
  import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'

  // Pemutar kamera JALAN untuk tampilan publik (tautan berbagi). Tanpa intercom, tanpa kamera pengemudi.
  // `fetcher(plate)` memanggil API publik; komponen ini tidak memakai API ber-login.
  const props = defineProps({ plate: { type: String, default: '' }, fetcher: { type: Function, required: true } })
  const open = defineModel({ type: Boolean, default: false })
  const { t } = useI18n()

  const loading = ref(false)
  const info = ref(null)
  const error = ref('')
  const playError = ref(false)
  const videoEl = ref(null)
  let hls = null

  function stop () {
    hls?.destroy()
    hls = null
    if (videoEl.value) {
      videoEl.value.removeAttribute('src')
      videoEl.value.load()
    }
  }

  async function play () {
    stop()
    const s = info.value?.streams?.[0]
    if (!s || s.type === 'iframe') return
    await nextTick()
    const v = videoEl.value
    if (!v) return
    if (s.type === 'hls' && !v.canPlayType('application/vnd.apple.mpegurl')) {
      try {
        const { default: Hls } = await import('hls.js')
        hls = new Hls({ lowLatencyMode: true })
        hls.on(Hls.Events.ERROR, (_e, d) => {
          if (d.fatal) playError.value = true
        })
        hls.loadSource(s.url)
        hls.attachMedia(v)
      } catch {
        playError.value = true
      }
    } else {
      v.src = s.url
    }
    v.play().catch(() => {})
  }

  async function load () {
    loading.value = true
    error.value = ''
    info.value = null
    playError.value = false
    try {
      info.value = await props.fetcher(props.plate)
    } catch (error_) {
      error.value = error_.response?.data?.message ?? t('share.camFailed')
    } finally {
      loading.value = false
    }
    await play()
  }

  watch(open, v => {
    if (v && props.plate) load()
    else stop()
  })
  onBeforeUnmount(stop)
</script>

<template>
  <v-dialog v-model="open" max-width="860">
    <v-card>
      <v-card-title class="d-flex align-center ga-2">
        <v-icon color="error" icon="mdi-video-wireless-outline" />
        <span>{{ t('share.camTitle') }} · {{ plate }}</span>
        <v-spacer />
        <v-btn icon="mdi-close" variant="text" @click="open = false" />
      </v-card-title>

      <v-card-text>
        <v-skeleton-loader v-if="loading" type="image" />
        <v-alert v-else-if="error" type="warning" variant="tonal">{{ error }}</v-alert>

        <template v-else-if="info">
          <div v-if="info.available" class="sc-frame">
            <iframe v-if="info.streams[0].type === 'iframe'" allow="autoplay; fullscreen" :src="info.streams[0].url" title="live" />

            <video
              v-else
              ref="videoEl"
              autoplay
              controls
              muted
              playsinline
            />

            <v-chip class="sc-badge" color="error" size="small" variant="flat">● LIVE</v-chip>
          </div>

          <v-alert v-else type="info" variant="tonal">{{ t('share.camNone') }}</v-alert>
          <v-alert v-if="playError" class="mt-3" type="warning" variant="tonal">{{ t('lg.live.playError') }}</v-alert>
        </template>

        <div class="text-caption text-medium-emphasis mt-2">{{ t('share.camNote') }}</div>
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<style scoped>
.sc-frame { position: relative; background: #000; border-radius: 8px; overflow: hidden; aspect-ratio: 16 / 9; }
.sc-frame video, .sc-frame iframe { width: 100%; height: 100%; border: 0; background: #000; }
.sc-badge { position: absolute; top: 10px; left: 10px; }
</style>
