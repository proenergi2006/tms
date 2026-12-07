import { describe, expect, it, vi } from 'vitest'

vi.mock('@/api/shipment', () => ({ shipmentApi: {} }))

const { buildShipmentPdf } = await import('./shipmentPdf')

const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='

describe('buildShipmentPdf', () => {
  it('membuat PDF dari trip minimal tanpa foto/P2H', async () => {
    const doc = await buildShipmentPdf({ id_dsd: 1, nomor_do: 'DO-1', status: 'open' }, { loadImage: () => null, loadLogo: () => null })
    expect(doc.getNumberOfPages()).toBe(1)
  })

  it('memuat foto selfie & bukti dan tetap jalan bila satu gambar gagal dimuat', async () => {
    const loadImage = vi.fn(url => (url.includes('rusak') ? null : { data: PNG, w: 1, h: 1 }))
    const s = {
      id_dsd: 2, nomor_do: 'DO-2', status_detail: 'selesai',
      foto: [
        { jenis_foto: 'selfie_berangkat', url: 'http://x/storage/pod_photos/a.png', taken_at: '2026-11-03T06:00:00', lokasi_valid: true },
        { jenis_foto: 'selfie_pulang', url: 'http://x/storage/pod_photos/rusak.png', lokasi_valid: false, jarak_dari_tujuan_meter: 500 },
        { jenis_foto: 'segel', url: 'http://x/storage/pod_photos/b.png' },
      ],
    }
    const doc = await buildShipmentPdf(s, { loadImage, loadLogo: () => null })
    expect(loadImage).toHaveBeenCalledTimes(3)
    expect(doc.getNumberOfPages()).toBeGreaterThanOrEqual(1)
  })

  it('tetap satu lembar dengan data lengkap', async () => {
    const img = { data: PNG, w: 4, h: 3 }
    const mk = jenis => ({ jenis_foto: jenis, url: `http://x/storage/pod_photos/${jenis}.png` })
    const s = {
      id_dsd: 3, nomor_do: 'DO-3', no_spj: 'SPJ-3', status_detail: 'sampai_pool', customer: 'PT Contoh', kendaraan: 'B 1234 XY',
      tanggal_loading: '2026-11-03', volume_muatan_liter: 10_000, realisasi_volume_liter: 9980, jarak_tempuh_km: 132, rute_deviasi_maks_km: 1.2,
      driver: { nama: 'BAMBANG' }, lokasi_muat: { nama: 'Terminal A' }, lokasi_bongkar: { nama: 'Site B' }, produk: { jenis: 'Solar' }, segel: { nomor: 'S-1' },
      sla: { estimasi_loading: '2026-11-03T07:00:00', estimasi_tiba: '2026-11-03T09:00:00', aktual_tiba: '2026-11-03T08:45:00' },
      durasi_menit: { total: 380, muat: 30, bongkar: 55 },
      progress_lengkap: [{ status: 'mulai', waktu: '2026-11-03T06:00:00' }, { status: 'selesai', waktu: '2026-11-03T10:45:00' }],
      perilaku: { harsh_driving_events: [{ type: 'akselerasi' }, { type: 'pengereman' }], stops: [{}], speeding_episode_count: 2, rest_hours_before_shift: 9, catatan_driver: 'Jalan licin' },
      pretrip_checklist: { dokumen_lengkap: true, segel_sesuai: true, kendaraan_siap: false, odometer: 1000 },
      tanda_tangan: { url: 'http://x/storage/pod_photos/ttd.png', nama_penerima: 'Budi' },
      foto: ['selfie_berangkat', 'selfie_pulang', 'surat_jalan', 'bongkaran', 'kendaraan_tiba'].map(j => mk(j)),
    }
    const doc = await buildShipmentPdf(s, { loadImage: () => img, loadLogo: () => img })
    expect(doc.getNumberOfPages()).toBe(1)
    if (process.env.PDF_OUT) {
      const { writeFileSync } = await import('node:fs')
      writeFileSync(process.env.PDF_OUT, Buffer.from(doc.output('arraybuffer')))
    }
  })
})
