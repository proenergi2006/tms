import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { isStalePosition, STALE_POSITION_THRESHOLD_MINUTES } from './fleetMonitoring.js'

describe('isStalePosition', () => {
  const now = new Date('2026-09-11T12:00:00Z')

  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(now)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('is never stale for a standby driver, even without recorded_at', () => {
    expect(isStalePosition({ status: 'standby', recorded_at: null })).toBe(false)
  })

  it('is stale when recorded_at is missing for a non-standby driver', () => {
    expect(isStalePosition({ status: 'tiba_customer', recorded_at: null })).toBe(true)
  })

  it('is not stale just under the threshold', () => {
    const recentAgo = new Date(now.getTime() - (STALE_POSITION_THRESHOLD_MINUTES - 1) * 60_000)
    expect(isStalePosition({ status: 'mulai', recorded_at: recentAgo.toISOString() })).toBe(false)
  })

  it('is stale just over the threshold', () => {
    const tooLongAgo = new Date(now.getTime() - (STALE_POSITION_THRESHOLD_MINUTES + 1) * 60_000)
    expect(isStalePosition({ status: 'mulai', recorded_at: tooLongAgo.toISOString() })).toBe(true)
  })
})
