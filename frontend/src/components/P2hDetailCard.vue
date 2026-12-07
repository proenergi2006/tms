<script setup>
  import { computed } from 'vue'
  import { useI18n } from 'vue-i18n'
  import templates from '@/data/p2hTemplates.json'
  import { formatDateTime } from '@/utils/format'

  // Ringkasan P2H detail dari PWA OSPOD (template Excel "Pemeriksaan & Perawatan Harian"):
  // hasil per butir ok(√) / x / o (perlu mekanik) / na(–). Yang ditampilkan: tipe, odometer, hitungan
  // per hasil, serta SEMUA butir X dan O beserta catatannya. Checklist lama (3 centang) tetap tampil di kartu lain.
  const props = defineProps({
    checklist: { type: Object, required: true },
    title: { type: String, required: true },
  })
  const { t } = useI18n()

  const tpl = computed(() => templates.find(x => x.id === props.checklist.tipe_template))
  const items = computed(() => props.checklist.detail?.items ?? {})
  const labelOf = computed(() => {
    const m = {}
    for (const sec of [...(tpl.value?.body ?? []), ...(tpl.value?.kelengkapan ?? [])]) {
      for (const it of sec.items) {
        for (const lf of (it.sub?.length ? it.sub : [it])) m[lf.code] = { label: lf.label, sec: sec.title }
      }
    }
    return m
  })
  const count = computed(() => {
    const c = { ok: 0, x: 0, o: 0, na: 0 }
    for (const v of Object.values(items.value)) if (v?.s in c) c[v.s]++
    return c
  })
  const issues = computed(() => Object.entries(items.value)
    .filter(([, v]) => v?.s === 'x' || v?.s === 'o')
    .map(([code, v]) => ({ code, s: v.s, c: v.c, ...(labelOf.value[code] ?? { label: code, sec: '' }) })))
  const ident = computed(() => (tpl.value?.identifikasi ?? []).map((txt, i) => ({ txt, ok: !!props.checklist.detail?.identifikasi?.[i] })))
</script>

<template>
  <v-card class="mb-4">
    <v-card-title class="d-flex align-center flex-wrap ga-2">
      <span>{{ title }}</span>
      <v-chip size="small" variant="tonal">{{ tpl?.label ?? checklist.tipe_template }}</v-chip>

      <v-chip v-if="checklist.odometer != null" size="small" variant="tonal">
        {{ t('shipments.p2h.odometer') }}: {{ Number(checklist.odometer).toLocaleString('id-ID') }} km
      </v-chip>
    </v-card-title>

    <v-card-text>
      <div class="d-flex flex-wrap ga-2 mb-3">
        <v-chip color="success" size="small">√ {{ t('shipments.p2h.ok') }}: {{ count.ok }}</v-chip>
        <v-chip :color="count.x ? 'error' : undefined" size="small">X {{ t('shipments.p2h.bad') }}: {{ count.x }}</v-chip>
        <v-chip :color="count.o ? 'warning' : undefined" size="small">O {{ t('shipments.p2h.mech') }}: {{ count.o }}</v-chip>
        <v-chip size="small">– {{ t('shipments.p2h.na') }}: {{ count.na }}</v-chip>
      </div>

      <div v-if="issues.length > 0" class="mb-3">
        <div class="text-subtitle-2 mb-1">{{ t('shipments.p2h.issues') }}</div>

        <div v-for="i in issues" :key="i.code" class="d-flex ga-2 mb-2">
          <v-icon :color="i.s === 'x' ? 'error' : 'warning'" :icon="i.s === 'x' ? 'mdi-close-circle' : 'mdi-wrench'" size="small" />

          <div>
            <div class="text-body-2">{{ i.label }} <span class="text-caption text-medium-emphasis">· {{ i.sec }}</span></div>
            <div v-if="i.c" class="text-caption text-medium-emphasis">{{ t('shipments.p2h.note') }}: {{ i.c }}</div>
          </div>
        </div>
      </div>

      <div v-else class="text-body-2 text-success mb-3">{{ t('shipments.p2h.noIssues') }}</div>

      <div v-if="ident.length > 0" class="mb-2">
        <div v-for="x in ident" :key="x.txt" class="d-flex align-center ga-2 mb-1">
          <v-icon :color="x.ok ? 'success' : 'error'" :icon="x.ok ? 'mdi-check-circle' : 'mdi-close-circle'" size="small" />
          <span class="text-body-2">{{ x.txt }}</span>
        </div>
      </div>

      <div v-if="checklist.detail?.catatan" class="text-body-2 mb-2">{{ t('shipments.p2h.note') }}: {{ checklist.detail.catatan }}</div>

      <div class="text-caption text-medium-emphasis">
        {{ t('shipments.pretripChecklist.recordedAt') }}: {{ formatDateTime(checklist.recorded_at) }}
      </div>
    </v-card-text>
  </v-card>
</template>
