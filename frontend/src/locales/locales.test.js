import { describe, expect, it } from 'vitest'
import en from './en.js'
import id from './id.js'

const flat = (o, p = '') => Object.entries(o).flatMap(([k, v]) => (v && typeof v === 'object' && !Array.isArray(v) ? flat(v, `${p}${k}.`) : [`${p}${k}`]))

describe('locales', () => {
  it('id dan en punya kunci yang sama', () => {
    const a = new Set(flat(id))
    const b = new Set(flat(en))

    expect([...a].filter(k => !b.has(k))).toEqual([])
    expect([...b].filter(k => !a.has(k))).toEqual([])
  })
})
