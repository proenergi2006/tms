import { describe, expect, it } from 'vitest'
import { canActOnApproval } from './approvalStage.js'

describe('canActOnApproval', () => {
  it('allows fleet_operations to act while submitted', () => {
    expect(canActOnApproval('submitted', 'fleet_operations')).toBe(true)
  })

  it('allows kepala_pool to act while submitted', () => {
    expect(canActOnApproval('submitted', 'kepala_pool')).toBe(true)
  })

  it('rejects a role outside the approver list', () => {
    expect(canActOnApproval('submitted', 'tim_logistik')).toBe(false)
  })

  it('rejects once the approval is no longer submitted', () => {
    expect(canActOnApproval('completed', 'fleet_operations')).toBe(false)
    expect(canActOnApproval('rejected', 'kepala_pool')).toBe(false)
  })
})
