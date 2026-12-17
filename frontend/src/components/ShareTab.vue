<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { branchesApi } from '@/api/masterData'
  import { formatDateTime } from '@/utils/format'

  // Tautan berbagi Control Tower (lihat-saja, tanpa kamera) untuk management.
  const props = defineProps({ canManage: { type: Boolean, default: false } })
  const { t } = useI18n()
  const items = ref([])
  const branches = ref([])
  const dlg = ref(false)
  const form = ref({ label: '', branch_id: null, days: 7, camera: false })
  const busy = ref(false)
  const err = ref('')
  const created = ref(null)
  const snack = ref({ show: false, text: '' })
  const logs = ref({ show: false, rows: [] })

  const branchItems = computed(() => [{ id: null, name: t('lg.allBranches') }, ...branches.value])
  const dayItems = computed(() => (form.value.camera ? [1] : [1, 7, 30]))
  function onCamera (v) {
    if (v) form.value.days = 1
  }
  const statusColor = { active: 'success', expired: 'grey', revoked: 'error' }

  async function load () {
    items.value = (await logisticsApi.shareLinks()).data.data
  }

  function openCreate () {
    form.value = { label: '', branch_id: null, days: 7, camera: false }
    err.value = ''
    created.value = null
    dlg.value = true
  }

  async function create () {
    if (!form.value.label.trim()) {
      err.value = t('share.labelRequired')

      return
    }
    busy.value = true
    err.value = ''
    try {
      created.value = (await logisticsApi.createShareLink(form.value)).data.data
      await load()
    } catch (error) {
      err.value = error.response?.data?.message ?? 'Error'
    } finally {
      busy.value = false
    }
  }

  async function revoke (l) {
    await logisticsApi.revokeShareLink(l.id)
    await load()
  }

  async function showLogs (l) {
    logs.value = { show: true, rows: (await logisticsApi.shareLinkLogs(l.id)).data.data }
  }

  async function copy (text) {
    await navigator.clipboard.writeText(text)
    snack.value = { show: true, text: t('share.copied') }
  }

  onMounted(async () => {
    load()
    try {
      branches.value = (await branchesApi.list({ per_page: 100 })).data.data
    } catch {
      branches.value = []
    }
  })
</script>

