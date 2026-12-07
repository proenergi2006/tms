<script setup>
  import { onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'

  // Master rute baku: jarak baku + toleransi (deviasi rute) dan baseline km/L per rute (BBM).
  const props = defineProps({ canManage: { type: Boolean, default: false } })
  const { t } = useI18n()
  const routes = ref([])
  const suggestions = ref([])
  const dlg = ref(false)
  const form = ref({})
  const error = ref('')

  async function load () {
    routes.value = (await logisticsApi.routes()).data.data
    if (props.canManage) {
      suggestions.value = (await logisticsApi.routeSuggestions()).data.data
    }
  }
  function edit (r) {
    error.value = ''
    form.value = r ? { ...r } : { origin: '', destination: '', std_km: null, tolerance_pct: 25, baseline_kml: null, active: true }
    dlg.value = true
  }
  function fromSuggestion (s) {
    error.value = ''
    form.value = { origin: s.origin, destination: s.destination, branch_id: s.branch_id, std_km: s.std_km, tolerance_pct: 25, baseline_kml: s.baseline_kml, active: true }
    dlg.value = true
  }
  async function save () {
    try {
      await logisticsApi.saveRoute(form.value, form.value.id)
      dlg.value = false
      await load()
    } catch (error_) {
      error.value = error_.response?.data?.message ?? t('lg.route.saveFailed')
    }
  }
  async function remove (r) {
    await logisticsApi.deleteRoute(r.id)
    await load()
  }
  onMounted(load)
</script>

<template>
  <v-card>
    <div class="d-flex align-center pa-4 pb-0">
      <div class="text-body-2 text-medium-emphasis">{{ t('lg.route.hint') }}</div>
      <v-spacer />

      <v-btn
        v-if="canManage"
        color="primary"
        prepend-icon="mdi-plus"
        variant="tonal"
        @click="edit(null)"
      >{{ t('lg.route.add') }}</v-btn>
    </div>

    <v-alert
      v-if="canManage && suggestions.length > 0"
      class="ma-4 mb-0"
      density="compact"
      type="info"
      variant="tonal"
    >
      <div class="font-weight-bold mb-1">{{ t('lg.route.suggest') }}</div>

      <div class="d-flex flex-wrap ga-2">
        <v-chip
          v-for="s in suggestions"
          :key="s.origin + s.destination"
          prepend-icon="mdi-plus"
          size="small"
          @click="fromSuggestion(s)"
        >{{ s.origin }} → {{ s.destination }} · {{ s.trips }} trip · {{ s.std_km }} km</v-chip>
      </div>
    </v-alert>

    <v-table density="compact">
      <thead>
        <tr>
          <th>{{ t('lg.route.route') }}</th>
          <th class="text-end">{{ t('lg.route.stdKm') }}</th>
          <th class="text-end">{{ t('lg.route.tolerance') }}</th>
          <th class="text-end">{{ t('lg.route.baseline') }}</th>
          <th class="text-end">{{ t('lg.route.trips') }}</th>
          <th v-if="canManage" />
        </tr>
      </thead>

      <tbody>
        <tr v-for="r in routes" :key="r.id" :class="{ 'text-disabled': !r.active }">
          <td>{{ r.name }}</td>
          <td class="text-end">{{ r.std_km }}</td>
          <td class="text-end">±{{ r.tolerance_pct }}%</td>
          <td class="text-end">{{ r.baseline_kml ?? '—' }}</td>
          <td class="text-end">{{ r.trips }}</td>

          <td v-if="canManage" class="text-end text-no-wrap">
            <v-btn
              density="comfortable"
              icon="mdi-pencil-outline"
              variant="text"
              @click="edit(r)"
            />

            <v-btn
              color="error"
              density="comfortable"
              icon="mdi-delete-outline"
              variant="text"
              @click="remove(r)"
            />
          </td>
        </tr>

        <tr v-if="routes.length === 0"><td class="text-medium-emphasis" colspan="6">{{ t('lg.route.empty') }}</td></tr>
      </tbody>
    </v-table>

    <v-dialog v-model="dlg" max-width="520">
      <v-card :title="form.id ? t('lg.route.edit') : t('lg.route.add')">
        <v-card-text>
          <v-text-field
            v-model="form.origin"
            density="compact"
            :label="t('lg.route.origin')"
            variant="outlined"
          />

          <v-text-field
            v-model="form.destination"
            density="compact"
            :label="t('lg.route.destination')"
            variant="outlined"
          />

          <div class="d-flex ga-2">
            <v-text-field
              v-model.number="form.std_km"
              density="compact"
              :label="t('lg.route.stdKm')"
              type="number"
              variant="outlined"
            />

            <v-text-field
              v-model.number="form.tolerance_pct"
              density="compact"
              :label="t('lg.route.tolerance') + ' (%)'"
              type="number"
              variant="outlined"
            />

            <v-text-field
              v-model.number="form.baseline_kml"
              density="compact"
              :label="t('lg.route.baseline')"
              type="number"
              variant="outlined"
            />
          </div>

          <v-switch
            v-model="form.active"
            density="compact"
            :label="t('lg.route.active')"
          />

          <v-alert v-if="error" density="compact" type="error" variant="tonal">{{ error }}</v-alert>
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn @click="dlg = false">{{ t('common.cancel') }}</v-btn>
          <v-btn color="primary" variant="flat" @click="save">{{ t('common.save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-card>
</template>
