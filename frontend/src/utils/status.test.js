import { describe, expect, it } from 'vitest'
import { statusColor, statusLabel } from './status.js'

describe('statusColor', () => {
  it('maps known statuses to their color', () => {
    expect(statusColor('completed')).toBe('success')
    expect(statusColor('rejected')).toBe('error')
    expect(statusColor('submitted')).toBe('warning')
    expect(statusColor('tiba_customer')).toBe('warning')
    expect(statusColor('selesai')).toBe('success')
  })

  it('falls back to "default" for an unknown status', () => {
    expect(statusColor('status_yang_tidak_ada')).toBe('default')
  })
})

describe('statusLabel', () => {
  it('translates a known status key', () => {
    expect(statusLabel('completed')).not.toBe('completed')
  })

  it('falls back to the raw status string when no translation exists', () => {
    expect(statusLabel('status_yang_tidak_ada')).toBe('status_yang_tidak_ada')
  })
})
