<script setup>
  import L from 'leaflet'
  import { computed, nextTick, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute } from 'vue-router'
  import { logisticsApi } from '@/api/logistics'
  import NotifyTab from '@/components/NotifyTab.vue'
  import RoutesTab from '@/components/RoutesTab.vue'
  import ShareTab from '@/components/ShareTab.vue'
  import { useAuthStore } from '@/stores/auth'
  import { formatDateTime } from '@/utils/format'
  import 'leaflet/dist/leaflet.css'

  // Pengaturan Monitoring: geofence, shift & penugasan, profil customer, target/ambang, status perangkat, panduan integrasi.
  const { t } = useI18n()
  const auth = useAuthStore()
  const canManage = computed(() => auth.hasPermission('monitoring.manage'))
  const route = useRoute()
  const tab = ref(['geofence', 'routes', 'shift', 'customer', 'targets', 'notify', 'devices', 'share', 'integration'].includes(route.query.tab) ? route.query.tab : 'geofence')
  const snack = ref({ show: false, text: '' })
  function toast (text) {
    snack.value = { show: true, text }
  }

  // ── Geofence ──
  const geofences = ref([])
  const gDlg = ref(false)
  const gForm = ref({})
  const gTypes = ['pool', 'depot', 'terminal', 'customer', 'site', 'rest_area']
  const pickMapEl = ref(null)
  let pickMap = null
  let pickMarker = null
  let pickCircle = null

  async function loadGeofences () {
    geofences.value = (await logisticsApi.geofences()).data.data
  }
  function editGeofence (g) {
    gForm.value = g ? { ...g } : { name: '', type: 'customer', latitude: -2.5, longitude: 118, radius_m: 300, active: true }
    gDlg.value = true
    nextTick(() => setTimeout(initPick, 150))
  }
  function initPick () {
    if (!pickMapEl.value) return
    pickMap?.remove()
    const { latitude, longitude } = gForm.value
    // eslint-disable-next-line unicorn/no-array-callback-reference, unicorn/no-array-method-this-argument -- L.map() adalah factory Leaflet.
    pickMap = L.map(pickMapEl.value, { center: [latitude, longitude], zoom: gForm.value.id ? 14 : 5 })
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap', maxZoom: 19 }).addTo(pickMap)
    pickMarker = L.marker([latitude, longitude]).addTo(pickMap)
    pickCircle = L.circle([latitude, longitude], { radius: gForm.value.radius_m }).addTo(pickMap)
    pickMap.on('click', e => {
      gForm.value.latitude = Number(e.latlng.lat.toFixed(6))
      gForm.value.longitude = Number(e.latlng.lng.toFixed(6))
    })
  }
  watch(() => [gForm.value.latitude, gForm.value.longitude, gForm.value.radius_m], () => {
    if (pickMarker) {
      pickMarker.setLatLng([gForm.value.latitude, gForm.value.longitude])
      pickCircle.setLatLng([gForm.value.latitude, gForm.value.longitude]).setRadius(Number(gForm.value.radius_m) || 100)
    }
  })
  async function saveGeofence () {
    await logisticsApi.saveGeofence(gForm.value, gForm.value.id)
    gDlg.value = false
    toast(t('lg.set.saved'))
    await loadGeofences()
  }
  async function removeGeofence (g) {
    if (globalThis.confirm(t('lg.set.confirmDelete', { n: g.name }))) {
      await logisticsApi.deleteGeofence(g.id)
      await loadGeofences()
    }
  }

  // ── Shift ──
  const shiftData = ref({ shifts: [], assignments: [], users: [] })
  const sForm = ref({ name: '', start_time: '06:00', end_time: '14:00' })
  const assignForm = ref({ shift_id: null, user_id: null })
  async function loadShifts () {
    shiftData.value = (await logisticsApi.shifts()).data.data
  }
  async function addShift () {
    await logisticsApi.addShift(sForm.value)
    sForm.value = { name: '', start_time: '06:00', end_time: '14:00' }
    await loadShifts()
  }
  async function assign () {
    await logisticsApi.assign({ ...assignForm.value, date: new Date().toISOString().slice(0, 10) })
    await loadShifts()
  }

  // ── Customer ──
  const customers = ref([])
  const segments = ['tambang', 'industri', 'perkebunan', 'marine', 'lainnya']
  async function loadCustomers () {
    customers.value = (await logisticsApi.customers()).data.data
  }
  async function saveCustomer (c) {
    await logisticsApi.saveCustomer(c)
    toast(t('lg.set.saved'))
  }

  // ── Target & ambang ──
  const settings = ref(null)
  const fuelTypes = ref([])
  async function loadSettings () {
    settings.value = (await logisticsApi.settings()).data.data
    // PHP mengirim array kosong sebagai [] — ubah jadi objek supaya bisa diisi per jenis.
    const byType = settings.value.mceasy_fuel_kml_by_type
    settings.value.mceasy_fuel_kml_by_type = Array.isArray(byType) ? {} : { ...byType }
    try {
      const to = new Date().toISOString().slice(0, 10)
      const from = new Date(Date.now() - 6 * 86_400_000).toISOString().slice(0, 10)
      fuelTypes.value = (await logisticsApi.mceasyFuel({ from, to })).data.data.filters?.types ?? []
    } catch {
      fuelTypes.value = []
    }
  }
  async function saveSettings () {
    const { targets, alert_sla_minutes, thresholds, fuel_baseline_kml, markers } = settings.value
    const mceasy_fuel_kml_by_type = Object.fromEntries(Object.entries(settings.value.mceasy_fuel_kml_by_type ?? {}).filter(([, v]) => v !== '' && v !== null && Number(v) > 0))
    await logisticsApi.saveSettings({ targets, alert_sla_minutes, thresholds, fuel_baseline_kml, markers, mceasy_fuel_kml_by_type })
    toast(t('lg.set.saved'))
  }
  function addMarker () {
    settings.value.markers.push({ date: new Date().toISOString().slice(0, 10), label: '' })
  }

  // ── Perangkat ──
  const devices = ref([])
  async function loadDevices () {
    devices.value = (await logisticsApi.devices()).data.data
  }

  onMounted(() => {
    loadGeofences()
    loadShifts()
    loadCustomers()
    loadSettings()
    loadDevices()
  })

  const webhookUrl = `${globalThis.location?.origin ?? ''}/api/v1/telematics/webhook/{vendor}`
  const sample = `{
  "items": [
    { "kind": "event", "id": "evt-1001", "device_id": "D-1", "plate": "KT 1234 AB", "driver_id": 691,
      "code": "DMS_FATIGUE_L2", "time": "2026-11-04T03:10:00Z", "lat": -0.502, "lng": 117.153,
      "speed": 64, "video_url": "https://vendor/clip/1001.mp4" },
    { "kind": "position", "id": "pos-1", "plate": "KT 1234 AB", "time": "2026-11-04T03:10:05Z",
      "lat": -0.502, "lng": 117.153, "speed": 63, "heading": 90, "ignition": true },
    { "kind": "fuel", "id": "fuel-1", "plate": "KT 1234 AB", "time": "2026-11-04T03:10:05Z",
      "level_liters": 182.5, "rpm": 1450, "odometer_km": 123456.7, "engine_hours": 4321.5 },
    { "kind": "trip", "id": "trip-1", "plate": "KT 1234 AB", "start": "...", "end": "...",
      "distance_km": 214.3, "fuel_liters": 88.1, "idle_minutes": 42, "max_speed": 78 },
    { "kind": "session", "id": "ses-1", "plate": "KT 1234 AB", "driver_id": 691, "action": "login", "time": "...", "source": "rfid" },
    { "kind": "health", "id": "h-1", "device_id": "D-1", "plate": "KT 1234 AB", "time": "...", "camera_status": "ok" }
  ]
}`
  const codes = ['DMS_FATIGUE_L1', 'DMS_FATIGUE_L2', 'DMS_YAWN', 'DMS_PHONE', 'DMS_SMOKING', 'DMS_SEATBELT', 'DMS_DISTRACTION', 'CAMERA_BLOCKED', 'ADAS_FORWARD_COLLISION', 'ADAS_LANE_DEPARTURE', 'ADAS_HEADWAY', 'HARSH_BRAKING', 'HARSH_ACCELERATION', 'HARSH_CORNERING', 'OVERSPEED', 'IDLE_LONG', 'MANHOLE_OPEN', 'BOTTOM_LOADING', 'SOS']
