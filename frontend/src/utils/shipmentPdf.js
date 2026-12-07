import { jsPDF } from 'jspdf'
import QRCode from 'qrcode'
import { shipmentApi } from '@/api/shipment'
import logoUrl from '@/assets/logo-proenergi.png'
import templates from '@/data/p2hTemplates.json'
import { formatDateTime, formatDuration } from '@/utils/format'

// "Driver Report" satu trip, SATU LEMBAR A4 — mengikuti desain laporan Pro Energi
// (kotak hitam bergaris, judul bagian di atas kotak). Dibuat di browser dari detail shipment OSPOD.
// Bahasa label mengikuti desain (Inggris) + isian Indonesia; bukan ikut pilihan bahasa layar.
// Hanya menampilkan data yang memang ada di sistem; yang belum ada ditulis "-", tidak dikarang.

const BLACK = [0, 0, 0]
const NAVY = [11, 31, 75]
const ORANGE = [255, 122, 0]
const GREEN = [22, 163, 74]
const AMBER = [217, 119, 6]
const RED = [217, 74, 43]
const INK = [20, 20, 20]
const MUTED = [110, 110, 110]
const GRID = [190, 190, 190]
const HEAD = [232, 238, 249]
const YELLOW = [255, 255, 0]

function dash (v) {
  return v == null || v === '' ? '-' : String(v)
}
function num (v) {
  return v == null || Number.isNaN(Number(v)) ? '-' : Number(v).toLocaleString('id-ID')
}
function dm (v) {
  if (!v) {
    return '-'
  }
  const d = new Date(v)
  if (Number.isNaN(d.getTime())) {
    return '-'
  }
  const mon = d.toLocaleString('en-GB', { month: 'short' })
  return `${d.getDate()} ${mon} : ${String(d.getHours()).padStart(2, '0')}.${String(d.getMinutes()).padStart(2, '0')}`
}
function hm (v) {
  if (!v) {
    return null
  }
  const d = new Date(v)
  return Number.isNaN(d.getTime()) ? null : `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
}

// Gambar diambil lewat backend TMS (shipmentApi.media), bukan langsung dari OSPOD — lihat ShipmentService::media.
function blobToDataUrl (blob) {
  return new Promise(resolve => {
    const r = new FileReader()
    r.addEventListener('load', () => resolve(r.result))
    r.addEventListener('error', () => resolve(null))
    r.readAsDataURL(blob)
  })
}

function imgSize (dataUrl) {
  return new Promise(resolve => {
    const i = new Image()
    i.addEventListener('load', () => resolve({ w: i.naturalWidth, h: i.naturalHeight }))
    i.addEventListener('error', () => resolve(null))
    i.src = dataUrl
  })
}

async function withSize (data) {
  const sz = data ? await imgSize(data) : null
  return data && sz ? { data, ...sz } : null
}

async function browserLoadImage (url, idDsd) {
  try {
    const { data: blob } = await shipmentApi.media(idDsd, new URL(url).pathname)
    return await withSize(await blobToDataUrl(blob))
  } catch {
    return null
  }
}

async function browserLoadLogo () {
  try {
    const res = await fetch(logoUrl)
    return await withSize(await blobToDataUrl(await res.blob()))
  } catch {
    return null
  }
}

function p2hSummary (c) {
  if (!c) {
    return null
  }
  const tpl = templates.find(x => x.id === c.tipe_template)
  const items = c.detail?.items ?? {}
  const label = {}
  for (const sec of [...(tpl?.body ?? []), ...(tpl?.kelengkapan ?? [])]) {
    for (const it of sec.items) {
      for (const lf of (it.sub?.length ? it.sub : [it])) {
        label[lf.code] = lf.label
      }
    }
  }
  const bad = Object.entries(items).filter(([, v]) => v?.s === 'x' || v?.s === 'o')
  const ok = c.detail ? bad.length === 0 : Boolean(c.dokumen_lengkap && c.segel_sesuai && c.kendaraan_siap)
  const notes = bad.map(([code, v]) => `${label[code] ?? code}${v.c ? ` - ${v.c}` : ''}`)
  if (!c.detail) {
    if (!c.dokumen_lengkap) {
      notes.push('Dokumen tidak lengkap')
    }
    if (!c.segel_sesuai) {
      notes.push('Segel tidak sesuai')
    }
    if (!c.kendaraan_siap) {
      notes.push('Kendaraan tidak siap')
    }
  }
  return { ok, notes, odometer: c.odometer }
}

// Skor perilaku INDIKATIF dari data trip ini (bukan skor resmi Penilaian Driver): 100 dikurangi
// poin per ngebut/rem-gas kasar/berhenti lama/istirahat kurang. Null bila tidak ada data perilaku.
function behaviorScore (p) {
  if (!p) {
    return null
  }
  const harsh = p.harsh_driving_events?.length ?? 0
  const stops = p.stops?.length ?? 0
  const pen = (p.speeding_episode_count ?? 0) * 8 + harsh * 4 + stops * 3 + (p.is_insufficient_rest ? 10 : 0)
  return Math.max(0, 100 - pen)
}

function gaugeColor (t) {
  const stops = [[217, 60, 40], [247, 150, 30], [250, 215, 40], [110, 200, 60]]
  const f = Math.min(Math.max(t, 0), 1) * (stops.length - 1)
  const i = Math.min(Math.floor(f), stops.length - 2)
  const k = f - i
  return stops[i].map((c, j) => Math.round(c + (stops[i + 1][j] - c) * k))
}

function drawGauge (doc, cx, cy, value) {
  const R = 20
  const r = 12.5
  const step = 4
  for (let a = 180; a < 360; a += step) {
    const a2 = a + step
    const c = gaugeColor((a - 180) / 180)
    doc.setFillColor(...c)
    doc.setDrawColor(...c)
    doc.setLineWidth(0.1)
    const p = ang => [[cx + R * Math.cos(ang * Math.PI / 180), cy + R * Math.sin(ang * Math.PI / 180)], [cx + r * Math.cos(ang * Math.PI / 180), cy + r * Math.sin(ang * Math.PI / 180)]]
    const [o1, i1] = p(a)
    const [o2, i2] = p(a2)
    doc.triangle(o1[0], o1[1], o2[0], o2[1], i1[0], i1[1], 'FD')
    doc.triangle(o2[0], o2[1], i2[0], i2[1], i1[0], i1[1], 'FD')
  }
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(6.5)
  doc.setTextColor(...MUTED)
  doc.text('LOW', cx - R, cy + 3.5)
  doc.text('EXCELLENT', cx + R, cy + 3.5, { align: 'right' })
  if (value != null) {
    const ang = (180 + value * 1.8) * Math.PI / 180
    doc.setDrawColor(...INK)
    doc.setLineWidth(0.4)
    doc.line(cx, cy, cx + (R - 3) * Math.cos(ang), cy + (R - 3) * Math.sin(ang))
    doc.setFillColor(...INK)
    doc.circle(cx, cy, 1.3, 'F')
  }
  doc.setFontSize(18)
  let sc = INK
  if (value != null) {
    sc = value >= 80 ? GREEN : (value >= 60 ? AMBER : RED)
  }
  doc.setTextColor(...sc)
  doc.text(value == null ? '-' : String(value), cx, cy + 9, { align: 'center' })
  doc.setLineWidth(0.2)
}

// Radar 5 sumbu (0..1, makin luar makin buruk) di dalam kotak x,y,w,h.
function drawRadar (doc, x, y, size, axes) {
  const cx = x + size / 2
  const cy = y + size / 2
  const R = size / 2 - 3
  const n = axes.length
  const pt = (i, k) => {
    const a = -Math.PI / 2 + i * 2 * Math.PI / n
    return [cx + R * k * Math.cos(a), cy + R * k * Math.sin(a)]
  }
  doc.setDrawColor(...GRID)
  doc.setLineWidth(0.2)
  for (const k of [0.25, 0.5, 0.75, 1]) {
    for (let i = 0; i < n; i++) {
      const [x1, y1] = pt(i, k)
      const [x2, y2] = pt((i + 1) % n, k)
      doc.line(x1, y1, x2, y2)
    }
  }
  for (let i = 0; i < n; i++) {
    const [x1, y1] = pt(i, 1)
    doc.line(cx, cy, x1, y1)
  }
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(5.5)
  doc.setTextColor(...MUTED)
  for (const [i, ax] of axes.entries()) {
    const [lx, ly] = pt(i, 1.18)
    doc.text(ax.label, lx, ly + 1, { align: 'center' })
  }
  doc.setDrawColor(220, 90, 40)
  doc.setLineWidth(0.5)
  for (let i = 0; i < n; i++) {
    const [x1, y1] = pt(i, Math.max(axes[i].v, 0.04))
    const [x2, y2] = pt((i + 1) % n, Math.max(axes[(i + 1) % n].v, 0.04))
    doc.line(x1, y1, x2, y2)
  }
  doc.setLineWidth(0.2)
}

function drawQr (doc, text, x, y, size) {
  try {
    const qr = QRCode.create(text, { errorCorrectionLevel: 'M' })
    const n = qr.modules.size
    const cell = size / n
    doc.setFillColor(...BLACK)
    for (let r = 0; r < n; r++) {
      for (let c = 0; c < n; c++) {
        if (qr.modules.get(r, c)) {
          doc.rect(x + c * cell, y + r * cell, cell + 0.05, cell + 0.05, 'F')
        }
      }
    }
  } catch {
    // QR gagal dibuat: biarkan kotak kosong.
  }
}

function put (doc, text, x, y, { b = false, size = 9, color = INK, align = 'left' } = {}) {
  doc.setFont('helvetica', b ? 'bold' : 'normal')
  doc.setFontSize(size)
  doc.setTextColor(...color)
  doc.text(String(text), x, y, { align })
}

function frame (doc, x, y, w, h, lw = 0.5) {
  doc.setDrawColor(...NAVY)
  doc.setLineWidth(lw)
  doc.roundedRect(x, y, w, h, 1.6, 1.6)
  doc.setLineWidth(0.2)
}

function pill (doc, text, x, y, color) {
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(7.5)
  const w = doc.getTextWidth(text) + 5
  doc.setFillColor(...color)
  doc.roundedRect(x, y - 3.4, w, 5, 2.5, 2.5, 'F')
  doc.setTextColor(255, 255, 255)
  doc.text(text, x + 2.5, y + 0.1)
}

function highlight (doc, x, y, w, h) {
  doc.setFillColor(...YELLOW)
  doc.rect(x, y, w, h, 'F')
}

function title (doc, text, x, y) {
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(9)
  const w = doc.getTextWidth(text) + 7
  doc.setFillColor(...NAVY)
  doc.roundedRect(x, y - 3.6, w, 5.4, 1.2, 1.2, 'F')
  doc.setFillColor(...ORANGE)
  doc.rect(x, y - 3.6, 1.4, 5.4, 'F')
  doc.setTextColor(255, 255, 255)
  doc.text(text, x + 3.6, y)
}

// Gambar proporsional di tengah kotak; bila tidak ada, tulis keterangan.
function fit (doc, img, x, y, w, h, empty = '') {
  if (img) {
    const r = Math.min(w / img.w, h / img.h)
    const iw = img.w * r
    const ih = img.h * r
    try {
      doc.addImage(img.data, img.data.startsWith('data:image/png') ? 'PNG' : 'JPEG', x + (w - iw) / 2, y + (h - ih) / 2, iw, ih)
      return
    } catch {
      // jatuh ke keterangan kosong
    }
  }
  if (empty) {
    put(doc, empty, x + w / 2, y + h / 2, { size: 7, color: MUTED, align: 'center' })
  }
}

const W = 210
const M = 10
const CW = W - 2 * M
const HALF = CW / 2

function derive (s) {
  const p = s.perilaku
  const events = p?.harsh_driving_events ?? []
  return {
    p,
    dur: s.durasi_menit ?? {},
    steps: s.progress_lengkap ?? s.progress ?? [],
    harsh: events.length,
    accel: events.filter(e => e.type === 'akselerasi').length,
    brake: events.filter(e => e.type === 'pengereman').length,
    stops: p?.stops?.length ?? 0,
    speeding: p?.speeding_episode_count ?? 0,
    score: behaviorScore(p),
    p2hB: p2hSummary(s.pretrip_checklist),
    p2hP: p2hSummary(s.p2h_pulang),
  }
}

function labelValue (doc, rows, x, y, pitch, { vx, size = 9, bold = false, max = 60 }) {
  for (const [i, [k, v, color]] of rows.entries()) {
    put(doc, k, x, y + i * pitch, { b: true, size, color: NAVY })
    put(doc, `: ${doc.splitTextToSize(String(v), max)[0]}`, vx, y + i * pitch, { size, b: bold || Boolean(color), color: color ?? INK })
  }
}

// Watermark logo besar & sangat tipis di tengah halaman; digambar paling awal supaya isi laporan tetap di atasnya.
function drawWatermark (doc, logo) {
  try {
    const w = 150
    const h = w * logo.h / logo.w
    doc.setGState(new doc.GState({ opacity: 0.07 }))
    doc.addImage(logo.data, 'PNG', (W - w) / 2, 150 - h / 2, w, h)
    doc.setGState(new doc.GState({ opacity: 1 }))
  } catch {
    // tanpa watermark
  }
}

async function drawHeader (c) {
  const { doc, s, load, loadLogo } = c
  doc.setFillColor(...NAVY)
  doc.rect(0, 0, W, 4, 'F')
  doc.setFillColor(...ORANGE)
  doc.rect(0, 4, W, 1.2, 'F')
  put(doc, 'DRIVER REPORT', M, 21, { b: true, size: 28, color: NAVY })
  doc.setFillColor(...ORANGE)
  doc.rect(M, 24, 24, 1, 'F')
  const logo = await loadLogo()
  if (logo) {
    drawWatermark(doc, logo)
    const lw = Math.min(18 * logo.w / logo.h, 40)
    try {
      doc.addImage(logo.data, 'PNG', W - M - lw, 7, lw, lw * logo.h / logo.w)
    } catch {
      // tanpa logo
    }
  }
  const y = 33
  const date = s.tanggal_loading ? new Date(s.tanggal_loading).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) : '-'
  labelValue(doc, [['Date', date], ['Driver', dash(s.driver?.nama)], ['Plate Number', dash(s.kendaraan)], ['Qty', num(s.volume_muatan_liter)], ['Customer', dash(s.customer)], ['Source', dash(s.lokasi_muat?.nama)]], M, y + 6, 5.8, { vx: M + 30, size: 9.5, max: 62 })
  const bx = 98
  const bw = W - M - bx
  const bh = 38
  frame(doc, bx, y, bw, bh)
  const gw = 52
  const pw = (bw - gw) / 2
  doc.setLineWidth(0.4)
  doc.line(bx + gw, y, bx + gw, y + bh)
  doc.line(bx + gw + pw, y, bx + gw + pw, y + bh)
  doc.setLineWidth(0.2)
  drawGauge(doc, bx + gw / 2, y + 22, c.score)
  put(doc, 'Score', bx + gw / 2, y + bh - 2, { b: true, size: 9, align: 'center' })
  for (const [i, [jenis, label]] of [['selfie_berangkat', 'Photo In'], ['selfie_pulang', 'Photo Out']].entries()) {
    const x = bx + gw + i * pw
    fit(doc, await load(c.foto(jenis)), x + 2, y + 2, pw - 4, bh - 10, 'Belum ada foto')
    put(doc, label, x + pw / 2, y + bh - 2, { b: true, size: 9, align: 'center' })
  }
  return y + bh + 4
}

function drawTimeSheet (c, y) {
  const { doc, s, dur, at } = c
  const h = 32
  frame(doc, M, y, CW, h)
  put(doc, 'Time Sheet', M + 1.5, y + 4.5, { b: true, size: 9.5 })
  const sla = s.sla ?? {}
  let summary = '-'
  if (sla.terlambat_tiba) {
    summary = 'Late'
  } else if (sla.aktual_tiba || at('tiba_customer')) {
    summary = 'On Time'
  }
  const dd = v => (v == null ? '-' : formatDuration(v))
  labelValue(doc, [['ETL', hm(sla.estimasi_loading) ?? '-'], ['ETA', hm(sla.estimasi_tiba) ?? '-']], M + 1.5, y + 10, 5.2, { vx: M + 30 })
  labelValue(doc, [['Summary', summary], ['Lead Time', dd(dur.total)]], M + 80, y + 10, 5.2, { vx: M + 103 })
  labelValue(doc, [['Loading', dd(dur.muat)], ['Discharge', dd(dur.bongkar)]], M + 138, y + 10, 5.2, { vx: M + 160 })
  const cols = [['Job Task', s.tgl_dibuat ?? s.created_at], ['Exit Pool', at('mulai')], ['Loading', at('mulai_loading')], ['Arrival', at('tiba_customer')], ['Completed', at('selesai')], ['In Pool', at('sampai_pool')]]
  const ty = y + 19
  const lab = 28
  const cw = (CW - lab) / cols.length
  doc.setFillColor(...HEAD)
  doc.rect(M + lab, ty, CW - lab, 6.5, 'F')
  doc.setDrawColor(...GRID)
  doc.line(M, ty, M + CW, ty)
  doc.line(M, ty + 6.5, M + CW, ty + 6.5)
  doc.line(M + lab, ty, M + lab, y + h)
  put(doc, 'Date & Time', M + lab / 2, ty + 10.2, { b: true, size: 9, align: 'center' })
  for (const [i, [k, v]] of cols.entries()) {
    const x = M + lab + i * cw
    doc.line(x, ty, x, y + h)
    put(doc, k, x + cw / 2, ty + 4.5, { b: true, size: 8.5, align: 'center' })
    put(doc, dm(v), x + cw / 2, ty + 10.2, { size: 8.5, align: 'center' })
  }
  return y + h + 7
}

function drawBehavior (c, y) {
  const { doc, s, p } = c
  title(doc, 'Driving Behavior', M, y + 1)
  title(doc, 'Good Receive', M + HALF, y + 1)
  y += 3
  const h = 40
  frame(doc, M, y, CW, h)
  doc.setLineWidth(0.4)
  doc.line(M + HALF, y, M + HALF, y + h)
  doc.setLineWidth(0.2)
  const sc = n => Math.min(n / 5, 1)
  drawRadar(doc, M + 3, y + 3, 34, [
    { label: 'Speeding', v: sc(c.speeding) }, { label: 'Accel', v: sc(c.accel) }, { label: 'Braking', v: sc(c.brake) },
    { label: 'Stops', v: sc(c.stops) }, { label: 'Rest', v: p?.is_insufficient_rest ? 1 : 0 },
  ])
  let night = '-'
  if (p) {
    night = p.is_night_driving ? 'Yes' : 'No'
  }
  labelValue(doc, [
    ['Speeding Episode', c.speeding, c.speeding > 0 ? RED : GREEN], ['Harsh Acceleration', c.accel, c.accel > 0 ? RED : GREEN], ['Harsh Braking', c.brake, c.brake > 0 ? RED : GREEN], ['Long Stops', c.stops, c.stops > 0 ? RED : GREEN],
    ['Rest Before Shift', p?.rest_hours_before_shift == null ? '-' : `${p.rest_hours_before_shift} h`],
    ['Total Km', dash(s.jarak_tempuh_km)], ['Night Driving', night],
  ], M + 44, y + 6.5, 4.9, { vx: M + 80, size: 8.5, bold: true })
  const bl = s.volume_muatan_liter
  const ar = s.realisasi_volume_liter
  const loss = bl != null && ar != null ? Number(bl) - Number(ar) : null
  const pct = loss != null && Number(bl) !== 0 ? `${(Math.abs(loss) / Number(bl) * 100).toFixed(2)}%` : '-'
  const gx = M + HALF + 1.5
  if (loss) {
    highlight(doc, gx + 28, y + 5.5 + 2 * 4.6 - 3.6, 40, 9.2)
  }
  labelValue(doc, [
    ['BL', num(bl)], ['AR', num(ar)], ['Losses', loss == null ? '-' : num(loss)], ['%', pct],
    ['Product', s.produk ? `${dash(s.produk.jenis)}${s.produk.merk ? ` (${s.produk.merk})` : ''}` : '-'],
    ['Seal No.', dash(s.segel?.nomor)], ['Receiver', dash(s.tanda_tangan?.nama_penerima)], ['Destination', dash(s.lokasi_bongkar?.nama)],
  ], gx, y + 5.5, 4.6, { vx: gx + 28, size: 8.5, max: 58 })
  return y + h + 8
}

function wrapped (doc, items, x, y, maxY, width) {
  let cy = y
  for (const t of items) {
    for (const ln of doc.splitTextToSize(t, width).slice(0, 2)) {
      if (cy < maxY) {
        put(doc, ln, x, cy, { size: 8 })
      }
      cy += 3.8
    }
  }
}

function unsafeNotes (c) {
  const { s, p } = c
  const list = []
  const add = (cond, text) => {
    if (cond) {
      list.push(text)
    }
  }
  add(p?.is_night_driving, 'Mengemudi malam hari')
  add(p?.is_insufficient_rest, 'Istirahat sebelum shift kurang')
  add(c.speeding > 0, `Ngebut ${c.speeding} episode`)
  add(c.harsh > 0, `Rem/gas kasar ${c.harsh} kali`)
  add(c.stops > 0, `Berhenti lama ${c.stops} kali`)
  add(p?.catatan_driver ?? s.catatan_driver, `Catatan driver: ${p?.catatan_driver ?? s.catatan_driver}`)
  add(s.catatan, `Catatan: ${s.catatan}`)
  return list
}

async function drawFleet (c, y) {
  const { doc, s, load } = c
  title(doc, 'Fleet Condition', M, y)
  title(doc, 'Unsafe Condition', M + HALF, y)
  y += 2
  const h = 36
  frame(doc, M, y, CW, h)
  doc.setLineWidth(0.4)
  doc.line(M + HALF, y, M + HALF, y + h)
  doc.setLineWidth(0.2)
  fit(doc, await load(c.firstOf('kendaraan_tiba', 'meter_akhir')), M + 2, y + 2, 38, h - 4, 'Belum ada foto')
  const stat = x => {
    if (!x) {
      return '-'
    }
    return x.ok ? 'Good' : 'Attention'
  }
  for (const [i, [k, x]] of [['P2H Departure', c.p2hB], ['P2H Return', c.p2hP]].entries()) {
    const ry = y + 6 + i * 5.2
    put(doc, k, M + 42, ry, { b: true, size: 8.5 })
    if (x) {
      pill(doc, stat(x), M + 68, ry, x.ok ? GREEN : AMBER)
    } else {
      put(doc, ': -', M + 68, ry, { size: 8.5 })
    }
  }
  const odo = s.pretrip_checklist?.odometer
  put(doc, 'Odometer', M + 42, y + 16.4, { b: true, size: 8.5 })
  put(doc, `: ${odo == null ? '-' : `${num(odo)} km`}`, M + 68, y + 16.4, { size: 8.5 })
  put(doc, 'Note', M + 42, y + 22.5, { b: true, size: 8.5 })
  const notes = [...(c.p2hB?.notes ?? []), ...(c.p2hP?.notes ?? [])].slice(0, 3).map((t, i) => `${i + 1}. ${t}`)
  wrapped(doc, notes.length > 0 ? notes : ['-'], M + 42, y + 26.5, y + h - 1, 50)
  const ux = M + HALF + 3
  put(doc, 'Note', ux, y + 6, { b: true, size: 8.5 })
  const un = unsafeNotes(c)
  wrapped(doc, un.length > 0 ? un.map((t, i) => `${i + 1}. ${t}`) : ['Tidak ada kondisi tidak aman tercatat'], ux, y + 10.5, y + h - 1, HALF - 8)
  return y + h + 4
}

function drawTravel (c, y) {
  const { doc, s, dur } = c
  const h = 14
  frame(doc, M, y, CW, h)
  const status = s.status_detail ?? s.status
  const trav = [
    ['Total Km', dash(s.jarak_tempuh_km)],
    ['Max Route Deviation', s.rute_deviasi_maks_km == null ? '-' : `${s.rute_deviasi_maks_km} km`],
    ['Trip Duration', dur.total == null ? '-' : formatDuration(dur.total)],
    ['Status', dash(({ selesai: 'Delivered', sampai_pool: 'In Pool' })[status] ?? status)],
  ]
  const tw = CW / trav.length
  for (const [i, [k, v]] of trav.entries()) {
    const x = M + i * tw
    if (i > 0) {
      doc.setDrawColor(...GRID)
      doc.line(x, y + 2, x, y + h - 2)
    }
    put(doc, k, x + 2, y + 5.2, { size: 8, color: MUTED })
    put(doc, v, x + 2, y + 10.8, { b: true, size: 10, color: NAVY })
  }
  return y + h + 4
}

async function drawBottom (c, y) {
  const { doc, s, load } = c
  const h = 54
  frame(doc, M, y, CW, h)
  const bw = CW / 4
  doc.setLineWidth(0.4)
  for (let i = 1; i < 4; i++) {
    doc.line(M + i * bw, y, M + i * bw, y + h)
  }
  doc.setLineWidth(0.2)
  const sig = s.tanda_tangan ? await load({ url: s.tanda_tangan.url }) : null
  const cells = [
    ['POD', sig, s.tanda_tangan ? 'Belum dapat dimuat' : 'Belum ada tanda tangan'],
    ['Delivery Note', await load(c.foto('surat_jalan')), 'Belum ada foto'],
    ['Picture', await load(c.firstOf('bongkaran', 'sampel', 'segel', 'kendaraan_tiba')), 'Belum ada foto'],
  ]
  for (const [i, [label, img, empty]] of cells.entries()) {
    const x = M + i * bw
    fit(doc, img, x + 2, y + 2, bw - 4, h - 11, empty)
    put(doc, label, x + bw / 2, y + h - 2.5, { b: true, size: 9.5, align: 'center' })
  }
  const qx = M + 3 * bw
  drawQr(doc, `DO:${dash(s.nomor_do)}|SPJ:${dash(s.no_spj)}|ID:${s.id_dsd}`, qx + (bw - 38) / 2, y + 3, 38)
  put(doc, 'Barcode', qx + bw / 2, y + h - 2.5, { b: true, size: 9.5, align: 'center' })
  return y + h
}

// `loadImage`/`loadLogo` bisa diganti (mis. di tes) — default mengambil lewat backend TMS / aset aplikasi.
export async function buildShipmentPdf (s, { loadImage = browserLoadImage, loadLogo = browserLoadLogo } = {}) {
  const doc = new jsPDF({ unit: 'mm', format: 'a4' })
  const cache = new Map()
  const load = async f => {
    if (!f) {
      return null
    }
    if (!cache.has(f.url)) {
      cache.set(f.url, await loadImage(f.url, s.id_dsd))
    }
    return cache.get(f.url)
  }
  const foto = jenis => (s.foto ?? []).find(f => f.jenis_foto === jenis)
  const c = {
    doc, s, load, loadLogo, foto,
    firstOf: (...jenis) => jenis.map(j => foto(j)).find(Boolean),
    at: status => (s.progress_lengkap ?? s.progress ?? []).find(x => x.status === status)?.waktu,
    ...derive(s),
  }
  let y = await drawHeader(c)
  y = drawTimeSheet(c, y)
  y = drawBehavior(c, y)
  y = await drawFleet(c, y)
  y = drawTravel(c, y)
  await drawBottom(c, y)
  doc.setFillColor(...ORANGE)
  doc.rect(M, 287.5, CW, 0.6, 'F')
  put(doc, `DO ${dash(s.nomor_do)}  •  SPJ ${dash(s.no_spj)}  •  dicetak ${formatDateTime(new Date().toISOString())} dari TMS Pro Energi`, M, 291, { size: 7.5, color: MUTED })
  put(doc, 'Score = indikatif dari perilaku trip ini (bukan skor resmi)', W - M, 291, { size: 7.5, color: MUTED, align: 'right' })
  return doc
}

export async function downloadShipmentPdf (shipment) {
  const doc = await buildShipmentPdf(shipment)
  doc.save(`POD-${String(shipment.nomor_do ?? shipment.id_dsd).replace(/[^\w.-]+/g, '_')}.pdf`)
}
