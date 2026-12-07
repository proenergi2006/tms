// Opsi dasar ApexCharts yang mengikuti tema Vuetify (terang/gelap) — dipakai semua dashboard.
export function baseChart (theme, extra = {}) {
  const colors = theme.current.value.colors

  return {
    chart: { toolbar: { show: false }, foreColor: colors['on-surface'], fontFamily: 'inherit', background: 'transparent', ...extra.chart },
    theme: { mode: theme.current.value.dark ? 'dark' : 'light' },
    grid: { borderColor: `${colors['on-surface']}22`, ...extra.grid },
    tooltip: { theme: theme.current.value.dark ? 'dark' : 'light' },
    legend: { show: false },
    dataLabels: { enabled: false },
  }
}

export const SEVERITY_COLOR = { critical: 'error', high: 'warning', medium: 'info', low: 'default' }
export const PHASE_COLOR = { jalan: '#1E88E5', loading: '#8E24AA', bongkar: '#43A047', idle: '#FB8C00', standby: '#9E9E9E', maintenance: '#546E7A' }

export function pct (value, digits = 0) {
  return value === null || value === undefined ? '—' : `${Number(value).toFixed(digits)}%`
}

export function num (value, digits = 0) {
  return value === null || value === undefined ? '—' : Number(value).toLocaleString('id-ID', { maximumFractionDigits: digits })
}

/** Detik → "m:ss" (mis. 108 → "1:48"); ≥ 1 jam → "5j 32m". */
export function mmss (seconds) {
  if (seconds === null || seconds === undefined) {
    return '—'
  }
  const s = Math.abs(Math.round(seconds))
  if (s >= 3600) {
    return `${Math.floor(s / 3600)}j ${Math.floor((s % 3600) / 60)}m`
  }

  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}
