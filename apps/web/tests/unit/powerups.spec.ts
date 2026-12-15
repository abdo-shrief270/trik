import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { CALL_REASONS, ORDER_CHECKS, eventView, powerupFlags } from '../../layers/confirmations/utils/board'

const money = (m: { amount: number; currency: string }) => `${m.amount / 100} ${m.currency}`
const get = (tree: unknown, key: string) => key.split('.').reduce<unknown>((n, k) => (n && typeof n === 'object' ? (n as Record<string, unknown>)[k] : undefined), tree)

describe('confirmation power-ups (#188, #190–#194, #198)', () => {
  it('shows held, deposit, risk and check chips, and skips what it has no words for', () => {
    expect(powerupFlags(null, money)).toEqual([])
    const flags = powerupFlags({ hold: { reason: 'risk_hold' }, deposit: { status: 'requested', due: { amount: 19000, currency: 'EGP' } }, checks: ['duplicate_phone', 'something_new'], risk_action: 'hold' }, money)
    expect(flags.map((f) => f.key)).toEqual(['powerups.flag.held', 'powerups.flag.depositDue', 'powerups.check.duplicate_phone'])
    expect(flags[1]!.params).toEqual({ amount: '190 EGP' })
    expect(powerupFlags({ deposit: { status: 'paid', due: { amount: 100, currency: 'EGP' }, paid: { amount: 5000, currency: 'EGP' } }, risk_action: 'call' }, money).map((f) => f.key))
      .toEqual(['powerups.flag.depositPaid', 'powerups.flag.riskCall'])
  })

  it('names every flag, call reason and new timeline event in both languages', () => {
    const keys = [
      ...ORDER_CHECKS.map((c) => `powerups.check.${c}`),
      ...CALL_REASONS.map((r) => `board.callReason.${r}`),
      ...['held', 'depositDue', 'depositPaid', 'depositWaived', 'riskCall'].map((f) => `powerups.flag.${f}`),
      ...['order_held', 'hold_released', 'deposit_requested', 'deposit_paid', 'deposit_waived', 'deposit_expired', 'order_checks', 'upsell_offered', 'upsell_accepted', 'upsell_declined', 'upsell_failed']
        .map((type) => eventView({ type }).key),
      eventView({ type: 'risk_action', data: { action: 'hold', score: 82 } }).key,
    ]
    for (const k of keys) {
      expect(get(en, k), k).toBeTypeOf('string')
      expect(get(ar, k), k).toBeTypeOf('string')
    }
    expect(eventView({ type: 'risk_action', data: { action: 'hold', score: 82 } })).toEqual({ key: 'board.event.risk_action_hold', params: { score: '82' } })
    expect(eventView({ type: 'risk_action', data: { action: 'nope' } }).key).toBe('board.event.other')
  })
})
