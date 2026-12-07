<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { driverScoringApi } from '@/api/driverScoring'
  import { useAuthStore } from '@/stores/auth'
  import { CATEGORIES } from '@/utils/driverScoring'
  import { formatDateTime } from '@/utils/format'

  // Konfigurasi penilaian (FR-DRV-04): hanya Logistik Manager. Setiap simpan
  // membuat VERSI BARU yang berlaku mulai tanggal 1 bulan berikutnya (BR-10);
  // riwayat tersimpan.
  const emit = defineEmits(['saved'])
  const { t } = useI18n()
  const auth = useAuthStore()
  const canEdit = computed(() => auth.hasPermission('driver-score.configure'))

  const loading = ref(true)
  const info = ref(null)
  const form = ref(null)
  const note = ref('')
  const saving = ref(false)
  const errors = ref([])

  async function load () {
    loading.value = true
    try {
      const { data } = await driverScoringApi.config()
      info.value = data
      // Salinan dalam dari data mentah (bukan proxy reaktif) — form diedit tanpa mengubah `info`.
      form.value = structuredClone(data.upcoming?.settings ?? data.current.settings)
    } finally {
      loading.value = false
    }
  }
  onMounted(load)

  const weightTotal = computed(() => CATEGORIES.reduce((sum, c) => sum + Number(form.value?.weights?.[c] ?? 0), 0))
  const typeRows = computed(() => Object.entries(form.value?.types ?? {}).map(([key, cfg]) => ({ key, ...cfg })))

  async function save () {
    errors.value = []
    if (Math.abs(weightTotal.value - 100) > 0.001) {
      errors.value = [`${t('driverScoring.cfg.weightsTotal')}: ${weightTotal.value} ≠ 100`]

      return
    }
    saving.value = true
    try {
      const payload = { ...form.value, note: note.value || null }
      const { data } = await driverScoringApi.updateConfig(payload)
      note.value = ''
      emit('saved', t('driverScoring.cfg.saved', { date: data.effective_from }))
      await load()
    } catch (error) {
      const body = error.response?.data
      errors.value = body?.errors ? Object.values(body.errors).flat() : [body?.message ?? 'Error']
    } finally {
      saving.value = false
    }
  }
</script>

