// Helper tampilan Penilaian Driver — warna grade/skor & opsi periode.
export const GRADE_COLOR = { A: 'success', B: 'info', C: 'warning', D: 'orange', E: 'error' }
export const CATEGORIES = ['safety', 'behavior', 'sop', 'efficiency']

export function gradeColor (grade) {
  return GRADE_COLOR[grade] ?? 'default'
}

export function scoreColor (score) {
  if (score === null || score === undefined) {
    return 'default'
  }
  if (score >= 90) {
    return 'success'
  }
  if (score >= 80) {
    return 'info'
  }
  if (score >= 70) {
    return 'warning'
  }
  if (score >= 60) {
    return 'orange'
  }

  return 'error'
}

export function formatScore (score) {
  return score === null || score === undefined ? '-' : Number(score).toFixed(1)
}

/** 12 bulan terakhir (terbaru dulu) sebagai [{ value: 'YYYY-MM', title: 'November 2026' }]. */
export function periodOptions (locale, count = 12) {
  const now = new Date()

  return Array.from({ length: count }, (_, i) => {
    const date = new Date(now.getFullYear(), now.getMonth() - i, 1)
    const value = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`

    return { value, title: date.toLocaleDateString(locale === 'id' ? 'id-ID' : 'en-US', { month: 'long', year: 'numeric' }) }
  })
}

export function mapsLink (latitude, longitude) {
  return latitude && longitude ? `https://www.openstreetmap.org/?mlat=${latitude}&mlon=${longitude}#map=16/${latitude}/${longitude}` : null
}
