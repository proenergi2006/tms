<script setup>
  import { onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { logisticsApi } from '@/api/logistics'
  import { branchesApi } from '@/api/masterData'

  // Notifikasi alert ke Telegram & WhatsApp. Token/URL gateway ada di .env server; di sini hanya penerima & ambang.
  const props = defineProps({ canManage: { type: Boolean, default: false } })
  const { t } = useI18n()
  const cfg = ref(null)
  const branches = ref([])
  const rows = ref({}) // branchId -> { chat, numbers: 'a, b' }
  const msg = ref({ text: '', type: 'success' })
  const saving = ref(false)
  const sevItems = ['critical', 'high', 'medium', 'low']

  const split = s => (s ?? '').split(/[\s,;]+/).map(x => x.trim()).filter(Boolean)

  async function load () {
    const n = (await logisticsApi.settings()).data.data.notify
    cfg.value = { ...n, whatsapp_text: (n.whatsapp_numbers ?? []).join(', ') }
    branches.value = (await branchesApi.list({ per_page: 100 })).data.data ?? []
    rows.value = Object.fromEntries(branches.value.map(b => {
      const r = n.by_branch?.[b.id] ?? n.by_branch?.[String(b.id)] ?? {}
      return [b.id, { chat: r.telegram_chat_id ?? '', numbers: (r.whatsapp_numbers ?? []).join(', ') }]
    }))
  }

  async function save () {
    saving.value = true
    msg.value = { text: '', type: 'success' }
    try {
      const by_branch = {}
      for (const [id, r] of Object.entries(rows.value)) {
        if (r.chat || r.numbers) {
          by_branch[id] = { telegram_chat_id: r.chat || null, whatsapp_numbers: split(r.numbers) }
        }
      }
      const { whatsapp_text, ...rest } = cfg.value
      await logisticsApi.saveSettings({ notify: { ...rest, whatsapp_numbers: split(whatsapp_text), by_branch } })
      msg.value = { text: t('lg.notify.saved'), type: 'success' }
    } catch (error) {
      msg.value = { text: error.response?.data?.message ?? t('lg.notify.failed'), type: 'error' }
    } finally {
      saving.value = false
    }
  }

  async function test () {
    try {
      const r = (await logisticsApi.notifyTest()).data.data
      msg.value = { text: `Telegram: ${r.telegram} · WhatsApp: ${r.whatsapp}`, type: r.telegram === 'failed' || r.whatsapp === 'failed' ? 'error' : 'success' }
    } catch (error) {
      msg.value = { text: error.response?.data?.message ?? t('lg.notify.failed'), type: 'error' }
    }
  }

  onMounted(load)
</script>

<template>
  <v-card v-if="cfg" class="pa-4">
    <div class="text-body-2 text-medium-emphasis mb-3">{{ t('lg.notify.hint') }}</div>

    <div class="d-flex flex-wrap ga-4 align-center">
      <v-switch
        v-model="cfg.enabled"
        color="primary"
        density="compact"
        :disabled="!props.canManage"
        hide-details
        :label="t('lg.notify.enabled')"
      />

      <v-select
        v-model="cfg.min_severity"
        density="compact"
        :disabled="!props.canManage"
        hide-details
        :items="sevItems.map(s => ({ value: s, title: t(`lg.mon.sev.${s}`) }))"
        :label="t('lg.notify.minSeverity')"
        style="max-width: 220px"
        variant="outlined"
      />

      <v-switch
        v-model="cfg.escalate_on_sla_breach"
        color="primary"
        density="compact"
        :disabled="!props.canManage"
        hide-details
        :label="t('lg.notify.escalate')"
      />
    </div>

    <div class="text-subtitle-2 mt-4 mb-2">{{ t('lg.notify.general') }}</div>

    <div class="d-flex flex-wrap ga-3">
      <v-text-field
        v-model="cfg.telegram_chat_id"
        density="compact"
        :disabled="!props.canManage"
        hide-details
        :label="t('lg.notify.telegramChat')"
        style="max-width: 300px"
        variant="outlined"
      />

      <v-text-field
        v-model="cfg.whatsapp_text"
        density="compact"
        :disabled="!props.canManage"
        hide-details
        :label="t('lg.notify.whatsapp')"
        style="max-width: 420px"
        variant="outlined"
      />
    </div>

    <div class="text-subtitle-2 mt-4 mb-1">{{ t('lg.notify.perBranch') }}</div>
    <div class="text-caption text-medium-emphasis mb-2">{{ t('lg.notify.perBranchHint') }}</div>

    <v-table density="compact">
      <tbody>
        <tr v-for="b in branches" :key="b.id">
          <td style="width: 140px">{{ b.name }}</td>

          <td><v-text-field
            v-model="rows[b.id].chat"
            density="compact"
            :disabled="!props.canManage"
            hide-details
            :label="t('lg.notify.telegramChat')"
            variant="underlined"
          /></td>

          <td><v-text-field
            v-model="rows[b.id].numbers"
            density="compact"
            :disabled="!props.canManage"
            hide-details
            :label="t('lg.notify.whatsapp')"
            variant="underlined"
          /></td>
        </tr>
      </tbody>
    </v-table>

    <v-alert
      v-if="msg.text"
      class="mt-3"
      density="compact"
      :type="msg.type"
      variant="tonal"
    >{{ msg.text }}</v-alert>

    <div v-if="props.canManage" class="d-flex ga-2 mt-4">
      <v-btn
        color="primary"
        :loading="saving"
        variant="flat"
        @click="save"
      >{{ t('common.save') }}</v-btn>

      <v-btn prepend-icon="mdi-send-outline" variant="tonal" @click="test">{{ t('lg.notify.test') }}</v-btn>
    </div>

    <div class="text-caption text-medium-emphasis mt-4">{{ t('lg.notify.env') }}</div>
  </v-card>
</template>
