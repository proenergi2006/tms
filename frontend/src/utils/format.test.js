import { describe, expect, it } from 'vitest'
import { formatCurrency, formatDate, formatDateTime, formatDuration } from './format.js'

// Angka nol dipakai sebagai referensi karakter spasi yang SUNGGUH dipakai
// Intl.NumberFormat('id-ID', {style:'currency'}) di runtime ini (non-breaking
// space vs spasi biasa berbeda antar versi ICU) — daripada menebak literal
// karakternya di string test, ambil langsung dari API yang sama.
const rpZero = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(0)
const currencySpace = rpZero.replace('Rp', '').replace('0', '')

describe('formatCurrency', () => {
  it('formats a number as IDR without decimals', () => {
    expect(formatCurrency(1_500_000)).toBe(`Rp${currencySpace}1.500.000`)
  })

  it('defaults null/undefined to 0', () => {
    expect(formatCurrency(null)).toBe(rpZero)
    expect(formatCurrency(undefined)).toBe(rpZero)
  })
})

describe('formatDate', () => {
  it('returns "-" for null/undefined', () => {
    expect(formatDate(null)).toBe('-')
    expect(formatDate(undefined)).toBe('-')
  })

  it('formats an ISO date string in Indonesian locale', () => {
    expect(formatDate('2026-09-11')).toBe('11 Sep 2026')
  })
})

describe('formatDateTime', () => {
  it('returns "-" for null/undefined', () => {
    expect(formatDateTime(null)).toBe('-')
  })

  it('includes the year and a HH:MM time', () => {
    const result = formatDateTime('2026-09-11T08:30:00Z')
    expect(result).toContain('2026')
    expect(result).toMatch(/\d{2}[.:]\d{2}/)
  })
})

describe('formatDuration', () => {
  it('returns "-" for null/undefined', () => {
    expect(formatDuration(null)).toBe('-')
    expect(formatDuration(undefined)).toBe('-')
  })

  it('shows only minutes when under an hour', () => {
    expect(formatDuration(45)).toBe('45m')
  })

  it('shows hours and minutes when both are non-zero', () => {
    expect(formatDuration(125)).toBe('2j 5m')
  })

  it('shows days, hours, and minutes for multi-day durations', () => {
    // 1 hari 2 jam 5 menit = 1440 + 120 + 5 = 1565 menit
    expect(formatDuration(1565)).toBe('1h 2j 5m')
  })

  it('shows 0m for exactly zero minutes', () => {
    expect(formatDuration(0)).toBe('0m')
  })

  it('rounds fractional minutes up into the next hour when it crosses 60', () => {
    // 59.6 dibulatkan ke 60 menit = 1 jam 0 menit -> "1j" (bukan "1m").
    expect(formatDuration(59.6)).toBe('1j')
  })
})
