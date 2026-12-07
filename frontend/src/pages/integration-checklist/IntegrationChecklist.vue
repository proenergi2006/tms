<script setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { allItems, countByPriority, PRIORITY, SECTIONS } from './checklistData'

  // Ceklis data tim integrasi (POC alat telematika). Centang disimpan di browser
  // ini saja (localStorage) — untuk catatan kerja tim, bukan data resmi.
  const KEY = 'tms.integration-checklist.v1'
  const done = ref({})
  const notes = ref({})
  const filter = ref('all')
  const hideDone = ref(false)

  onMounted(() => {
    try {
      const raw = JSON.parse(localStorage.getItem(KEY) || '{}')
      done.value = raw.done || {}
      notes.value = raw.notes || {}
    } catch {
      done.value = {}
    }
  })
  watch([done, notes], () => {
    try {
      localStorage.setItem(KEY, JSON.stringify({ done: done.value, notes: notes.value }))
    } catch { /* penyimpanan diblokir: abaikan */ }
  }, { deep: true })

  const total = allItems().length
  const prio = countByPriority()
  const doneCount = computed(() => allItems().filter(i => done.value[i.id]).length)
  const mustDone = computed(() => allItems().filter(i => i.priority === 'must' && done.value[i.id]).length)
  const pct = computed(() => Math.round((doneCount.value / total) * 100))

  const sections = computed(() => SECTIONS
    .map(s => ({
      ...s,
      items: s.items.filter(i => (filter.value === 'all' || i.priority === filter.value) && !(hideDone.value && done.value[i.id])),
      doneN: s.items.filter(i => done.value[i.id]).length,
    }))
    .filter(s => s.items.length > 0))

  function reset () {
    if (window.confirm('Hapus semua centang dan catatan di browser ini?')) {
      done.value = {}
      notes.value = {}
    }
  }

  const printPage = () => window.print()

  function exportCsv () {
    const q = v => `"${String(v ?? '').replaceAll('"', '""')}"`
    const rows = [['Bagian', 'Data', 'Field', 'Prioritas', 'Dipakai untuk', 'Cara verifikasi', 'Status', 'Catatan']]
    for (const i of allItems()) {
      rows.push([i.section, i.name, i.field, PRIORITY[i.priority].label, i.usedBy, i.verify, done.value[i.id] ? 'Selesai' : 'Belum', notes.value[i.id] || ''])
    }
    const blob = new Blob(['﻿' + rows.map(r => r.map(v => q(v)).join(',')).join('\n')], { type: 'text/csv;charset=utf-8' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `ceklis-integrasi-${new Date().toISOString().slice(0, 10)}.csv`
    a.click()
    URL.revokeObjectURL(a.href)
  }
</script>

<template>
  <div class="ichk">
    <header class="ichk__hero">
      <small>POC INSTALASI ALAT · TIM INTEGRASI</small>
      <h1>Ceklis data integrasi</h1>
      <p>Data yang harus diperoleh dari alat/vendor dan disiapkan di sistem, disusun dari apa yang benar-benar dibaca TMS.</p>

      <div class="ichk__progress">
        <v-progress-linear color="success" height="10" :model-value="pct" rounded />
        <span><b>{{ doneCount }}</b> / {{ total }} item ({{ pct }}%) · Wajib <b>{{ mustDone }}</b> / {{ prio.must }}</span>
      </div>
    </header>

    <div class="ichk__bar">
      <v-btn-toggle
        v-model="filter"
        color="primary"
        density="compact"
        divided
        mandatory
        variant="outlined"
      >
        <v-btn value="all">Semua ({{ total }})</v-btn>
        <v-btn value="must">Wajib ({{ prio.must }})</v-btn>
        <v-btn value="should">Penting ({{ prio.should }})</v-btn>
        <v-btn value="nice">Opsional ({{ prio.nice }})</v-btn>
      </v-btn-toggle>

      <v-switch
        v-model="hideDone"
        class="ml-2"
        color="primary"
        density="compact"
        hide-details
        label="Sembunyikan yang selesai"
      />

      <v-spacer />
      <v-btn prepend-icon="mdi-download" variant="tonal" @click="exportCsv">Ekspor CSV</v-btn>
      <v-btn prepend-icon="mdi-printer" variant="tonal" @click="printPage">Cetak</v-btn>
      <v-btn color="error" prepend-icon="mdi-restore" variant="text" @click="reset">Reset</v-btn>
    </div>

    <v-alert class="mb-4" density="compact" type="info" variant="tonal">
      Alur data masuk: alat/vendor → <code>POST /api/v1/telematics/webhook/{vendor}</code> (atau tarik REST) → TMS. Format dan contoh payload ada di halaman <router-link to="/api-docs">Dokumentasi API</router-link>.
      Centang tersimpan di browser ini saja; gunakan <b>Ekspor CSV</b> untuk dibagikan ke tim.
    </v-alert>

    <section v-for="s in sections" :key="s.id" class="ichk__sec">
      <h2><v-icon :icon="s.icon" size="22" /> {{ s.title }} <small>{{ s.doneN }}/{{ SECTIONS.find(x => x.id === s.id).items.length }}</small></h2>
      <p class="ichk__desc">{{ s.desc }}</p>

      <article v-for="it in s.items" :key="it.id" class="ichk__item" :class="{ 'is-done': done[it.id] }">
        <v-checkbox
          v-model="done[it.id]"
          :aria-label="it.name"
          class="ichk__cb"
          color="success"
          density="compact"
          hide-details
        />

        <div class="ichk__body">
          <div class="ichk__head">
            <b>{{ it.name }}</b>
            <v-chip :color="PRIORITY[it.priority].color" label size="x-small" variant="flat">{{ PRIORITY[it.priority].label }}</v-chip>
          </div>

          <code v-if="it.field !== '—'" class="ichk__field">{{ it.field }}</code>
          <p>{{ it.detail }}</p>

          <dl>
            <div v-if="it.usedBy"><dt>Dipakai untuk</dt><dd>{{ it.usedBy }}</dd></div>
            <div v-if="it.verify"><dt>Cara cek</dt><dd>{{ it.verify }}</dd></div>
          </dl>

          <v-text-field
            v-model="notes[it.id]"
            class="ichk__note"
            density="compact"
            hide-details
            label="Catatan (mis. status vendor, tanggal janji)"
            variant="underlined"
          />
        </div>
      </article>
    </section>

    <p v-if="sections.length === 0" class="ichk__empty">Tidak ada item untuk filter ini.</p>
  </div>
</template>

<style scoped>
  .ichk { max-width: 1000px; margin: 0 auto; padding: 4px 0 40px; }
  .ichk__hero { padding: 22px 24px; border-radius: 14px; color: #fff; background: linear-gradient(135deg, #0b2f9a, #04247a); margin-bottom: 14px; }
  .ichk__hero small { letter-spacing: .12em; opacity: .8; font-weight: 600; }
  .ichk__hero h1 { margin: 4px 0 6px; font-size: 26px; }
  .ichk__hero p { margin: 0 0 14px; opacity: .9; }
  .ichk__progress { display: grid; gap: 6px; }
  .ichk__progress span { font-size: 13px; }
  .ichk__bar :deep(.v-btn-group) { max-width: 100%; overflow-x: auto; }
  .ichk__bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 12px; }
  .ichk__sec { margin-bottom: 22px; }
  .ichk__sec h2 { display: flex; align-items: center; gap: 8px; font-size: 18px; margin: 0 0 4px; }
  .ichk__sec h2 small { margin-left: auto; font-size: 12px; opacity: .6; font-weight: 500; }
  .ichk__desc { margin: 0 0 10px; opacity: .75; font-size: 14px; }
  .ichk__item { display: flex; gap: 6px; padding: 10px 12px; margin-bottom: 8px; border: 1px solid rgba(var(--v-border-color), .16); border-radius: 10px; background: rgb(var(--v-theme-surface)); break-inside: avoid; }
  .ichk__item.is-done { opacity: .6; }
  .ichk__item.is-done .ichk__head b { text-decoration: line-through; }
  .ichk__cb { flex: none; align-self: flex-start; margin: -4px 0 0 -6px; }
  .ichk__body { flex: 1; min-width: 0; }
  .ichk__head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
  .ichk__field { display: inline-block; margin: 4px 0; padding: 1px 6px; border-radius: 4px; font-size: 12px; background: rgba(var(--v-theme-on-surface), .07); overflow-wrap: anywhere; }
  .ichk__body p { margin: 2px 0 6px; font-size: 14px; line-height: 1.5; }
  .ichk__body dl { display: grid; gap: 2px; margin: 0; font-size: 13px; }
  .ichk__body dl div { display: flex; gap: 8px; }
  .ichk__body dt { flex: none; width: 108px; opacity: .6; }
  .ichk__body dd { margin: 0; }
  .ichk__note { margin-top: 4px; }
  .ichk :deep(.v-alert code) { overflow-wrap: anywhere; }
  .ichk__empty { text-align: center; opacity: .6; padding: 30px; }

  @media (max-width: 600px) {
    .ichk__body dl div { flex-direction: column; gap: 0; }
    .ichk__body dt { width: auto; }
  }

  @media print {
    .ichk__bar, .ichk__note { display: none !important; }
    .ichk__hero { color: #000; background: none; border: 1px solid #999; }
  }
</style>
