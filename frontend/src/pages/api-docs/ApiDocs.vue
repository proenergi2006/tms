<script setup>
  import { computed, ref } from 'vue'
  import { countEndpoints, ENV_VARS, EVENT_CODES, FLOW, GROUPS, MESSAGE_KINDS, NOT_YET, SYSTEMS } from './apiCatalog'

  // Dokumentasi API POD & TMS (satu halaman, bisa dicari). Sumber data:
  // apiCatalog.js — dari daftar rute Laravel OSPOD dan TMS.
  const search = ref('')
  const system = ref('all')
  const copied = ref('')

  const SIGN_SAMPLE = `const ts = Math.floor(Date.now() / 1000)
const body = JSON.stringify({ items: [ /* ... */ ] })
const sig = 'sha256=' + crypto
  .createHmac('sha256', SECRET)
  .update(\`\${ts}.\${body}\`)
  .digest('hex')

fetch('{TMS_URL}/api/v1/telematics/webhook/mceasy', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', 'X-Timestamp': ts, 'X-Signature': sig },
  body,
})`

  const sev = { critical: 'error', high: 'warning', medium: 'info', low: 'default' }

  const groups = computed(() => {
    const q = search.value.trim().toLowerCase()
    return GROUPS
      .filter(g => system.value === 'all' || g.system === system.value)
      .map(g => ({
        ...g,
        endpoints: q ? g.endpoints.filter(x => `${x.method} ${x.path} ${x.desc}`.toLowerCase().includes(q)) : g.endpoints,
      }))
      .filter(g => g.endpoints.length > 0)
  })

  const shown = computed(() => groups.value.reduce((n, g) => n + g.endpoints.length, 0))
  const counts = computed(() => Object.fromEntries(Object.keys(SYSTEMS).map(k => [k, GROUPS.filter(g => g.system === k).reduce((n, g) => n + g.endpoints.length, 0)])))
  const showIngest = computed(() => !search.value.trim() && (system.value === 'all' || system.value === 'hook'))

  async function copy (text, key) {
    try {
      await navigator.clipboard.writeText(text)
      copied.value = key
      setTimeout(() => {
        if (copied.value === key) {
          copied.value = ''
        }
      }, 1500)
    } catch {
      copied.value = ''
    }
  }

  const url = (g, path) => `${SYSTEMS[g.system].base}${path}`
  const jump = id => document.querySelector(`#${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
</script>

<template>
  <div class="apidoc">
    <header class="apidoc__hero">
      <small>POD PROENERGI · TMS</small>
      <h1>Dokumentasi API</h1>
      <p>{{ countEndpoints() }} endpoint dari OSPOD (PWA POD) dan TMS, ditambah pintu integrasi telematika McEasy.</p>

      <div class="apidoc__stats">
        <span v-for="(s, k) in SYSTEMS" :key="k" :style="{ '--c': s.color }"><b>{{ counts[k] }}</b> {{ s.label }}</span>
      </div>
    </header>

    <div class="apidoc__bar">
      <v-text-field
        v-model="search"
        clearable
        density="compact"
        hide-details
        label="Cari endpoint, mis. score, alert, sos"
        prepend-inner-icon="mdi-magnify"
        variant="outlined"
      />

      <v-btn-toggle
        v-model="system"
        color="primary"
        density="comfortable"
        divided
        mandatory
        variant="outlined"
      >
        <v-btn value="all">Semua</v-btn>
        <v-btn v-for="(s, k) in SYSTEMS" :key="k" :value="k">{{ s.label.split(' (')[0] }}</v-btn>
      </v-btn-toggle>
    </div>

    <div class="apidoc__layout">
      <nav class="apidoc__toc">
        <a v-if="showIngest" @click="jump('alur')">Alur data</a>
        <a v-for="g in groups" :key="g.id" @click="jump(g.id)">{{ g.title }} <em>{{ g.endpoints.length }}</em></a>

        <template v-if="showIngest">
          <a @click="jump('pesan')">Jenis pesan webhook</a>
          <a @click="jump('kode')">Kode event</a>
          <a @click="jump('env')">Konfigurasi .env</a>
          <a @click="jump('belum')">Belum ada</a>
        </template>
      </nav>

      <main class="apidoc__main">
        <section v-if="showIngest" id="alur" class="apidoc__card">
          <h2>Alur data</h2>

          <ol class="apidoc__flow">
            <li v-for="(f, i) in FLOW" :key="f[0]"><b>{{ i + 1 }}. {{ f[0] }}</b><span>{{ f[1] }}</span></li>
          </ol>

          <v-alert
            border="start"
            class="mt-3"
            density="compact"
            type="info"
            variant="tonal"
          >
            Base URL: OSPOD <code>{OSPOD_URL}/api</code> · TMS <code>{TMS_URL}/api/v1</code>. Ganti dengan domain HTTPS saat produksi.
          </v-alert>
        </section>

        <p v-if="search && shown === 0" class="apidoc__empty">Tidak ada endpoint yang cocok dengan "{{ search }}".</p>
        <p v-else-if="search" class="apidoc__empty">{{ shown }} endpoint cocok.</p>

        <section v-for="g in groups" :id="g.id" :key="g.id" class="apidoc__card">
          <div class="apidoc__ghead">
            <h2>{{ g.title }}</h2>
            <v-chip :color="SYSTEMS[g.system].color" size="small" variant="flat">{{ SYSTEMS[g.system].label.split(' (')[0] }}</v-chip>
          </div>

          <p class="apidoc__desc">{{ g.desc }}</p>
          <p class="apidoc__auth"><v-icon size="14">mdi-lock-outline</v-icon> {{ g.auth }}</p>

          <v-expansion-panels class="apidoc__list" variant="accordion">
            <v-expansion-panel v-for="x in g.endpoints" :key="x.method + x.path" elevation="0" :readonly="!x.ex">
              <v-expansion-panel-title :hide-actions="!x.ex">
                <span class="m" :class="x.method">{{ x.method }}</span>
                <code class="p">{{ x.path }}</code>
                <span class="d">{{ x.desc }}</span>

                <v-btn
                  aria-label="Salin URL"
                  class="ml-auto"
                  icon
                  size="x-small"
                  variant="text"
                  @click.stop="copy(url(g, x.path), g.id + x.method + x.path)"
                >
                  <v-icon size="16">{{ copied === g.id + x.method + x.path ? 'mdi-check' : 'mdi-content-copy' }}</v-icon>
                </v-btn>
              </v-expansion-panel-title>

              <v-expansion-panel-text v-if="x.ex">
                <div class="lbl">Permintaan</div>
                <pre class="code">{{ x.ex.req }}</pre>

                <template v-if="x.ex.res">
                  <div class="lbl">Respons</div>
                  <pre class="code">{{ x.ex.res }}</pre>
                </template>
              </v-expansion-panel-text>
            </v-expansion-panel>
          </v-expansion-panels>
        </section>

        <template v-if="showIngest">
          <section id="pesan" class="apidoc__card">
            <h2>Jenis pesan webhook</h2>
            <p class="apidoc__desc">Body: <code>{ "items": [ … ] }</code>. Tiap item wajib punya <code>kind</code> dan <code>id</code> (unik dan stabil, dipakai anti-duplikat). Waktu memakai ISO 8601 dengan zona waktu. Plat dicocokkan persis dengan master armada.</p>

            <div class="apidoc__scroll">
              <table class="apidoc__table">
                <thead><tr><th>kind</th><th>Wajib</th><th>Opsional</th><th>Kegunaan</th></tr></thead>

                <tbody>
                  <tr v-for="k in MESSAGE_KINDS" :key="k.kind"><td><code>{{ k.kind }}</code></td><td>{{ k.required }}</td><td>{{ k.optional }}</td><td>{{ k.note }}</td></tr>
                </tbody>
              </table>
            </div>

            <h3>Tanda tangan HMAC</h3>
            <p class="apidoc__desc">Header <code>X-Timestamp</code> (epoch detik, toleransi 300 detik) dan <code>X-Signature: sha256=…</code> dari <code>HMAC_SHA256(secret, timestamp + "." + body_mentah)</code>. Contoh pengirim:</p>

            <div class="apidoc__copy">
              <v-btn size="x-small" variant="tonal" @click="copy(SIGN_SAMPLE, 'sign')">{{ copied === 'sign' ? 'Tersalin' : 'Salin' }}</v-btn>
              <pre class="code">{{ SIGN_SAMPLE }}</pre>
            </div>
          </section>

          <section id="kode" class="apidoc__card">
            <h2>Kode event kanonik</h2>
            <p class="apidoc__desc">Kode alert McEasy dipetakan ke kode ini lewat tabel <code>telematics_event_maps</code> (per vendor), tanpa ubah kode. Tanpa entri, dipakai kode kanonik. "hanya skor" = masuk penilaian driver tanpa membuat alert.</p>

            <div class="apidoc__scroll">
              <table class="apidoc__table">
                <thead><tr><th>Kode</th><th>Arti</th><th>Alert</th></tr></thead>

                <tbody>
                  <tr v-for="c in EVENT_CODES" :key="c[0]">
                    <td><code>{{ c[0] }}</code></td><td>{{ c[1] }}</td>
                    <td><v-chip :color="sev[c[2]] ?? 'default'" size="x-small" variant="tonal">{{ c[2] }}</v-chip></td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>

          <section id="env" class="apidoc__card">
            <h2>Konfigurasi .env</h2>

            <div class="apidoc__scroll">
              <table class="apidoc__table">
                <thead><tr><th>Variabel</th><th>Fungsi</th></tr></thead>

                <tbody>
                  <tr v-for="v in ENV_VARS" :key="v[0]"><td><code>{{ v[0] }}</code></td><td>{{ v[1] }}</td></tr>
                </tbody>
              </table>
            </div>

            <p class="apidoc__desc mt-2">Token dan secret diisi langsung di <code>.env</code> server, jangan dibagikan lewat chat atau dokumen.</p>
          </section>

          <section id="belum" class="apidoc__card">
            <h2>Belum ada</h2>
            <ul class="apidoc__list2"><li v-for="n in NOT_YET" :key="n">{{ n }}</li></ul>
          </section>
        </template>
      </main>
    </div>
  </div>
</template>

<style scoped>
.apidoc { max-width: 1280px; margin: 0 auto; }
.apidoc__hero { background: #0b1f4b; color: #fff; border-radius: 14px; padding: 22px 26px; border-bottom: 4px solid #ff7a00; }
.apidoc__hero small { letter-spacing: .22em; font-size: .7rem; font-weight: 700; color: #c8d6f5; }
.apidoc__hero h1 { font-size: 1.7rem; margin: 4px 0; }
.apidoc__hero p { margin: 0; color: #c8d6f5; }
.apidoc__stats { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
.apidoc__stats span { background: rgba(255,255,255,.1); border-left: 3px solid var(--c); border-radius: 6px; padding: 4px 10px; font-size: .8rem; }
.apidoc__stats b { font-size: 1rem; margin-right: 4px; }
.apidoc__bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin: 16px 0; }
.apidoc__bar > :first-child { flex: 1 1 280px; }
.apidoc__layout { display: grid; grid-template-columns: 230px minmax(0, 1fr); gap: 18px; align-items: start; }
.apidoc__toc { position: sticky; top: 72px; display: flex; flex-direction: column; gap: 2px; max-height: calc(100vh - 90px); overflow: auto; font-size: .82rem; }
.apidoc__toc a { cursor: pointer; padding: 6px 10px; border-radius: 6px; border-left: 3px solid transparent; color: rgb(var(--v-theme-on-surface)); }
.apidoc__toc a:hover { background: rgba(var(--v-theme-primary), .08); border-left-color: #ff7a00; }
.apidoc__toc em { float: right; font-style: normal; opacity: .55; }
.apidoc__main { min-width: 0; display: flex; flex-direction: column; gap: 16px; }
.apidoc__card { background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 12px; padding: 16px 18px; scroll-margin-top: 72px; }
.apidoc__card h2 { font-size: 1.1rem; padding-bottom: 6px; border-bottom: 2px solid #ff7a00; margin-bottom: 8px; }
.apidoc__card h3 { font-size: .95rem; margin: 14px 0 4px; }
.apidoc__ghead { display: flex; align-items: center; gap: 10px; }
.apidoc__ghead h2 { flex: 1; }
.apidoc__desc { margin: 4px 0; font-size: .88rem; opacity: .85; }
.apidoc__auth { margin: 4px 0 10px; font-size: .78rem; opacity: .7; }
.apidoc__empty { font-size: .9rem; opacity: .7; }
.apidoc__flow { list-style: none; padding: 0; display: grid; gap: 8px; }
.apidoc__flow li { display: grid; grid-template-columns: 130px 1fr; gap: 10px; font-size: .88rem; }
.apidoc__list :deep(.v-expansion-panel-title) { min-height: 40px; padding: 6px 12px; gap: 10px; font-size: .85rem; }
.apidoc__list :deep(.v-expansion-panel-text__wrapper) { padding: 4px 14px 12px; }
.m { display: inline-block; min-width: 54px; text-align: center; border-radius: 4px; padding: 1px 6px; color: #fff; font-weight: 700; font-size: .68rem; flex: none; }
.GET { background: #16a34a; } .POST { background: #1976d2; } .PUT { background: #d97706; } .PATCH { background: #7c3aed; } .DELETE { background: #d94a2b; }
.p { font-size: .82rem; word-break: break-all; flex: none; max-width: 52%; }
.d { opacity: .75; font-size: .8rem; min-width: 0; }
.lbl { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; opacity: .6; margin: 8px 0 2px; }
.code { background: #0b1f4b; color: #e6edff; border-radius: 8px; padding: 10px 12px; font-size: .78rem; line-height: 1.45; white-space: pre-wrap; word-break: break-word; margin: 0; }
.apidoc__copy { position: relative; }
.apidoc__copy .v-btn { position: absolute; right: 8px; top: 8px; z-index: 1; }
.apidoc__scroll { overflow-x: auto; }
.apidoc__table { width: 100%; border-collapse: collapse; font-size: .84rem; }
.apidoc__table th { text-align: left; background: #0b1f4b; color: #fff; padding: 6px 10px; }
.apidoc__table td { padding: 6px 10px; border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); vertical-align: top; }
.apidoc__list2 { padding-left: 20px; font-size: .88rem; }
code { font-size: .8em; }
@media (max-width: 960px) {
  .apidoc__layout { grid-template-columns: 1fr; }
  .apidoc__toc { display: none; }
  .apidoc__flow li { grid-template-columns: 1fr; }
  .d { display: none; }
  .p { max-width: 100%; }
}
</style>
