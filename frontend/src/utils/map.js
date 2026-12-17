import L from 'leaflet'

// Peta dasar & ikon unit yang dipakai semua peta monitoring.
const sessions = new Map()

// Google Map Tiles API butuh "session token" sekali per key.
function googleSession (key) {
  if (!sessions.has(key)) {
    sessions.set(key, fetch(`https://tile.googleapis.com/v1/createSession?key=${key}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ mapType: 'roadmap', language: 'id-ID', region: 'ID' }),
    }).then(r => (r.ok ? r.json() : Promise.reject(new Error(`Google Maps ${r.status}`)))).then(j => j.session))
  }

  return sessions.get(key)
}

function addOsm (map) {
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap', maxZoom: 19 }).addTo(map)
}

// Google Maps bila key tersedia; jatuh ke OpenStreetMap bila kosong atau ditolak Google.
export async function addBaseLayer (map, googleKey) {
  if (!googleKey) {
    addOsm(map)

    return
  }

  try {
    const session = await googleSession(googleKey)
    if (!map._container?.isConnected) {
      return
    } // peta sudah ditutup selagi menunggu
    L.tileLayer(`https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session=${session}&key=${googleKey}`, { attribution: '<strong>Google</strong> · Map data &copy; Google', maxZoom: 21 }).addTo(map)
  } catch (error) {
    console.warn('Google Maps tidak bisa dimuat, memakai OpenStreetMap.', error)
    sessions.delete(googleKey)
    if (map._container?.isConnected) {
      addOsm(map)
    }
  }
}

// Ikon truk bulat; warna = fase unit, cincin merah = ada alert kritis.
export function vehicleIcon (color, critical = false) {
  const size = critical ? 34 : 28

  return L.divIcon({
    className: '',
    iconSize: [size, size],
    iconAnchor: [size / 2, size / 2],
    popupAnchor: [0, -size / 2],
    html: `<div style="width:${size}px;height:${size}px;box-sizing:border-box;border-radius:50%;background:${color ?? '#1E88E5'};border:${critical ? '3px solid #D32F2F' : '2px solid #fff'};box-shadow:0 1px 4px rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center"><i class="mdi mdi-tanker-truck" style="color:#fff;font-size:${size * 0.6}px;line-height:1"></i></div>`,
  })
}

// Geofence McEasy (lingkaran/poligon) — warna toska supaya beda dari geofence TMS (abu-abu).
export function drawMcEasyGeofences (layer, items) {
  for (const g of items ?? []) {
    const style = { color: '#00897B', weight: 1.5, dashArray: '6 4', fillOpacity: 0.08 }
    const shape = g.type === 'circle'
      ? L.circle([g.lat, g.lng], { radius: g.radius_m, ...style })
      : L.polygon(g.points, style)
    shape.bindTooltip(`${g.name} (McEasy)`).addTo(layer)
  }
}
