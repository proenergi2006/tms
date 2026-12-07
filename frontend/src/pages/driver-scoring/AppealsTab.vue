<script setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { driverScoringApi } from '@/api/driverScoring'
  import { useAuthStore } from '@/stores/auth'
  import { formatDateTime } from '@/utils/format'

  // Banding driver (diajukan dari PWA). Diterima → event jadi False alarm & skor dihitung ulang.
  const { t } = useI18n()
  const auth = useAuthStore()
  const canReview = computed(() => auth.hasPermission('driver-score.review'))
  const status = ref('PENDING')
  const items = ref([])
  const loading = ref(true)
  const dlg = ref(false)
  const sel = ref(null)
  const note = ref('')
  const error = ref('')
  const COLOR = { PENDING: 'warning', ACCEPTED: 'success', REJECTED: 'error' }

  async function load () {
    loading.value = true
    try {
      items.value = (await driverScoringApi.appeals({ status: status.value || undefined })).data.data
    } finally {
      loading.value = false
    }
  }
  function open (a) {
    sel.value = a
    note.value = ''
    error.value = ''
    dlg.value = true
  }
  async function decide (accept) {
    error.value = ''
    try {
      await driverScoringApi.decideAppeal(sel.value.id, { accept, note: note.value })
      dlg.value = false
      await load()
    } catch (error_) {
      error.value = error_.response?.data?.message ?? t('driverScoring.appeal.failed')
    }
  }
  watch(status, load)
  onMounted(load)
</script>

<template>
  <v-card>
    <div class="d-flex align-center pa-4 pb-0 ga-3">
      <div class="text-body-2 text-medium-emphasis">{{ t('driverScoring.appeal.hint') }}</div>
      <v-spacer />

      <v-select
        v-model="status"
        density="compact"
        hide-details
        :items="[{ value: 'PENDING', title: t('driverScoring.appeal.status.PENDING') }, { value: 'ACCEPTED', title: t('driverScoring.appeal.status.ACCEPTED') }, { value: 'REJECTED', title: t('driverScoring.appeal.status.REJECTED') }, { value: null, title: t('driverScoring.review.allStatus') }]"
        style="max-width: 200px"
        variant="outlined"
      />
    </div>

    <v-progress-linear v-if="loading" indeterminate />

    <v-table density="compact">
      <thead>
        <tr>
          <th>{{ t('driverScoring.col.driver') }}</th>
          <th>{{ t('driverScoring.col.type') }}</th>
          <th>{{ t('driverScoring.appeal.reason') }}</th>
          <th>{{ t('driverScoring.col.status') }}</th>
          <th />
        </tr>
      </thead>

      <tbody>
        <tr v-for="a in items" :key="a.id">
          <td>{{ a.driver_name ?? a.syop_driver_id }}<div class="text-caption text-medium-emphasis">{{ a.event?.no_spj }} · {{ formatDateTime(a.event?.occurred_at) }}</div></td>
          <td>{{ t(`driverScoring.type.${a.event?.type}`) }}</td>
          <td style="max-width: 360px">{{ a.reason }}<div v-if="a.decision_note" class="text-caption text-medium-emphasis">↳ {{ a.decision_note }}</div></td>
          <td><v-chip :color="COLOR[a.status]" size="small" variant="tonal">{{ t(`driverScoring.appeal.status.${a.status}`) }}</v-chip></td>

          <td class="text-end"><v-btn
            v-if="canReview && a.status === 'PENDING'"
            size="small"
            variant="tonal"
            @click="open(a)"
          >{{ t('driverScoring.appeal.decide') }}</v-btn></td>
        </tr>

        <tr v-if="!loading && items.length === 0"><td class="text-medium-emphasis" colspan="5">{{ t('driverScoring.appeal.empty') }}</td></tr>
      </tbody>
    </v-table>

    <v-dialog v-model="dlg" max-width="520">
      <v-card v-if="sel" :title="t('driverScoring.appeal.decide')">
        <v-card-text>
          <div class="text-body-2 mb-2"><strong>{{ sel.driver_name }}</strong> · {{ t(`driverScoring.type.${sel.event?.type}`) }} · {{ formatDateTime(sel.event?.occurred_at) }}</div>

          <v-alert
            class="mb-3"
            density="compact"
            type="info"
            variant="tonal"
          >{{ sel.reason }}</v-alert>

          <v-textarea
            v-model="note"
            :label="t('driverScoring.appeal.note')"
            rows="2"
            variant="outlined"
          />

          <v-alert v-if="error" density="compact" type="error" variant="tonal">{{ error }}</v-alert>
        </v-card-text>

        <v-card-actions>
          <v-btn @click="dlg = false">{{ t('common.cancel') }}</v-btn>
          <v-spacer />

          <v-btn
            color="error"
            :disabled="note.length < 3"
            variant="tonal"
            @click="decide(false)"
          >{{ t('driverScoring.appeal.reject') }}</v-btn>

          <v-btn
            color="success"
            :disabled="note.length < 3"
            variant="flat"
            @click="decide(true)"
          >{{ t('driverScoring.appeal.accept') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-card>
</template>
