<script setup>
  import { onBeforeUnmount, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'

  // Intercom control tower → speaker kabin: pesan suara cepat/teks bebas (dibacakan di speaker unit)
  // dan bicara langsung (tahan tombol). Audio mikrofon dikirim ke gateway audio vendor lewat WebSocket.
  const props = defineProps({ plate: { type: String, default: '' }, active: { type: Boolean, default: false } })
  const { t } = useI18n()
  const info = ref(null)
  const failed = ref(false)
  const text = ref('')
  const msg = ref({ text: '', type: 'success' })
  const talking = ref(false)
  const seconds = ref(0)
  let ws = null
  let rec = null
  let stream = null
  let timer = null
  let chunks = []
  let startedAt = 0

  function say (m, type = 'success') {
    msg.value = { text: m, type }
  }

  async function load () {
    info.value = null
    failed.value = false
    msg.value = { text: '', type: 'success' }
    try {
      info.value = (await logisticsApi.intercomInfo(props.plate)).data.data
    } catch {
      failed.value = true
    }
  }

  async function sendVoice (m) {
    if (!m || m.trim().length < 3) {
      return
    }
    try {
      const r = (await logisticsApi.intercomVoice(props.plate, m.trim())).data.data.result
      say(r === 'demo' ? t('lg.intercom.sentDemo') : t('lg.intercom.sent'))
      text.value = ''
    } catch (error) {
      const r = error.response?.data?.data?.result
      say(r === 'unavailable' ? t('lg.intercom.unavailable') : (error.response?.data?.message ?? t('lg.intercom.failed')), 'error')
    }
  }

  async function startTalk () {
    if (talking.value || !info.value?.talk_available) {
      return
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } })
    } catch {
      say(t('lg.intercom.micDenied'), 'error')
      return
    }
    chunks = []
    startedAt = Date.now()
    seconds.value = 0
    talking.value = true
    timer = setInterval(() => {
      seconds.value = Math.round((Date.now() - startedAt) / 1000)
    }, 250)
    const live = info.value.talk
    if (live) {
      ws = new WebSocket(live.url)
      ws.binaryType = 'arraybuffer'
      ws.addEventListener('error', () => say(t('lg.intercom.wsFailed'), 'error'))
    }
    rec = new MediaRecorder(stream)
    rec.addEventListener('dataavailable', async e => {
      if (e.data.size === 0) {
        return
      }
      if (ws?.readyState === WebSocket.OPEN) {
        ws.send(await e.data.arrayBuffer())
      } else if (!live) {
        chunks.push(e.data)
      }
    })
    rec.start(250)
  }

  async function stopTalk () {
    if (!talking.value) {
      return
    }
    talking.value = false
    clearInterval(timer)
    rec?.stop()
    for (const tr of stream?.getTracks()) tr.stop()
    const demo = !info.value.talk
    const secs = Math.max(1, Math.round((Date.now() - startedAt) / 1000))
    ws?.close()
    ws = null
    try {
      await logisticsApi.intercomTalkLog(props.plate, secs, demo)
    } catch { /* pencatatan gagal tidak membatalkan sesi */ }
    if (demo) {
      // Mode demo: tidak ada gateway — putar balik suara Anda agar terbukti mikrofon bekerja.
      setTimeout(() => {
        if (chunks.length > 0) {
          new Audio(URL.createObjectURL(new Blob(chunks, { type: rec?.mimeType || 'audio/webm' }))).play().catch(() => {})
        }
      }, 200)
      say(t('lg.intercom.talkDemo', { s: secs }))
    } else {
      say(t('lg.intercom.talkSent', { s: secs }))
    }
  }

  watch(() => [props.active, props.plate], ([a]) => {
    if (a && props.plate) {
      load()
    } else {
      stopTalk()
    }
  }, { immediate: true })
  onBeforeUnmount(stopTalk)
</script>

<template>
  <div>
    <div class="d-flex align-center ga-2 mb-2">
      <v-icon icon="mdi-bullhorn-outline" />
      <span class="text-subtitle-2">{{ t('lg.intercom.title') }}</span>

      <v-chip
        v-if="info?.demo"
        color="warning"
        size="x-small"
        variant="flat"
      >{{ t('lg.live.demo') }}</v-chip>
    </div>

    <v-alert v-if="failed" density="compact" type="error" variant="tonal">{{ t('lg.intercom.failed') }}</v-alert>

    <v-alert
      v-else-if="info && !info.voice_available && !info.talk_available"
      density="compact"
      type="info"
      variant="tonal"
    >
      <div class="font-weight-bold">{{ t(`lg.intercom.reason.${info.reason ?? 'not_configured'}`) }}</div>
      <div class="text-body-2">{{ t(`lg.intercom.reasonHelp.${info.reason ?? 'not_configured'}`) }}</div>
    </v-alert>

    <template v-else-if="info">
      <div class="d-flex align-center ga-3 flex-wrap mb-3">
        <v-btn
          block
          class="ptt"
          :color="talking ? 'error' : 'primary'"
          :disabled="!info.talk_available"
          :prepend-icon="talking ? 'mdi-microphone' : 'mdi-microphone-outline'"
          size="large"
          variant="flat"
          @pointercancel="stopTalk"
          @pointerdown.prevent="startTalk"
          @pointerleave="stopTalk"
          @pointerup="stopTalk"
        >{{ talking ? t('lg.intercom.talking', { s: seconds }) : t('lg.intercom.hold') }}</v-btn>
      </div>

      <div v-if="info.voice_available">
        <div class="text-caption text-medium-emphasis mb-1">{{ t('lg.intercom.presets') }}</div>

        <div class="d-flex flex-wrap ga-2 mb-2">
          <v-chip
            v-for="p in info.presets"
            :key="p"
            prepend-icon="mdi-volume-high"
            size="small"
            @click="sendVoice(p)"
          >{{ p }}</v-chip>
        </div>

        <div class="d-flex ga-2">
          <v-text-field
            v-model="text"
            density="compact"
            hide-details
            :label="t('lg.intercom.custom')"
            maxlength="120"
            variant="outlined"
            @keyup.enter="sendVoice(text)"
          />

          <v-btn
            color="primary"
            :disabled="text.trim().length < 3"
            variant="tonal"
            @click="sendVoice(text)"
          >{{ t('lg.intercom.send') }}</v-btn>
        </div>
      </div>

      <v-alert
        v-if="msg.text"
        class="mt-2"
        density="compact"
        :type="msg.type"
        variant="tonal"
      >{{ msg.text }}</v-alert>

      <div class="text-caption text-medium-emphasis mt-2">{{ t('lg.intercom.logNote') }}</div>
    </template>
  </div>
</template>

<style scoped>
.ptt { user-select: none; touch-action: none; }
</style>