</script>

<template>
  <div>
    <v-btn class="mb-2" prepend-icon="mdi-arrow-left" to="/dashboards" variant="text">{{ t('lg.title') }}</v-btn>
    <h1 class="text-h5 mb-3">{{ t('lg.set.title') }}</h1>

    <v-tabs v-model="tab" class="mb-3" color="primary">
      <v-tab value="geofence">{{ t('lg.set.geofence') }}</v-tab>
      <v-tab value="routes">{{ t('lg.route.tab') }}</v-tab>
      <v-tab value="shift">{{ t('lg.set.shift') }}</v-tab>
      <v-tab value="customer">{{ t('lg.set.customer') }}</v-tab>
      <v-tab value="targets">{{ t('lg.set.targets') }}</v-tab>
      <v-tab value="notify">{{ t('lg.notify.tab') }}</v-tab>
      <v-tab value="devices">{{ t('lg.set.devices') }}</v-tab>
      <v-tab value="share">{{ t('share.tab') }}</v-tab>
      <v-tab value="integration">{{ t('lg.set.integration') }}</v-tab>
    </v-tabs>

    <RoutesTab v-if="tab === 'routes'" :can-manage="canManage" />
    <NotifyTab v-if="tab === 'notify'" :can-manage="canManage" />
    <ShareTab v-if="tab === 'share'" :can-manage="canManage" />

    <!-- Geofence -->
    <v-card v-if="tab === 'geofence'">
      <div class="d-flex align-center pa-4 pb-0">
        <div class="text-body-2 text-medium-emphasis">{{ t('lg.set.geofenceHint') }}</div>
        <v-spacer />

        <v-btn
          v-if="canManage"
          color="primary"
          prepend-icon="mdi-plus"
          variant="tonal"
          @click="editGeofence(null)"
        >{{ t('lg.set.addGeofence') }}</v-btn>
      </div>

      <v-table density="compact">
        <thead><tr><th>{{ t('lg.set.name') }}</th><th>{{ t('driverScoring.col.type') }}</th><th>Lat, Lng</th><th class="text-end">{{ t('lg.set.radius') }}</th><th>{{ t('driverScoring.col.status') }}</th><th v-if="canManage" /></tr></thead>

        <tbody>
          <tr v-for="g in geofences" :key="g.id">
            <td>{{ g.name }}</td><td>{{ t(`lg.set.gtype.${g.type}`) }}</td><td>{{ Number(g.latitude).toFixed(5) }}, {{ Number(g.longitude).toFixed(5) }}</td><td class="text-end">{{ g.radius_m }} m</td>
            <td><v-chip :color="g.active ? 'success' : 'default'" size="x-small" variant="tonal">{{ g.active ? t('lg.set.active') : t('lg.set.inactive') }}</v-chip></td>

            <td v-if="canManage" class="text-end"><v-btn icon="mdi-pencil-outline" size="small" variant="text" @click="editGeofence(g)" />

              <v-btn
                color="error"
                icon="mdi-delete-outline"
                size="small"
                variant="text"
                @click="removeGeofence(g)"
              /></td>
          </tr>

          <tr v-if="geofences.length === 0"><td class="text-medium-emphasis" colspan="6">{{ t('lg.set.noGeofence') }}</td></tr>
        </tbody>
      </v-table>
    </v-card>

    <!-- Shift -->
    <v-row v-else-if="tab === 'shift'">
      <v-col cols="12" md="6">
        <v-card class="pa-4">
          <div class="text-subtitle-1 mb-2">{{ t('lg.set.shiftList') }}</div>

          <div v-for="s in shiftData.shifts" :key="s.id" class="d-flex align-center py-1">
            <strong class="mr-2">{{ s.name }}</strong>{{ s.start_time.slice(0, 5) }}–{{ s.end_time.slice(0, 5) }}<v-spacer />

            <v-btn
              v-if="canManage"
              color="error"
              icon="mdi-delete-outline"
              size="small"
              variant="text"
              @click="logisticsApi.deleteShift(s.id).then(loadShifts)"
            />
          </div>

          <div v-if="canManage" class="d-flex ga-2 mt-3">
            <v-text-field v-model="sForm.name" density="compact" hide-details :label="t('lg.set.name')" />
            <v-text-field v-model="sForm.start_time" density="compact" hide-details type="time" />
            <v-text-field v-model="sForm.end_time" density="compact" hide-details type="time" />
            <v-btn color="primary" icon="mdi-plus" variant="tonal" @click="addShift" />
          </div>
        </v-card>
      </v-col>

      <v-col cols="12" md="6">
        <v-card class="pa-4">
          <div class="text-subtitle-1 mb-2">{{ t('lg.set.todayAssign') }}</div>

          <v-chip
            v-for="a in shiftData.assignments"
            :key="a.id"
            class="mr-1 mb-1"
            :closable="canManage"
            @click:close="logisticsApi.unassign(a.id).then(loadShifts)"
          >
            {{ shiftData.shifts.find(s => s.id === a.shift_id)?.name }}: {{ a.user?.name }}
          </v-chip>

          <div v-if="canManage" class="d-flex ga-2 mt-3">
            <v-select
              v-model="assignForm.shift_id"
              density="compact"
              hide-details
              item-title="name"
              item-value="id"
              :items="shiftData.shifts"
              label="Shift"
            />

            <v-select
              v-model="assignForm.user_id"
              density="compact"
              hide-details
              item-title="name"
              item-value="id"
              :items="shiftData.users"
              :label="t('lg.set.operator')"
            />

            <v-btn
              color="primary"
              :disabled="!assignForm.shift_id || !assignForm.user_id"
              icon="mdi-plus"
              variant="tonal"
              @click="assign"
            />
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Customer -->
    <v-card v-else-if="tab === 'customer'">
      <div class="text-body-2 text-medium-emphasis pa-4 pb-0">{{ t('lg.set.customerHint') }}</div>

      <v-table density="compact">
        <thead><tr><th>{{ t('driverScoring.col.customer') }}</th><th style="width: 200px">{{ t('lg.cust.segment') }}</th><th style="width: 130px">{{ t('lg.set.windowStart') }}</th><th style="width: 130px">{{ t('lg.set.windowEnd') }}</th><th v-if="canManage" /></tr></thead>

        <tbody>
          <tr v-for="c in customers" :key="c.customer_name">
            <td>{{ c.customer_name }}</td>

            <td><v-select
              v-model="c.segment"
              clearable
              density="compact"
              :disabled="!canManage"
              hide-details
              :items="segments.map(x => ({ value: x, title: t(`lg.cust.seg.${x}`) }))"
            /></td>

            <td><v-text-field
              v-model="c.window_start"
              density="compact"
              :disabled="!canManage"
              hide-details
              type="time"
            /></td>

            <td><v-text-field
              v-model="c.window_end"
              density="compact"
              :disabled="!canManage"
              hide-details
              type="time"
            /></td>

            <td v-if="canManage" class="text-end"><v-btn size="small" variant="tonal" @click="saveCustomer(c)">{{ t('driverScoring.review.save') }}</v-btn></td>
          </tr>

          <tr v-if="customers.length === 0"><td class="text-medium-emphasis" colspan="5">{{ t('driverScoring.noData') }}</td></tr>
        </tbody>
      </v-table>
    </v-card>

    <!-- Target & ambang -->
    <v-row v-else-if="tab === 'targets' && settings">
      <v-col cols="12" md="4">
        <v-card class="pa-4">
          <div class="text-subtitle-1 mb-2">{{ t('lg.set.targetsTitle') }}</div>

          <v-text-field
            v-for="(v, key) in settings.targets"
            :key="key"
            v-model.number="settings.targets[key]"
            density="compact"
            :disabled="!canManage"
            :label="t(`lg.set.t.${key}`)"
            type="number"
          />
        </v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card class="pa-4 mb-4">
          <div class="text-subtitle-1 mb-2">{{ t('lg.set.slaTitle') }}</div>

          <v-text-field
            v-for="(v, key) in settings.alert_sla_minutes"
            :key="key"
            v-model.number="settings.alert_sla_minutes[key]"
            density="compact"
            :disabled="!canManage"
            :label="t(`lg.mon.sev.${key}`)"
            suffix="menit"
            type="number"
          />
        </v-card>

        <v-card class="pa-4">
          <div class="text-subtitle-1 mb-2">{{ t('lg.set.thresholdsTitle') }}</div>

          <v-text-field
            v-for="(v, key) in settings.thresholds"
            :key="key"
            v-model.number="settings.thresholds[key]"
            density="compact"
            :disabled="!canManage"
            :label="t(`lg.set.th.${key}`)"
            type="number"
          />
        </v-card>
      </v-col>

      <v-col cols="12" md="4">
        <v-card class="pa-4 mb-4">
          <div class="text-subtitle-1 mb-1">{{ t('lg.set.baselineTitle') }}</div>
          <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.set.baselineHint') }}</div>

          <v-text-field
            v-for="(v, key) in settings.fuel_baseline_kml"
            :key="key"
            v-model.number="settings.fuel_baseline_kml[key]"
            density="compact"
            :disabled="!canManage"
            :label="key === 'default' ? t('lg.set.other') : `${key} KL`"
            step="0.1"
            suffix="km/L"
            type="number"
          />
        </v-card>

        <v-card class="pa-4 mb-4">
          <div class="text-subtitle-1 mb-1">{{ t('lg.set.fuelTypeTitle') }}</div>
          <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.set.fuelTypeHint') }}</div>
          <div v-if="fuelTypes.length === 0" class="text-caption text-medium-emphasis">{{ t('lg.set.fuelTypeNone') }}</div>

          <v-text-field
            v-for="ft in fuelTypes"
            :key="ft"
            v-model.number="settings.mceasy_fuel_kml_by_type[ft]"
            density="compact"
            :disabled="!canManage"
            :label="ft"
            :placeholder="t('lg.set.fuelTypeDefault')"
            step="0.1"
            suffix="km/L"
            type="number"
          />
        </v-card>

        <v-card class="pa-4">
          <div class="text-subtitle-1 mb-1">{{ t('lg.set.markersTitle') }}</div>
          <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.set.markersHint') }}</div>

          <div v-for="(m, i) in settings.markers" :key="i" class="d-flex ga-2 mb-1">
            <v-text-field
              v-model="m.date"
              density="compact"
              :disabled="!canManage"
              hide-details
              type="date"
            />

            <v-text-field v-model="m.label" density="compact" :disabled="!canManage" hide-details />

            <v-btn
              v-if="canManage"
              icon="mdi-close"
              size="small"
              variant="text"
              @click="settings.markers.splice(i, 1)"
            />
          </div>

          <v-btn v-if="canManage" size="small" variant="tonal" @click="addMarker">{{ t('lg.set.addMarker') }}</v-btn>
        </v-card>
      </v-col>

      <v-col v-if="canManage" cols="12"><v-btn color="primary" variant="flat" @click="saveSettings">{{ t('driverScoring.review.save') }}</v-btn></v-col>
    </v-row>

    <!-- Perangkat -->
    <v-card v-else-if="tab === 'devices'">
      <v-table density="compact">
        <thead><tr><th>{{ t('driverScoring.col.plate') }}</th><th>Device</th><th>Vendor</th><th>{{ t('lg.set.lastSeen') }}</th><th>{{ t('lg.set.camera') }}</th><th>{{ t('driverScoring.col.status') }}</th></tr></thead>

        <tbody>
          <tr v-for="d in devices" :key="d.id">
            <td>{{ d.plate }}</td><td>{{ d.device_id }}</td><td>{{ d.vendor }}</td><td>{{ formatDateTime(d.last_seen_at) }}</td>
            <td><v-chip :color="d.camera_status === 'ok' ? 'success' : 'error'" size="x-small" variant="tonal">{{ d.camera_status }}</v-chip></td>
            <td><v-chip :color="d.online ? 'success' : 'warning'" size="x-small" variant="tonal">{{ d.online ? 'online' : 'offline' }}</v-chip></td>
          </tr>

          <tr v-if="devices.length === 0"><td class="text-medium-emphasis" colspan="6">{{ t('lg.set.noDevices') }}</td></tr>
        </tbody>
      </v-table>
    </v-card>

    <!-- Integrasi -->
    <v-card v-else-if="tab === 'integration'" class="pa-4">
      <div class="text-subtitle-1 mb-2">{{ t('lg.set.integTitle') }}</div>
      <div class="text-body-2 mb-3">{{ t('lg.set.integText') }}</div>
      <div class="text-caption text-medium-emphasis">Webhook</div>

      <pre class="code mb-3">POST {{ webhookUrl }}