<template>
  <div>
    <v-progress-linear v-if="loading" indeterminate />

    <template v-else-if="form">
      <v-alert class="mb-3" density="compact" type="info" variant="tonal">
        <div v-if="info.current.is_default">{{ t('driverScoring.cfg.defaultCfg') }}</div>
        <div v-else>{{ t('driverScoring.cfg.effective') }} {{ info.current.effective_from }}</div>
        <div v-if="info.upcoming">{{ t('driverScoring.cfg.upcoming', { date: info.upcoming.effective_from }) }}</div>
        <div>{{ canEdit ? t('driverScoring.cfg.nextMonthRule') : t('driverScoring.cfg.readOnly') }}</div>
      </v-alert>

      <v-alert v-if="errors.length > 0" class="mb-3" type="error" variant="tonal"><div v-for="e in errors" :key="e">{{ e }}</div></v-alert>

      <v-row>
        <v-col cols="12" md="5">
          <v-card class="pa-4 mb-4">
            <div class="text-subtitle-1 mb-2">{{ t('driverScoring.cfg.weights') }}</div>

            <v-text-field
              v-for="c in CATEGORIES"
              :key="c"
              v-model.number="form.weights[c]"
              density="compact"
              :disabled="!canEdit"
              :label="t(`driverScoring.category.${c}`)"
              suffix="%"
              type="number"
            />

            <div :class="Math.abs(weightTotal - 100) > 0.001 ? 'text-error' : 'text-success'">{{ t('driverScoring.cfg.weightsTotal') }}: {{ weightTotal }}%</div>

            <div class="text-subtitle-1 mt-4">{{ t('driverScoring.cfg.activeCategories') }}</div>
            <div class="text-caption text-medium-emphasis mb-1">{{ t('driverScoring.cfg.activeHint') }}</div>

            <v-checkbox
              v-for="c in CATEGORIES"
              :key="c"
              v-model="form.active_categories"
              density="compact"
              :disabled="!canEdit"
              hide-details
              :label="t(`driverScoring.category.${c}`)"
              :value="c"
            />
          </v-card>

          <v-card class="pa-4">
            <v-text-field
              v-model.number="form.scale"
              density="compact"
              :disabled="!canEdit"
              :hint="t('driverScoring.cfg.scaleHint')"
              :label="t('driverScoring.cfg.scale')"
              persistent-hint
              step="0.1"
              type="number"
            />

            <v-text-field
              v-model.number="form.min_km_floor"
              class="mt-2"
              density="compact"
              :disabled="!canEdit"
              :label="t('driverScoring.cfg.floor')"
              suffix="km"
              type="number"
            />

            <v-text-field
              v-model.number="form.min_km_month"
              density="compact"
              :disabled="!canEdit"
              :label="t('driverScoring.cfg.minKm')"
              suffix="km"
              type="number"
            />

            <v-text-field
              v-model.number="form.speeding_min_kmh"
              density="compact"
              :disabled="!canEdit"
              :label="t('driverScoring.cfg.speeding')"
              suffix="km/j"
              type="number"
            />

            <v-text-field
              v-model.number="form.auto_valid_days"
              density="compact"
              :disabled="!canEdit"
              :label="t('driverScoring.cfg.autoDays')"
              type="number"
            />

            <div class="text-subtitle-2 mt-2 mb-1">{{ t('driverScoring.cfg.grades') }}</div>

            <div class="d-flex ga-2">
              <v-text-field
                v-for="g in ['A', 'B', 'C', 'D']"
                :key="g"
                v-model.number="form.grades[g]"
                density="compact"
                :disabled="!canEdit"
                :label="`≥ ${g}`"
                type="number"
              />
            </div>
          </v-card>
        </v-col>

        <v-col cols="12" md="7">
          <v-card>
            <div class="text-subtitle-1 pa-4 pb-0">{{ t('driverScoring.cfg.types') }}</div>

            <v-table density="compact">
              <thead>
                <tr>
                  <th>{{ t('driverScoring.col.type') }}</th>
                  <th>{{ t('driverScoring.col.category') }}</th>
                  <th style="width: 110px">{{ t('driverScoring.cfg.points') }}</th>
                  <th style="width: 100px">{{ t('driverScoring.cfg.level') }}</th>
                  <th style="width: 150px">{{ t('driverScoring.cfg.review') }}</th>
                  <th>{{ t('driverScoring.cfg.zero') }}</th>
                </tr>
              </thead>

              <tbody>
                <tr v-for="row in typeRows" :key="row.key">
                  <td>
                    {{ t(`driverScoring.type.${row.key}`) }}
                    <v-chip class="ml-1" :color="row.source === 'vendor' ? 'info' : 'primary'" size="x-small" variant="tonal">{{ t(`driverScoring.cfg.${row.source}`) }}</v-chip>
                  </td>

                  <td>{{ t(`driverScoring.category.${row.category}`) }}</td>

                  <td><v-text-field
                    v-model.number="form.types[row.key].points"
                    density="compact"
                    :disabled="!canEdit"
                    hide-details
                    single-line
                    type="number"
                  /></td>

                  <td><v-select
                    v-model="form.types[row.key].level"
                    density="compact"
                    :disabled="!canEdit"
                    hide-details
                    :items="[1, 2]"
                    single-line
                  /></td>

                  <td><v-select
                    v-model="form.types[row.key].review"
                    density="compact"
                    :disabled="!canEdit"
                    hide-details
                    :items="[{ value: 'auto', title: t('driverScoring.cfg.auto') }, { value: 'manual', title: t('driverScoring.cfg.manual') }]"
                    single-line
                  /></td>

                  <td><v-switch v-model="form.types[row.key].zero_tolerance" density="compact" :disabled="!canEdit" hide-details /></td>
                </tr>
              </tbody>
            </v-table>
          </v-card>

          <div v-if="canEdit" class="d-flex align-center ga-2 mt-3">
            <v-text-field v-model="note" density="compact" hide-details :label="t('driverScoring.cfg.note')" />
            <v-btn color="primary" :loading="saving" variant="flat" @click="save">{{ t('driverScoring.cfg.save') }}</v-btn>
          </div>

          <v-card v-if="info.history.length > 0" class="pa-4 mt-4">
            <div class="text-subtitle-1 mb-1">{{ t('driverScoring.cfg.history') }}</div>

            <div v-for="h in info.history" :key="h.id" class="text-body-2 py-1">
              <strong>{{ h.effective_from }}</strong> · {{ formatDateTime(h.created_at) }} {{ t('driverScoring.cfg.by') }} {{ h.author ?? '-' }}<span v-if="h.note"> — {{ h.note }}</span>
            </div>
          </v-card>
        </v-col>
      </v-row>
    </template>
  </div>
</template>
