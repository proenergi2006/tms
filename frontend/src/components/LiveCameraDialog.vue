<script setup>
  import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import IntercomPanel from '@/components/IntercomPanel.vue'
  import { useAuthStore } from '@/stores/auth'

  // Siaran langsung kamera unit (jalan + pengemudi/DMS) dan tombol hubungi driver.
  // Video tidak lewat/disimpan TMS: alamat stream diminta ke adapter vendor, diputar langsung di browser.
  const props = defineProps({
    plate: { type: String, default: '' },
    driverName: { type: String, default: '' },
    driverPhone: { type: String, default: '' },
    reference: { type: String, default: '' },
  })
  const open = defineModel({ type: Boolean, default: false })
  const { t } = useI18n()
  const canTalk = computed(() => useAuthStore().hasPermission('intercom.talk'))

  const loading = ref(false)
  const info = ref(null)
  const failed = ref(false)
  const channel = ref(0)
  const playError = ref(false)
  const videoEl = ref(null)
  let hls = null

  const current = computed(() => info.value?.streams?.[channel.value] ?? null)
  const phoneDigits = computed(() => (props.driverPhone ?? '').replaceAll(/\D/g, ''))
  const waNumber = computed(() => (phoneDigits.value.startsWith('0') ? `62${phoneDigits.value.slice(1)}` : phoneDigits.value))

  function stop () {
    if (hls) {
      hls.destroy()
      hls = null
    }
    if (videoEl.value) {
      videoEl.value.removeAttribute('src')
      videoEl.value.load()
    }
  }

  async function play () {
    stop()
    playError.value = false
    const s = current.value
    if (!s || s.type === 'iframe') {
      return
    }
    await nextTick()
    const v = videoEl.value
    if (!v) {
      return
    }
    if (s.type === 'hls' && !v.canPlayType('application/vnd.apple.mpegurl')) {
      try {
        const { default: Hls } = await import('hls.js')
        if (!Hls.isSupported()) {
          playError.value = true
          return
        }
        hls = new Hls({ lowLatencyMode: true })
        hls.on(Hls.Events.ERROR, (_e, d) => {
          if (d.fatal) {
            playError.value = true
          }
        })
        hls.loadSource(s.url)
        hls.attachMedia(v)
      } catch {
        playError.value = true
        return
      }
    } else {
      v.src = s.url
      v.addEventListener('error', () => {
        playError.value = true
      }, { once: true })
    }
    v.play().catch(() => {})
  }

  async function load () {
    loading.value = true
    failed.value = false
    info.value = null
    channel.value = 0
    try {
      info.value = (await logisticsApi.liveStream(props.plate)).data.data
    } catch {
      failed.value = true
    } finally {
      loading.value = false
    }
    await play()
  }

  watch(open, v => {
    if (v && props.plate) {
      load()
    } else {
      stop()
    }
  })
  watch(channel, play)
  onBeforeUnmount(stop)
</script>

<template>
  <v-dialog v-model="open" max-width="860" scrollable>
    <v-card>
      <v-card-title class="d-flex align-center ga-2 flex-wrap">
        <v-icon color="error" icon="mdi-video-wireless-outline" />
        <span>{{ t('lg.live.title') }} · {{ plate }}</span>
        <v-chip v-if="info?.demo" color="warning" size="small" variant="flat">{{ t('lg.live.demo') }}</v-chip>
        <v-spacer />
        <v-btn icon="mdi-close" variant="text" @click="open = false" />
      </v-card-title>

      <v-card-text>
        <div v-if="reference || driverName" class="text-body-2 text-medium-emphasis mb-3">
          {{ [reference, driverName].filter(Boolean).join(' · ') }}
        </div>

        <v-skeleton-loader v-if="loading" type="image" />
        <v-alert v-else-if="failed" type="error" variant="tonal">{{ t('lg.live.failed') }}</v-alert>

        <template v-else-if="info">
          <template v-if="info.available">
            <v-btn-toggle
              v-model="channel"
              class="mb-3"
              color="primary"
              density="comfortable"
              mandatory
              variant="outlined"
            >
              <v-btn v-for="(s, i) in info.streams" :key="s.channel" size="small" :value="i">{{ s.label }}</v-btn>
            </v-btn-toggle>

            <div class="live-frame">
              <iframe v-if="current?.type === 'iframe'" allow="autoplay; fullscreen" :src="current.url" title="live" />

              <video
                v-else
                ref="videoEl"
                autoplay
                controls
                muted
                playsinline
              />

              <v-chip class="live-badge" color="error" size="small" variant="flat">● LIVE</v-chip>
            </div>

            <v-alert v-if="playError" class="mt-3" type="warning" variant="tonal">{{ t('lg.live.playError') }}</v-alert>
            <div v-if="info.demo" class="text-caption text-medium-emphasis mt-2">{{ t('lg.live.demoNote') }}</div>
          </template>

          <v-alert v-else type="info" variant="tonal">
            <div class="font-weight-bold">{{ t(`lg.live.reason.${info.reason ?? 'not_configured'}`) }}</div>
            <div class="text-body-2">{{ t(`lg.live.reasonHelp.${info.reason ?? 'not_configured'}`) }}</div>
          </v-alert>

          <div v-if="info.camera_status && info.camera_status !== 'ok'" class="mt-3">
            <v-chip color="error" prepend-icon="mdi-camera-off-outline" size="small" variant="tonal">{{ t(`lg.live.cam.${info.camera_status}`) }}</v-chip>
          </div>
        </template>

        <template v-if="canTalk">
          <v-divider class="my-4" />
          <IntercomPanel :active="open" :plate="plate" />
        </template>

        <v-divider class="my-4" />

        <div class="text-subtitle-2 mb-2">{{ t('lg.live.contactDriver') }}</div>

        <div v-if="phoneDigits" class="d-flex align-center flex-wrap ga-2">
          <span class="text-body-1 font-weight-medium">{{ driverName }} · {{ driverPhone }}</span>
          <v-spacer />
          <v-btn color="success" :href="`tel:${phoneDigits}`" prepend-icon="mdi-phone" variant="flat">{{ t('lg.live.call') }}</v-btn>

          <v-btn
            color="success"
            :href="`https://wa.me/${waNumber}`"
            prepend-icon="mdi-whatsapp"
            rel="noopener"
            target="_blank"
            variant="tonal"
          >WhatsApp</v-btn>
        </div>

        <div v-else class="text-body-2 text-medium-emphasis">{{ t('lg.live.noPhone') }}</div>
        <div class="text-caption text-medium-emphasis mt-2">{{ t('lg.live.logNote') }}</div>
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<style scoped>
.live-frame { position: relative; background: #000; border-radius: 8px; overflow: hidden; aspect-ratio: 16 / 9; }
.live-frame video, .live-frame iframe { width: 100%; height: 100%; border: 0; background: #000; }
.live-badge { position: absolute; top: 10px; left: 10px; }
</style>
