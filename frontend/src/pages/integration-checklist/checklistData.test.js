import { describe, expect, it } from 'vitest'
import { allItems, SECTIONS } from './checklistData'

describe('checklistData', () => {
  it('id unik dan prioritas valid', () => {
    const ids = allItems().map(i => i.id)
    expect(new Set(ids).size).toBe(ids.length)
    for (const i of allItems()) {
      expect(['must', 'should', 'nice']).toContain(i.priority)
    }
  })
  it('kode event kanonik tercakup', () => {
    const text = SECTIONS.flatMap(s => s.items).map(i => i.field).join(' ')
    for (const c of ['dms_fatigue_l2', 'dms_phone', 'manhole_open', 'bottom_loading', 'sos', 'camera_blocked', 'overspeed']) {
      expect(text).toContain(c)
    }
  })
})
