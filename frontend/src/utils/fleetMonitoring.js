// Ambang "data basi" untuk satu posisi driver — dipakai bersama oleh halaman
// peta (FleetMonitoring.vue) dan badge sidebar (stores/sidebarCounts.js)
// supaya definisinya konsisten di satu tempat. Driver standby TIDAK pernah
// dianggap basi (dia memang tidak punya posisi sama sekali, itu wajar).
export const STALE_POSITION_THRESHOLD_MINUTES = 15

export function isStalePosition (position) {
  if (position.status === 'standby') {
    return false
  }
  if (!position.recorded_at) {
    return true
  }

  const ageMinutes = (Date.now() - new Date(position.recorded_at).getTime()) / 60_000

  return ageMinutes > STALE_POSITION_THRESHOLD_MINUTES
}