<template>
  <v-card class="pa-4">
    <div class="d-flex align-center mb-1">
      <div class="text-h6 flex-grow-1">{{ t('share.manageTitle') }}</div>
      <v-btn v-if="props.canManage" color="primary" prepend-icon="mdi-link-plus" @click="openCreate">{{ t('share.create') }}</v-btn>
    </div>

    <div class="text-body-2 text-medium-emphasis mb-3">{{ t('share.manageHint') }}</div>

    <v-table density="comfortable">
      <thead><tr><th>{{ t('share.label') }}</th><th>{{ t('share.scope') }}</th><th>{{ t('common.status') }}</th><th>{{ t('share.validUntil') }}</th><th class="text-end">{{ t('share.opened') }}</th><th /></tr></thead>

      <tbody>
        <tr v-if="items.length === 0"><td class="text-medium-emphasis text-center pa-4" colspan="6">{{ t('share.none') }}</td></tr>

        <tr v-for="l in items" :key="l.id">
          <td>{{ l.label }}<div class="text-caption text-medium-emphasis">{{ l.created_by }}</div></td>

          <td>{{ l.branch || t('lg.allBranches') }}<v-chip
            v-if="l.allow_camera"
            class="ml-1"
            color="error"
            size="x-small"
            variant="tonal"
          >{{ t('share.camChip') }}</v-chip></td>

          <td><v-chip :color="statusColor[l.status]" size="small" variant="tonal">{{ t(`share.status.${l.status}`) }}</v-chip></td>
          <td>{{ formatDateTime(l.expires_at) }}</td>
          <td class="text-end">{{ l.open_count }}<div v-if="l.last_opened_at" class="text-caption text-medium-emphasis">{{ formatDateTime(l.last_opened_at) }}</div></td>

          <td class="text-end text-no-wrap">
            <v-btn size="small" variant="text" @click="showLogs(l)">{{ t('share.log') }}</v-btn>

            <v-btn
              v-if="props.canManage && l.status === 'active'"
              color="error"
              size="small"
              variant="text"
              @click="revoke(l)"
            >{{ t('share.revoke') }}</v-btn>
          </td>
        </tr>
      </tbody>
    </v-table>

    <v-dialog v-model="dlg" max-width="520" persistent>
      <v-card>
        <v-card-title>{{ created ? t('share.createdTitle') : t('share.create') }}</v-card-title>

        <v-card-text v-if="!created">
          <v-text-field v-model="form.label" :error-messages="err" :label="t('share.labelFor')" />

          <v-select
            v-model="form.branch_id"
            item-title="name"
            item-value="id"
            :items="branchItems"
            :label="t('share.scope')"
          />

          <v-select v-model="form.days" :items="dayItems" :label="t('share.validDays')" />

          <v-switch
            v-model="form.camera"
            color="error"
            density="compact"
            hide-details
            :label="t('share.allowCamera')"
            @update:model-value="onCamera"
          />

          <v-alert
            v-if="form.camera"
            class="mt-2"
            density="compact"
            type="warning"
            variant="tonal"
          >{{ t('share.cameraWarn') }}</v-alert>

          <v-alert
            v-else
            class="mt-2"
            density="compact"
            type="info"
            variant="tonal"
          >{{ t('share.noCamera') }}</v-alert>
        </v-card-text>

        <v-card-text v-else>
          <v-alert class="mb-3" density="compact" type="warning" variant="tonal">{{ t('share.showOnce') }}</v-alert>
          <div class="text-caption text-medium-emphasis">{{ t('share.link') }}</div>
          <div class="d-flex align-center ga-2 mb-3"><code class="flex-grow-1" style="word-break: break-all">{{ created.url }}</code><v-btn icon="mdi-content-copy" size="small" variant="text" @click="copy(created.url)" /></div>
          <div class="text-caption text-medium-emphasis">{{ t('share.pin') }}</div>
          <div class="d-flex align-center ga-2"><span class="text-h5" style="letter-spacing: 4px">{{ created.pin }}</span><v-btn icon="mdi-content-copy" size="small" variant="text" @click="copy(created.pin)" /></div>
          <div class="text-caption text-medium-emphasis mt-3">{{ t('share.sendSeparately') }}</div>
        </v-card-text>

        <v-card-actions>
          <v-btn @click="dlg = false">{{ created ? t('lg.close') : t('common.cancel') }}</v-btn>
          <v-spacer />

          <v-btn
            v-if="!created"
            color="primary"
            :loading="busy"
            variant="flat"
            @click="create"
          >{{ t('share.generate') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="logs.show" max-width="620">
      <v-card>
        <v-card-title>{{ t('share.log') }}</v-card-title>

        <v-card-text>
          <v-table density="compact">
            <thead><tr><th>{{ t('share.time') }}</th><th>{{ t('share.action') }}</th><th>IP</th></tr></thead>

            <tbody>
              <tr v-if="logs.rows.length === 0"><td class="text-medium-emphasis" colspan="3">{{ t('share.noLogs') }}</td></tr>
              <tr v-for="(r, i) in logs.rows" :key="i"><td>{{ formatDateTime(r.created_at) }}</td><td>{{ t(`share.act.${r.action}`) }}</td><td>{{ r.ip }}</td></tr>
            </tbody>
          </v-table>
        </v-card-text>

        <v-card-actions><v-spacer /><v-btn @click="logs.show = false">{{ t('lg.close') }}</v-btn></v-card-actions>
      </v-card>
    </v-dialog>

    <v-snackbar v-model="snack.show" timeout="2000">{{ snack.text }}</v-snackbar>
  </v-card>
</template>
