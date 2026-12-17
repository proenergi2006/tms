<script setup>
  import axios from 'axios'
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute } from 'vue-router'
  import ShareCameraDialog from '@/components/ShareCameraDialog.vue'
  import UnitMap from '@/components/UnitMap.vue'
  import { PHASE_COLOR, SEVERITY_COLOR } from '@/utils/charts'

  // Control Tower untuk management lewat tautan berbagi: lihat-saja, tanpa login, tanpa kamera.
  // Memakai axios polos (bukan instance aplikasi) supaya tidak ikut logika login/401.
  const { t, locale } = useI18n()
  const route = useRoute()
  const token = route.params.token
  const base = import.meta.env.VITE_API_BASE_URL
  const http = axios.create({ baseURL: `${base}/public/share/${token}`, headers: { Accept: 'application/json' } })
  const KEY = `share-session-${token}`

  const stage = ref('loading') // loading | pin | data | expired
  const pin = ref('')
  const error = ref('')
  const busy = ref(false)
  const data = ref(null)
  let timer = null
  const mapSource = ref('mceasy')
  const cam = ref({ show: false, plate: '' })
  const camPlate = ref(null)
  const camFetcher = async plate => (await http.get('/camera', { params: { plate }, headers: { 'X-Share-Session': localStorage.getItem(KEY) } })).data.data
  function openCamera () {
    if (camPlate.value) cam.value = { show: true, plate: camPlate.value }
  }

  const fmt = iso => (iso ? new Date(iso).toLocaleString(locale.value === 'en' ? 'en-US' : 'id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '-')
  const phases = computed(() => Object.entries(PHASE_COLOR).map(([key, color]) => ({ key, color, value: data.value?.kpis.phase[key] ?? 0 })))
  const sevs = computed(() => ['critical', 'high', 'medium', 'low'].map(s => ({ key: s, value: data.value?.kpis.open_by_severity?.[s] ?? 0 })))

  async function load () {
    const session = localStorage.getItem(KEY)
    if (!session) {
      stage.value = 'pin'

      return
    }
    try {
      data.value = (await http.get('/data', { headers: { 'X-Share-Session': session } })).data.data
      stage.value = 'data'
      error.value = ''
      clearInterval(timer)
      timer = setInterval(load, 30_000)
    } catch (error_) {
      clearInterval(timer)
      const status = error_.response?.status
      if (status === 401) {
        localStorage.removeItem(KEY)
        stage.value = 'pin'
        error.value = t('share.sessionEnded')
      } else {
        stage.value = status === 404 || status === 410 ? 'expired' : (data.value ? 'data' : 'pin')
        if (stage.value === 'data') timer = setInterval(load, 30_000)
      }
    }
  }

  async function unlock () {
    busy.value = true
    error.value = ''
    try {
      const r = await http.post('/unlock', { pin: pin.value })
      localStorage.setItem(KEY, r.data.data.session)
      pin.value = ''
      await load()
    } catch (error_) {
      const status = error_.response?.status
      if (status === 410 || status === 404) {
        stage.value = 'expired'
      } else {
        error.value = error_.response?.data?.message ?? t('share.failed')
      }
    } finally {
      busy.value = false
    }
  }

  onMounted(load)
  onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="sh-page">
    <v-container v-if="stage === 'loading'" class="d-flex justify-center pa-10"><v-progress-circular indeterminate /></v-container>

    <v-container v-else-if="stage === 'expired'" class="sh-narrow">
      <v-card class="pa-6 text-center">
        <v-icon color="warning" icon="mdi-link-off" size="48" />
        <div class="text-h6 mt-2">{{ t('share.expiredTitle') }}</div>
        <div class="text-body-2 text-medium-emphasis mt-1">{{ t('share.expiredText') }}</div>
      </v-card>
    </v-container>

    <v-container v-else-if="stage === 'pin'" class="sh-narrow">
      <v-card class="pa-6">
        <div class="text-center mb-4">
          <v-icon color="primary" icon="mdi-radar" size="44" />
          <div class="text-h6 mt-1">{{ t('share.title') }}</div>
          <div class="text-body-2 text-medium-emphasis">{{ t('share.pinHint') }}</div>
        </div>

        <v-text-field
          v-model="pin"
          autofocus
          :error-messages="error"
          inputmode="numeric"
          :label="t('share.pin')"
          maxlength="6"
          type="password"
          @keyup.enter="unlock"
        />

        <v-btn
          block
          color="primary"
          :disabled="pin.length !== 6"
          :loading="busy"
          @click="unlock"
        >{{ t('share.open') }}</v-btn>
      </v-card>
    </v-container>

    <v-container v-else-if="data" fluid>
      <v-sheet class="sh-hero pa-4 mb-4 text-white" rounded="lg">
        <div class="d-flex align-center flex-wrap ga-3">
          <v-icon icon="mdi-radar" size="34" />

          <div class="flex-grow-1">
            <div class="text-h6 font-weight-bold">{{ t('share.title') }} · {{ data.label }}</div>
            <div class="text-caption" style="opacity: 0.9">{{ data.scope || t('share.allBranches') }} · {{ t('share.updated') }} {{ fmt(data.generated_at) }} · {{ t('share.validUntil') }} {{ fmt(data.expires_at) }}</div>
          </div>

          <v-chip color="white" prepend-icon="mdi-eye-outline" variant="flat">{{ t('share.readonly') }}</v-chip>
        </div>
      </v-sheet>

      <v-row class="mb-2" dense>
        <v-col cols="6" md><v-sheet class="sh-kpi pa-3" rounded="lg"><div class="text-h5 font-weight-bold">{{ data.kpis.operating_units }}</div><div class="text-caption">{{ t('share.units') }}</div></v-sheet></v-col>

        <v-col v-for="p in phases" :key="p.key" cols="6" md>
          <v-sheet class="sh-kpi pa-3" rounded="lg" :style="{ borderLeftColor: p.color }"><div class="text-h5 font-weight-bold">{{ p.value }}</div><div class="text-caption">{{ t(`lg.mon.phase.${p.key}`) }}</div></v-sheet>
        </v-col>
      </v-row>

      <v-row>
        <v-col cols="12" lg="8">
          <v-card class="pa-2">
            <div class="d-flex align-center flex-wrap ga-2 mb-2">
              <v-btn-toggle
                v-if="data.mceasy_map_url"
                v-model="mapSource"
                density="compact"
                mandatory
                variant="outlined"
              >
                <v-btn size="small" value="mceasy">{{ t('share.mapMceasy') }}</v-btn>
                <v-btn size="small" value="tms">{{ t('share.mapTms') }}</v-btn>
              </v-btn-toggle>

              <v-spacer />

              <template v-if="data.allow_camera">
                <v-autocomplete
                  v-model="camPlate"
                  density="compact"
                  hide-details
                  :items="data.units.map(u => u.plate)"
                  :label="t('share.camUnit')"
                  max-width="220"
                />

                <v-btn color="error" :disabled="!camPlate" prepend-icon="mdi-video-outline" @click="openCamera">{{ t('share.camWatch') }}</v-btn>
              </template>
            </div>

            <iframe v-if="data.mceasy_map_url && mapSource === 'mceasy'" class="sh-mceasy" :src="data.mceasy_map_url" title="McEasy" />

            <UnitMap
              v-else
              :alerts="data.alerts"
              :fetch-mceasy="false"
              :geofences="data.geofences"
              height="62vh"
              :mceasy-fences="data.mceasy_geofences"
              :units="data.units"
            />

            <div class="text-caption text-medium-emphasis pa-2">{{ data.allow_camera ? t('share.driverNoteCam') : t('share.driverNote') }}</div>
          </v-card>
        </v-col>

        <v-col cols="12" lg="4">
          <v-card class="pa-3">
            <div class="d-flex align-center mb-2">
              <div class="text-subtitle-1 flex-grow-1">{{ t('share.openAlerts') }} ({{ data.kpis.open_alerts }})</div>

              <v-chip
                v-for="s in sevs"
                :key="s.key"
                class="ml-1"
                :color="SEVERITY_COLOR[s.key]"
                size="x-small"
                variant="flat"
              >{{ s.value }}</v-chip>
            </div>

            <div v-if="data.alerts.length === 0" class="text-success d-flex align-center ga-2 pa-3"><v-icon icon="mdi-check-circle-outline" />{{ t('lg.mon.noAlerts') }}</div>

            <div class="sh-alerts">
              <div v-for="a in data.alerts" :key="a.id" class="sh-alert" :class="`sh-alert--${a.severity}`">
                <div class="font-weight-medium">{{ a.title }}</div>
                <div class="text-caption text-medium-emphasis">{{ [a.plate, fmt(a.occurred_at)].filter(Boolean).join(' · ') }}</div>
              </div>
            </div>
          </v-card>
        </v-col>
      </v-row>
    </v-container>

    <ShareCameraDialog v-model="cam.show" :fetcher="camFetcher" :plate="cam.plate" />
  </div>
</template>

<style scoped>
.sh-page { min-height: 100vh; background: rgb(var(--v-theme-background)); }
.sh-narrow { max-width: 420px; padding-top: 12vh; }
.sh-hero { background: linear-gradient(120deg, #1a237e 0%, #3949ab 55%, #00897b 100%); }
.sh-kpi { border-left: 4px solid #3949ab; background: rgba(var(--v-theme-on-surface), 0.04); }
.sh-mceasy { width: 100%; height: 62vh; border: 0; border-radius: 8px; }
.sh-alerts { max-height: 62vh; overflow: auto; }
.sh-alert { border-left: 4px solid #9e9e9e; padding: 6px 10px; margin-bottom: 6px; background: rgba(var(--v-theme-on-surface), 0.03); border-radius: 6px; }
.sh-alert--critical { border-left-color: #d32f2f; }
.sh-alert--high { border-left-color: #fb8c00; }
.sh-alert--medium { border-left-color: #1e88e5; }
</style>
