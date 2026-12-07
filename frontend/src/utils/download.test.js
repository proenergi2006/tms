import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { downloadBlob } from './download.js'

describe('downloadBlob', () => {
  let createObjectURLSpy
  let revokeObjectURLSpy
  let clickSpy

  beforeEach(() => {
    // jsdom tidak mengimplementasikan URL.createObjectURL/revokeObjectURL —
    // di-stub di sini murni untuk memverifikasi downloadBlob memanggilnya
    // dengan benar (bukan menguji perilaku URL API asli, itu bukan tanggung
    // jawab fungsi ini).
    createObjectURLSpy = vi.fn(() => 'blob:mock-url')
    revokeObjectURLSpy = vi.fn()
    globalThis.URL.createObjectURL = createObjectURLSpy
    globalThis.URL.revokeObjectURL = revokeObjectURLSpy
    clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
  })

  afterEach(() => {
    clickSpy.mockRestore()
  })

  it('creates a temporary anchor, clicks it, then revokes the object URL', () => {
    const blob = new Blob(['isi file'], { type: 'text/plain' })

    downloadBlob(blob, 'laporan.pdf')

    expect(createObjectURLSpy).toHaveBeenCalledWith(blob)
    expect(clickSpy).toHaveBeenCalledOnce()
    expect(revokeObjectURLSpy).toHaveBeenCalledWith('blob:mock-url')
    // Anchor sementara tidak boleh tersisa di DOM setelah selesai.
    expect(document.querySelector('a[download="laporan.pdf"]')).toBeNull()
  })
})
