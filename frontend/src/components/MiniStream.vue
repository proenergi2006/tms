<script setup>
  import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'

  // Pemutar kamera ringkas untuk tile Control Tower: memutar satu kanal (muted, autoplay) tanpa kontrol.
  const props = defineProps({ plate: { type: String, required: true }, channel: { type: Number, default: 0 } })
  const emit = defineEmits(['info'])
  const { t } = useI18n()
  const el = ref(null)
  const state = ref('loading') // loading | ok | none | error
  const demo = ref(false)
  let hls = null
  let info = null

  function stop () {
    hls?.destroy()
    hls = null
    if (el.value) {
      el.value.removeAttribute('src')
      el.value.load()
    }
  }

  async function play () {
    stop()
    const s = info?.streams?.[Math.min(props.channel, (info?.streams?.length ?? 1) - 1)]
    if (!s) {
      state.value = 'none'
      return
    }
    state.value = 'ok'
    await new Promise(r => setTimeout(r, 0))
    const v = el.value
    if (!v || s.type === 'iframe') {
      return
    }
    if (s.type === 'hls' && !v.canPlayType('application/vnd.apple.mpegurl')) {
      try {
        const { default: Hls } = await import('hls.js')
        if (!Hls.isSupported()) {
          state.value = 'error'
          return
        }
        hls = new Hls({ lowLatencyMode: true })
        hls.on(Hls.Events.ERROR, (_e, d) => {
          if (d.fatal) {
            state.value = 'error'
          }
        })
        hls.loadSource(s.url)
        hls.attachMedia(v)
      } catch {
        state.value = 'error'
        return
      }
    } else {
      v.src = s.url
    }
    v.play().catch(() => {})
  }

  async function load () {
    state.value = 'loading'
    try {
      info = (await logisticsApi.liveStream(props.plate)).data.data
      demo.value = !!info.demo
      emit('info', info)
      await play()
    } catch {
      state.value = 'error'
    }
  }

  watch(() => props.channel, () => info && play())
  onMounted(load)
  onBeforeUnmount(stop)
</script>

<template>
  <div class="ms">
    <video
      v-show="state === 'ok'"
      ref="el"
      autoplay
      muted
      playsinline
    />

    <div v-if="state !== 'ok'" class="ms-msg">
      <v-progress-circular v-if="state === 'loading'" indeterminate size="22" />

      <template v-else>
        <v-icon icon="mdi-video-off-outline" size="26" />
        <div>{{ t(state === 'none' ? 'lg.tower.noCamera' : 'lg.tower.camError') }}</div>
      </template>
    </div>

    <span v-if="state === 'ok'" class="ms-live">● LIVE<template v-if="demo"> · DEMO</template></span>
  </div>
</template>

<style scoped>
.ms { position: relative; width: 100%; height: 100%; background: #000; }
.ms video { width: 100%; height: 100%; object-fit: cover; }
.ms-msg { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 4px; align-items: center; justify-content: center; color: #94a3b8; font-size: 12px; text-align: center; padding: 8px; }
.ms-live { position: absolute; top: 6px; left: 6px; background: #d32f2f; color: #fff; font-size: 10px; font-weight: 700; padding: 1px 6px; border-radius: 4px; }
</style>
