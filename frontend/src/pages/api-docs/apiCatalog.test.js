import { describe, expect, it } from 'vitest'
import { countEndpoints, EVENT_CODES, GROUPS, MESSAGE_KINDS, SYSTEMS } from './apiCatalog'

describe('apiCatalog', () => {
  it('setiap grup valid dan tidak ada endpoint ganda', () => {
    const ids = new Set()
    for (const g of GROUPS) {
      expect(SYSTEMS[g.system]).toBeDefined()
      expect(ids.has(g.id)).toBe(false)
      ids.add(g.id)
      const seen = new Set()
      for (const x of g.endpoints) {
        expect(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']).toContain(x.method)
        expect(x.path.startsWith('/')).toBe(true)
        expect(x.desc.length).toBeGreaterThan(3)
        const key = `${x.method} ${x.path}`
        expect(seen.has(key)).toBe(false)
        seen.add(key)
      }
    }
    expect(countEndpoints()).toBeGreaterThan(100)
  })

  it('webhook mencakup 6 jenis pesan dan kode event unik', () => {
    expect(MESSAGE_KINDS.map(k => k.kind).toSorted()).toEqual(['event', 'fuel', 'health', 'position', 'session', 'trip'])
    const codes = EVENT_CODES.map(c => c[0])
    expect(new Set(codes).size).toBe(codes.length)
  })
})
