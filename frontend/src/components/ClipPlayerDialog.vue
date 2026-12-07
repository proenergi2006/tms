<script setup>
  import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'

  // Pemutar klip video alert (rekaman event dari perangkat) langsung di TMS: MP4 atau HLS (.m3u8).
  const props = defineProps({ url: { type: String, default: '' }, title: { type: String, default: '' } })
  const open = defineModel({ type: Boolean, default: false })
  const { t } = useI18n()
  const videoEl = ref(null)
  const failed = ref(false)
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
    failed.value = false
    await nextTick()
    const v = videoEl.value
    if (!v || !props.url) {
      return
    }
    const isHls = /\.m3u8(?:\?|$)/i.test(props.url)
    if (isHls && !v.canPlayType('application/vnd.apple.mpegurl')) {
      try {
        const { default: Hls } = await import('hls.js')
        if (!Hls.isSupported()) {
          failed.value = true
          return
        }
        hls = new Hls()
        hls.on(Hls.Events.ERROR, (_e, d) => {
          if (d.fatal) {
            failed.value = true
          }
        })
        hls.loadSource(props.url)
        hls.attachMedia(v)
      } catch {
        failed.value = true
        return
      }
    } else {
      v.src = props.url
      v.addEventListener('error', () => {
        failed.value = true
      }, { once: true })
    }
    v.play().catch(() => {})
  }

  watch(open, v => (v ? play() : stop()))
  onBeforeUnmount(stop)
</script>

<template>
  <v-dialog v-model="open" max-width="820">
    <v-card>
      <v-card-title class="d-flex align-center ga-2">
        <v-icon icon="mdi-play-circle-outline" />
        <span class="text-truncate">{{ title || t('lg.clip.title') }}</span>
        <v-spacer />
        <v-btn icon="mdi-close" variant="text" @click="open = false" />
      </v-card-title>

      <v-card-text>
        <div class="clip-frame"><video ref="videoEl" controls playsinline /></div>

        <v-alert
          v-if="failed"
          class="mt-3"
          type="warning"
          variant="tonal"
        >
          {{ t('lg.clip.failed') }}
          <v-btn
            class="ml-2"
            :href="url"
            rel="noopener"
            size="small"
            target="_blank"
            variant="text"
          >{{ t('lg.clip.openNew') }}</v-btn>
        </v-alert>
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<style scoped>
.clip-frame { background: #000; border-radius: 8px; overflow: hidden; aspect-ratio: 16 / 9; }
.clip-frame video { width: 100%; height: 100%; background: #000; }
</style>
