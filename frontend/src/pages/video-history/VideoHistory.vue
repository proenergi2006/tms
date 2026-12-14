<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute } from 'vue-router'
  import { logisticsApi } from '@/api/logistics'

  // Riwayat video: rekaman yang tersimpan di kartu SD unit, diputar lewat halaman Trackvision McEasy.
  // Alamatnya dibuat server (token tidak disimpan di halaman ini) dan setiap pemakaian tercatat.
  const { t } = useI18n()
  const route = useRoute()
  const cameras = ref([])
  const plate = ref(null)
  const channel = ref(1)
  const start = ref('')
  const end = ref('')
  const url = ref(null)
  const webUrl = ref(null)
  const message = ref('')
  const loading = ref(false)

  const channels = Array.from({ length: 7 }, (_, i) => ({ title: `Channel ${i + 1}`, value: i + 1 }))
  const plates = computed(() => cameras.value.map(c => c.plate))
  const unit = computed(() => cameras.value.find(c => c.plate === plate.value))

  // datetime-local menghasilkan "YYYY-MM-DDTHH:mm" dalam waktu setempat.
  function local (date) {
    const p = n => String(n).padStart(2, '0')

    return `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}T${p(date.getHours())}:${p(date.getMinutes())}`
  }

  async function show () {
    if (!plate.value || !start.value || !end.value) return
    loading.value = true
    message.value = ''
    url.value = null
    try {
      const { data } = await logisticsApi.videoHistory({ plate: plate.value, channel: channel.value, start: `${start.value}:00`, end: `${end.value}:00` })
      url.value = data.data.url
      webUrl.value = data.data.web_url
      if (!url.value) {
        message.value = data.data.reason === 'no_device' ? t('videoHistory.noDevice') : t('videoHistory.noUrl')
      }
    } catch (error) {
      message.value = error.response?.data?.message ?? error.response?.data?.errors?.end?.[0] ?? t('videoHistory.loadFailed')
    } finally {
      loading.value = false
    }
  }

  onMounted(async () => {
    try {
      cameras.value = (await logisticsApi.cameras()).data.data
    } catch {
      cameras.value = []
    }
    // Dari alert: ?plate=..&at=ISO → rentang 1 menit sebelum sampai 2 menit sesudah kejadian.
    const at = route.query.at ? new Date(String(route.query.at)) : null
    if (route.query.plate) plate.value = String(route.query.plate)
    if (at && !Number.isNaN(at.getTime())) {
      start.value = local(new Date(at.getTime() - 60_000))
      end.value = local(new Date(at.getTime() + 120_000))
      if (plate.value) await show()
    } else {
      const now = new Date()
      end.value = local(now)
      start.value = local(new Date(now.getTime() - 3_600_000))
    }
  })
</script>

<template>
  <div>
    <h2 class="text-h5 mb-1">{{ t('videoHistory.title') }}</h2>
    <p class="text-medium-emphasis mb-4">{{ t('videoHistory.subtitle') }}</p>

    <v-card class="pa-4 mb-4">
      <v-row dense>
        <v-col cols="12" md="3">
          <v-autocomplete
            v-model="plate"
            hide-details
            :items="plates"
            :label="t('videoHistory.unit')"
          />
        </v-col>

        <v-col cols="6" md="2">
          <v-select
            v-model="channel"
            hide-details
            :items="channels"
            :label="t('videoHistory.channel')"
          />
        </v-col>

        <v-col cols="6" md="2">
          <v-text-field
            v-model="start"
            hide-details
            :label="t('videoHistory.start')"
            type="datetime-local"
          />
        </v-col>

        <v-col cols="6" md="2">
          <v-text-field
            v-model="end"
            hide-details
            :label="t('videoHistory.end')"
            type="datetime-local"
          />
        </v-col>

        <v-col cols="6" md="3">
          <v-btn
            block
            color="primary"
            :disabled="!plate || !start || !end"
            :loading="loading"
            prepend-icon="mdi-play"
            @click="show"
          >{{ t('videoHistory.show') }}</v-btn>
        </v-col>
      </v-row>

      <v-alert
        v-if="unit && !unit.online"
        class="mt-3"
        density="compact"
        type="warning"
        variant="tonal"
      >{{ t('videoHistory.offline') }}</v-alert>
    </v-card>

    <v-alert
      v-if="message"
      type="warning"
      variant="tonal"
    >{{ message }}</v-alert>

    <v-alert
      v-if="webUrl"
      class="mt-3"
      density="compact"
      type="info"
      variant="tonal"
    >
      {{ t('videoHistory.mceasyHint') }}
      <b>{{ plate }}</b>, {{ t('videoHistory.channel').toLowerCase() }} <b>{{ channel }}</b>, {{ t('videoHistory.time') }} <b>{{ start.replace('T', ' ') }}</b> {{ t('videoHistory.until') }} <b>{{ end.replace('T', ' ') }}</b>
      .
      <div class="mt-2">
        <v-btn
          color="primary"
          :href="webUrl"
          prepend-icon="mdi-open-in-new"
          rel="noopener"
          target="_blank"
        >{{ t('videoHistory.open') }}</v-btn>
      </div>
    </v-alert>

    <iframe
      v-if="url"
      allow="autoplay; fullscreen"
      class="vh-frame"
      :src="url"
      :title="t('videoHistory.frameTitle')"
    />
  </div>
</template>

<style scoped>
.vh-frame { width: 100%; height: 70vh; border: 0; border-radius: 10px; background: #000; display: block; }
</style>