X-Signature: sha256=HMAC_SHA256(secret, X-Timestamp + "." + rawBody)
X-Timestamp: &lt;unix seconds&gt;</pre>

      <div class="text-caption text-medium-emphasis">{{ t('lg.set.payload') }}</div>
      <pre class="code mb-3">{{ sample }}</pre>
      <div class="text-caption text-medium-emphasis mb-1">{{ t('lg.set.codes') }}</div>

      <v-chip
        v-for="c in codes"
        :key="c"
        class="mr-1 mb-1"
        label
        size="x-small"
      >{{ c }}</v-chip>

      <v-alert class="mt-3" density="compact" type="info" variant="tonal">{{ t('lg.set.integFooter') }}</v-alert>
    </v-card>

    <v-dialog v-model="gDlg" max-width="640">
      <v-card>
        <v-card-title>{{ gForm.id ? t('lg.set.editGeofence') : t('lg.set.addGeofence') }}</v-card-title>

        <v-card-text>
          <v-row dense>
            <v-col cols="12" md="7"><v-text-field v-model="gForm.name" :label="t('lg.set.name')" /></v-col>
            <v-col cols="12" md="5"><v-select v-model="gForm.type" :items="gTypes.map(x => ({ value: x, title: t(`lg.set.gtype.${x}`) }))" :label="t('driverScoring.col.type')" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="gForm.latitude" label="Lat" type="number" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="gForm.longitude" label="Lng" type="number" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="gForm.radius_m" :label="t('lg.set.radius')" suffix="m" type="number" /></v-col>
          </v-row>

          <div class="text-caption mb-1">{{ t('lg.set.pickHint') }}</div>
          <div ref="pickMapEl" class="pick-map" />
          <v-switch v-model="gForm.active" density="compact" hide-details :label="t('lg.set.active')" />
        </v-card-text>

        <v-card-actions><v-spacer /><v-btn @click="gDlg = false">{{ t('common.cancel') }}</v-btn><v-btn color="primary" variant="flat" @click="saveGeofence">{{ t('driverScoring.review.save') }}</v-btn></v-card-actions>
      </v-card>
    </v-dialog>

    <v-snackbar v-model="snack.show" timeout="3000">{{ snack.text }}</v-snackbar>
  </div>
</template>

<style scoped>
.code {
  background: rgba(var(--v-theme-on-surface), 0.06);
  border-radius: 6px;
  font-size: 12px;
  overflow-x: auto;
  padding: 10px 12px;
}

.pick-map {
  border-radius: 8px;
  height: 260px;
  width: 100%;
}
</style>
