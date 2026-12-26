import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { featureEnabled, shellNav, shellSection } from '../../app/utils/shell'
import { helpTopicForPath } from '../../app/utils/help'
import { idempotencyKeeper } from '../../layers/inbox/utils/templates'
import {
  CAMPAIGN_ERROR_CODES, CAMPAIGN_ERROR_KEYS, CAMPAIGN_STATUSES, FAILURE_CODES, POLL, campaignError, campaignTemplates, campaignTone, canCancel,
  canOpenStep, draftFromCampaign, draftPayload, draftProblems, emptyDraft, estimate, failureKey, funnel, isCampaignStatus, isFinalPollError, nextPoll,
  pollDelay, saveAction, scheduleInstant, sendBlockers, splitSummary, partsState, canCancelRemaining, capSourceKey, sendProgress, stepAfter, stepBefore, campaignChip, campaignTotals, movedSince, sameDraft, FAILURE_CAUSES, failureFix, WIZARD_STEPS,
  type BroadcastStats, type WizardDraft,
} from '../../layers/campaigns/utils/campaigns'
import { REPORT_ROWS, consentFor, consentStatus, consentTone, importFileProblem, importOutcome, IMPORT_MAX_BYTES } from '../../layers/campaigns/utils/consent'

const get = (o: unknown, path: string): unknown => path.split('.').reduce<unknown>((n, k) => (n && typeof n === 'object' ? (n as Record<string, unknown>)[k] : undefined), o)
const both = (key: string) => {
  for (const [lang, l] of [['ar', ar], ['en', en]] as const) expect(get(l, key), `${lang}: ${key}`).toBeTypeOf('string')
}
const tpl = (name: string, category: string, body = 'Hello', status = 'APPROVED') => ({ name, language: 'ar', status, category, components: [{ type: 'BODY', text: body }] })
const stats = (over: Partial<BroadcastStats> = {}): BroadcastStats => ({
  total: 1000, queued: 0, sent: 100, delivered: 300, read: 500, failed: 100, cancelled: 0, reached: { sent: 900, delivered: 800, read: 500 }, updated_at: '2026-12-14T10:00:00Z', ...over,
})
const NOW = Date.parse('2026-12-14T10:00:00Z')

describe('campaign navigation', () => {
  const all = () => true
  it('shows Campaigns only with the permission and the feature on', () => {
    expect(shellNav(all, () => true).rail.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders', 'contacts', 'campaigns', 'automations', 'results'])
    expect(shellNav(all, () => true).more.map((i) => i.id)).toEqual(['results', 'contacts', 'campaigns', 'automations'])
    expect(shellNav(all, (f) => f !== 'campaigns').rail.map((i) => i.id)).not.toContain('campaigns')
    expect(shellNav(all).rail.map((i) => i.id)).not.toContain('campaigns')
    expect(shellNav((p) => p !== 'campaigns.campaigns.view', () => true).rail.map((i) => i.id)).not.toContain('campaigns')
  })

  it('reads the flag from the workspace list, and stays hidden until the list is there', () => {
    expect(featureEnabled({ campaigns: true }, 'campaigns')).toBe(true)
    expect(featureEnabled({ campaigns: false }, 'campaigns')).toBe(false)
    expect(featureEnabled(null, 'campaigns')).toBe(false)
  })

  it('knows its section and guide', () => {
    expect(shellSection('/campaigns')).toBe('campaigns')
    expect(shellSection('/campaigns/new')).toBe('campaigns')
    expect(helpTopicForPath('/campaigns/abc')).toBe('campaigns')
    expect(helpTopicForPath('/campaigns/consent')).toBe('campaign-consent')
  })
})

describe('campaign states', () => {
  it('every state has a tone and a label, and none is lime', () => {
    for (const s of CAMPAIGN_STATUSES) {
      expect(campaignTone(s)).toMatch(/^(neutral|indigo|info|success|warning|danger)$/)
      expect(campaignChip(s)).toMatch(/^(mute|info|ok|bad)$/)
      both(`campaigns.status.${s}`)
    }
    expect(isCampaignStatus('sending')).toBe(true)
    expect(isCampaignStatus('all')).toBe(false)
    expect(isCampaignStatus(undefined)).toBe(false)
  })

  it('can be cancelled until it ends', () => {
    expect(CAMPAIGN_STATUSES.filter(canCancel)).toEqual(['draft', 'scheduled', 'sending'])
  })
})

describe('templates a campaign can send', () => {
  it('keeps approved marketing and utility templates, usable ones first', () => {
    const list = [
      tpl('z_offer', 'MARKETING'),
      tpl('otp', 'AUTHENTICATION'),
      tpl('pending', 'MARKETING', 'Hi', 'PENDING'),
      tpl('named', 'UTILITY', 'Hi {{name}}'),
      tpl('a_update', 'utility', 'Order {{1}}'),
    ]
    const out = campaignTemplates(list)
    expect(out.map((c) => c.template.name)).toEqual(['a_update', 'z_offer', 'named'])
    expect(out.map((c) => c.category)).toEqual(['utility', 'marketing', 'utility'])
    expect(out[2]!.support.ok).toBe(false)
  })
})

describe('wizard state', () => {
  const filled = (): WizardDraft => ({ name: ' Eid offer ', numberId: 'n1', template: { name: 'offer', language: 'ar' }, count: 2, values: ['20%', ' Friday\n'] })

  it('names what the first step still needs', () => {
    expect(draftProblems(emptyDraft())).toEqual(['name', 'number', 'template'])
    expect(draftProblems({ ...filled(), values: ['20%', '  '] })).toEqual(['values'])
    expect(draftProblems({ ...filled(), name: 'x'.repeat(121) })).toEqual(['name-long'])
    expect(draftProblems(filled())).toEqual([])
    for (const p of ['name', 'name-long', 'number', 'template', 'values']) both(`campaigns.wizard.problem.${p}`)
  })

  it('builds the draft body: trimmed name, cleaned values, no components without values', () => {
    expect(draftPayload(filled())).toEqual({
      name: 'Eid offer',
      number_id: 'n1',
      template: { name: 'offer', language: 'ar', components: [{ type: 'body', parameters: [{ type: 'text', text: '20%' }, { type: 'text', text: 'Friday' }] }] },
    })
    expect(draftPayload({ ...filled(), count: 0, values: [] }).template.components).toEqual([])
  })

  it('creates once, then updates only when something changed', () => {
    const body = draftPayload(filled())
    expect(saveAction(null, null, body)).toBe('create')
    expect(saveAction('c1', body, draftPayload(filled()))).toBe('none')
    expect(saveAction('c1', body, draftPayload({ ...filled(), name: 'Other' }))).toBe('update')
    expect(saveAction('c1', null, body)).toBe('update')
  })

  it('resumes a saved draft', () => {
    const d = draftFromCampaign({ name: 'Eid', number_id: 'n1', template: { name: 'offer', language: 'ar', category: 'marketing', components: [{ type: 'body', parameters: [{ type: 'text', text: '20%' }] }] } })
    expect(d).toEqual({ name: 'Eid', numberId: 'n1', template: { name: 'offer', language: 'ar' }, count: 1, values: ['20%'] })
    expect(draftFromCampaign({ name: 'Eid', number_id: 'n1', template: { name: 'offer', language: 'ar', category: 'utility', components: [] } }).count).toBe(0)
  })

  it('opens a step only when the one before it is done', () => {
    expect(canOpenStep('template', { saved: false, preview: false, dirty: false })).toBe(true)
    expect(canOpenStep('audience', { saved: false, preview: false, dirty: false })).toBe(false)
    expect(canOpenStep('audience', { saved: true, preview: false, dirty: false })).toBe(true)
    expect(canOpenStep('review', { saved: true, preview: false, dirty: false })).toBe(false)
    expect(canOpenStep('review', { saved: true, preview: true, dirty: false })).toBe(true)
    // edited after saving: the count on the later steps is for the old draft
    expect(canOpenStep('review', { saved: true, preview: true, dirty: true })).toBe(false)
    // the approved design (W31-M) gives the time its own step: it needs the preview too (the limit, quiet hours)
    expect(canOpenStep('when', { saved: true, preview: false, dirty: false })).toBe(false)
    expect(canOpenStep('when', { saved: true, preview: true, dirty: false })).toBe(true)
    expect([stepAfter('template'), stepAfter('audience'), stepAfter('when'), stepAfter('review')]).toEqual(['audience', 'when', 'review', null])
    expect([stepBefore('template'), stepBefore('when'), stepBefore('review')]).toEqual([null, 'audience', 'when'])
    for (const s of WIZARD_STEPS) both(`campaigns.wizard.step.${s}`)
  })

  it('sends a segment only once one was chosen, and can clear it', () => {
    expect('segment_id' in draftPayload(filled())).toBe(false)
    expect(draftPayload({ ...filled(), segmentId: 's1' }).segment_id).toBe('s1')
    expect(draftPayload({ ...filled(), segmentId: null }).segment_id).toBeNull()
    expect(draftFromCampaign({ name: 'Eid', number_id: 'n1', template: { name: 'offer', language: 'ar', category: 'marketing', components: [] }, audience: { segment_id: 's1' } }).segmentId).toBe('s1')
  })

  it('never saves or sends "a segment" that was not chosen: it would go to everyone', () => {
    expect(draftProblems({ ...filled(), segmentId: '' })).toEqual(['segment'])
    expect(draftProblems({ ...filled(), segmentId: null })).toEqual([])
    both('campaigns.wizard.problem.segment')
  })

  it('knows a draft changed somewhere else, whatever the order of the API\'s keys', () => {
    const saved = draftPayload({ ...filled(), segmentId: 's1' })
    expect(sameDraft(saved, JSON.parse(JSON.stringify(saved)))).toBe(true)
    expect(sameDraft(draftPayload(filled()), draftPayload({ ...filled(), segmentId: null }))).toBe(true)
    expect(sameDraft(saved, draftPayload({ ...filled(), segmentId: 's2' }))).toBe(false)
    expect(sameDraft(saved, { ...saved, template: { ...saved.template, name: 'other' } })).toBe(false)
  })

  it('asks again when the answer was given to other numbers', () => {
    const p = (over: object) => ({ audience_count: 100, cost_estimate: { cost_micros: 500 }, deferred_for_quiet_hours: false, split: { parts: 1 }, ...over }) as unknown as Parameters<typeof movedSince>[0]
    expect(movedSince(p({}), p({}))).toBe(false)
    expect(movedSince(p({}), p({ audience_count: 99 }))).toBe(false)
    expect(movedSince(p({}), p({ audience_count: 101 }))).toBe(true)
    expect(movedSince(p({}), p({ cost_estimate: { cost_micros: 501 } }))).toBe(true)
    expect(movedSince(p({}), p({ deferred_for_quiet_hours: true }))).toBe(true)
    expect(movedSince(p({}), p({ split: { parts: 2 } }))).toBe(true)
  })

  it('reads the picked day and time on the shop\'s clock when it is given', () => {
    const now = Date.parse('2026-12-14T10:00:00Z')
    expect(scheduleInstant('2026-12-15', '18:00', now, 'Africa/Cairo')).toEqual({ ok: true, iso: '2026-12-15T16:00:00.000Z' })
    expect(scheduleInstant('2026-12-15', '18:00', now, 'Asia/Riyadh')).toEqual({ ok: true, iso: '2026-12-15T15:00:00.000Z' })
    // the day the clocks change in Cairo (last Thursday of October at midnight): 18:00 the next day is UTC+2 again
    expect(scheduleInstant('2026-10-30', '18:00', Date.parse('2026-10-20T10:00:00Z'), 'Africa/Cairo')).toEqual({ ok: true, iso: '2026-10-30T16:00:00.000Z' })
    expect(scheduleInstant('2026-12-14', '11:59', now, 'Africa/Cairo')).toEqual({ ok: false, reason: 'past' })
  })

  it('adds up the period above the list', () => {
    expect(campaignTotals({ campaigns: 2, delivered: 400, read: 260, cost_micros: 12 })).toEqual({ campaigns: 2, delivered: 400, readRate: 0.65, costMicros: 12 })
    expect(campaignTotals({ campaigns: 0, delivered: 0, read: 0, cost_micros: 0 })).toEqual({ campaigns: 0, delivered: 0, readRate: null, costMicros: 0 })
    expect(campaignTotals(undefined)).toBeNull()
  })

  it('blocks the send for an empty audience and for a daily limit of 0 only', () => {
    const preview = (audience_count: number, problems: ('campaign-audience-empty' | 'broadcast-daily-cap')[] = []) => ({ audience_count, problems })
    expect(sendBlockers(preview(200), 'now')).toEqual([])
    expect(sendBlockers(preview(0, ['campaign-audience-empty']), 'now')).toEqual(['campaign-audience-empty'])
    expect(sendBlockers(preview(0), 'later')).toEqual(['campaign-audience-empty'])
    // bigger than what is left today, or than the whole limit: it goes out in parts, nothing blocks
    expect(sendBlockers(preview(150_000), 'now')).toEqual([])
    // a limit of 0: no part can ever go
    expect(sendBlockers(preview(600, ['broadcast-daily-cap']), 'now')).toEqual(['broadcast-daily-cap'])
    expect(sendBlockers(preview(600, ['broadcast-daily-cap']), 'later')).toEqual(['broadcast-daily-cap'])
    for (const b of ['campaign-audience-empty', 'broadcast-daily-cap']) {
      both(`campaigns.review.blocker.${b}.title`)
      both(`campaigns.review.blocker.${b}.body`)
    }
  })

  it('summarises the split into parts and a campaign\'s parts', () => {
    const split = { parts: 3, first_part: 2, per_day: 2, last_part: 1, first_part_at: '2026-12-15T10:00:00Z', next_part_at: '2026-12-16T07:00:00Z', last_part_at: '2026-12-17T07:00:00Z' }
    expect(splitSummary({ audience_count: 5, split })).toEqual({ parts: 3, first: 2, perDay: 2, lastAt: '2026-12-17T07:00:00Z' })
    expect(splitSummary({ audience_count: 2, split: { ...split, parts: 1 } })).toBeNull()
    expect(splitSummary({ audience_count: 2, split: null })).toBeNull()

    const parts = { current: 1, total: 2, remaining_recipients: 40, next_at: '2026-12-16T07:00:00Z', remaining_cancelled_at: null }
    expect(partsState({ status: 'sending', parts })).toEqual({ current: 1, total: 2, waiting: 40, nextAt: '2026-12-16T07:00:00Z', cancelled: false })
    expect(partsState({ status: 'completed', parts: { ...parts, current: 2, remaining_recipients: 0, next_at: null } })).toMatchObject({ current: 2, total: 2, nextAt: null })
    expect(partsState({ status: 'sending', parts: null })).toBeNull()
    expect(partsState({ status: 'completed', parts: { ...parts, total: 1 } })).toBeNull()
    expect(canCancelRemaining({ status: 'sending', parts })).toBe(true)
    expect(canCancelRemaining({ status: 'sending', parts: { ...parts, remaining_recipients: 0 } })).toBe(false)
    expect(canCancelRemaining({ status: 'cancelled', parts })).toBe(false)
    for (const k of ['override', 'plan', 'default', 'meta_tier'] as const) both(capSourceKey(k))
    for (const k of ['campaigns.parts.badge', 'campaigns.parts.waitingTitle', 'campaigns.parts.waitingBody', 'campaigns.parts.cancelAction', 'campaigns.parts.cancelTitle',
      'campaigns.parts.cancelBody', 'campaigns.parts.cancelledBody', 'campaigns.parts.toastCancelled', 'campaigns.review.split.title', 'campaigns.review.split.body',
      'campaigns.detail.deferredLimit', 'campaigns.limitShort']) both(k)
  })

  it('accepts a schedule in the future, at most 30 days ahead', () => {
    const now = new Date(2026, 11, 14, 10, 0).getTime()
    expect(scheduleInstant('', '', now)).toEqual({ ok: false, reason: 'missing' })
    expect(scheduleInstant('2026-12-15', '', now)).toEqual({ ok: false, reason: 'missing' })
    expect(scheduleInstant('15/12/2026', '10:00', now)).toEqual({ ok: false, reason: 'invalid' })
    expect(scheduleInstant('2026-12-14', '09:59', now)).toEqual({ ok: false, reason: 'past' })
    expect(scheduleInstant('2026-12-14', '10:00', now)).toEqual({ ok: false, reason: 'past' })
    expect(scheduleInstant('2027-01-14', '10:00', now)).toEqual({ ok: false, reason: 'too-far' })
    expect(scheduleInstant('2026-12-14', '10:01', now)).toEqual({ ok: true, iso: new Date(2026, 11, 14, 10, 1).toISOString() })
    for (const r of ['missing', 'invalid', 'past', 'too-far']) both(`campaigns.review.schedule.${r}`)
  })

  it('says how long sending takes', () => {
    expect(estimate(0)).toEqual({ unit: 'moment', n: 0 })
    expect(estimate(59)).toEqual({ unit: 'moment', n: 0 })
    expect(estimate(61)).toEqual({ unit: 'minutes', n: 2 })
    expect(estimate(5400)).toEqual({ unit: 'hours', n: 1.5 })
    for (const u of ['moment', 'minutes', 'hours']) both(`campaigns.estimate.${u}`)
  })

  it('keeps one Idempotency-Key per send attempt and a new one for a different send', () => {
    let n = 0
    const keys = idempotencyKeeper(() => `key-${++n}`)
    const first = keys.keyFor({ id: 'c1' })
    expect(keys.keyFor({ id: 'c1' })).toBe(first) // "Try again" after a timeout
    expect(keys.keyFor({ id: 'c1', schedule_at: '2026-12-15T08:00:00.000Z' })).not.toBe(first) // now scheduled: another request
    keys.reset()
    expect(keys.keyFor({ id: 'c1', schedule_at: '2026-12-15T08:00:00.000Z' })).toBe('key-3')
  })
})

describe('why messages failed (W32)', () => {
  it('has a cause and a next step for every cause the API names, and a link only where a page can fix it', () => {
    for (const c of FAILURE_CAUSES) { both(`campaigns.failures.cause.${c}`); both(`campaigns.failures.fix.${c}`) }
    expect(failureFix('account')).toEqual({ to: '/settings/whatsapp', permission: 'whatsapp.numbers.view' })
    expect(failureFix('marketing_limit')).toBeNull()
    expect(FAILURE_CAUSES).toContain('may_have_arrived') // never "contact support", nor "send again"
    expect(failureFix('may_have_arrived')).toBeNull()
  })
})

describe('counters and funnel', () => {
  it('shows sent → delivered → read as shares of the audience', () => {
    expect(funnel(stats())).toEqual([
      { id: 'sent', count: 900, share: 0.9 },
      { id: 'delivered', count: 800, share: 0.8 },
      { id: 'read', count: 500, share: 0.5 },
    ])
    expect(funnel(null).map((s) => s.share)).toEqual([null, null, null])
    expect(funnel(stats({ total: 0 })).map((s) => s.share)).toEqual([null, null, null])
  })

  it('measures progress by what is no longer waiting', () => {
    expect(sendProgress(null)).toBeNull()
    expect(sendProgress(stats({ total: 0 }))).toBeNull()
    expect(sendProgress(stats({ queued: 250 }))).toBe(0.75)
    expect(sendProgress(stats({ queued: 0 }))).toBe(1)
  })
})

describe('polling stop conditions', () => {
  const c = (status: string, over: Record<string, unknown> = {}) => ({ status, schedule_at: null, completed_at: null, cancelled_at: null, stats: null, ...over }) as Parameters<typeof pollDelay>[0]

  it('polls fast while sending', () => {
    expect(pollDelay(c('sending', { stats: stats({ queued: 10 }) }), NOW)).toBe(POLL.sending)
  })

  it('polls a scheduled campaign slowly, faster once it is due', () => {
    expect(pollDelay(c('scheduled', { schedule_at: '2026-12-14T18:00:00Z' }), NOW)).toBe(POLL.scheduled)
    expect(pollDelay(c('scheduled', { schedule_at: '2026-12-14T10:01:30Z' }), NOW)).toBe(POLL.startingSoon)
    expect(pollDelay(c('scheduled', { schedule_at: '2026-12-14T09:59:00Z' }), NOW)).toBe(POLL.startingSoon)
    expect(pollDelay(c('scheduled'), NOW)).toBe(POLL.scheduled)
  })

  it('never polls a draft, a failed campaign, or nothing', () => {
    expect(pollDelay(c('draft'), NOW)).toBeNull()
    expect(pollDelay(c('failed'), NOW)).toBeNull()
    expect(pollDelay(null, NOW)).toBeNull()
  })

  it('keeps going after the end only while receipts can still arrive', () => {
    const done = (over: Record<string, unknown> = {}) => c('completed', { completed_at: '2026-12-14T09:55:00Z', stats: stats(), ...over })
    expect(pollDelay(done(), NOW)).toBe(POLL.settling)
    // everything sent was read: nothing left to move
    expect(pollDelay(done({ stats: stats({ reached: { sent: 900, delivered: 900, read: 900 } }) }), NOW)).toBeNull()
    // 15 minutes after the end
    expect(pollDelay(done({ completed_at: '2026-12-14T09:44:59Z' }), NOW)).toBeNull()
    // cancelled before anything went out
    expect(pollDelay(c('cancelled', { cancelled_at: '2026-12-14T09:59:00Z' }), NOW)).toBeNull()
    expect(pollDelay(c('cancelled', { cancelled_at: '2026-12-14T09:59:00Z', stats: stats() }), NOW)).toBe(POLL.settling)
  })

  it('stops when the tab is hidden and after repeated failures, and backs off in between', () => {
    const sending = c('sending')
    expect(nextPoll(sending, NOW, { failures: 0, visible: true })).toBe(POLL.sending)
    expect(nextPoll(sending, NOW, { failures: 2, visible: true })).toBe(POLL.sending * 3)
    expect(nextPoll(sending, NOW, { failures: 0, visible: false })).toBeNull()
    expect(nextPoll(sending, NOW, { failures: POLL.maxFailures, visible: true })).toBeNull()
    expect(nextPoll(c('completed'), NOW, { failures: 0, visible: true })).toBeNull()
  })

  it('gives up at once when the campaign is gone or forbidden', () => {
    expect(isFinalPollError(404)).toBe(true)
    expect(isFinalPollError(403)).toBe(true)
    expect(isFinalPollError(0)).toBe(false)
    expect(isFinalPollError(503)).toBe(false)
  })
})

describe('error mapping', () => {
  const p = (status: number, code: string, over: Record<string, unknown> = {}) => ({ status, code, ...over })

  it('has Arabic and English copy for every code and key', () => {
    for (const key of CAMPAIGN_ERROR_KEYS) both(`campaigns.errors.${key}`)
    for (const code of CAMPAIGN_ERROR_CODES) expect(campaignError(p(400, code)).key).toBe(`campaigns.errors.${code}`)
    for (const code of FAILURE_CODES) both(failureKey(code))
    both(failureKey('something-new'))
    expect(failureKey('something-new')).toBe('campaigns.failure.other')
    expect(failureKey(null)).toBe('campaigns.failure.other')
  })

  it('maps the create and edit refusals', () => {
    expect(campaignError(p(422, 'template-not-approved'))).toEqual({ key: 'campaigns.errors.template-not-approved', params: undefined, effect: 'templates' })
    expect(campaignError(p(422, 'template-category-not-allowed')).effect).toBe('templates')
    expect(campaignError(p(503, 'templates-unavailable')).key).toBe('campaigns.errors.templates-unavailable')
    expect(campaignError(p(503, 'templates-unavailable', { retryAfter: 30 }))).toEqual({ key: 'campaigns.errors.templates-unavailable-wait', params: { s: 30 }, effect: null })
    expect(campaignError(p(422, 'validation-failed', { errors: { number_id: ['x'] } }))).toMatchObject({ key: 'campaigns.errors.number-invalid', effect: 'campaign' })
    expect(campaignError(p(422, 'validation-failed', { errors: { 'template.components.0.type': ['x'] } })).key).toBe('campaigns.errors.template-invalid')
    expect(campaignError(p(422, 'validation-failed', { errors: { name: ['x'] } })).key).toBe('campaigns.errors.name-invalid')
    expect(campaignError(p(422, 'validation-failed')).key).toBe('campaigns.errors.validation-failed')
  })

  it('maps the send and cancel refusals, and what the screen does next', () => {
    expect(campaignError(p(403, 'broadcast-daily-cap'))).toMatchObject({ key: 'campaigns.errors.broadcast-daily-cap', effect: 'preview' })
    expect(campaignError(p(422, 'campaign-audience-empty'))).toMatchObject({ key: 'campaigns.errors.campaign-audience-empty', effect: 'preview' })
    expect(campaignError(p(409, 'campaign-state'))).toMatchObject({ key: 'campaigns.errors.campaign-state', effect: 'campaign' })
    expect(campaignError(p(409, 'number-disconnected'))).toMatchObject({ key: 'campaigns.errors.number-disconnected', effect: 'campaign' })
    expect(campaignError(p(422, 'validation-failed', { errors: { schedule_at: ['x'] } })).key).toBe('campaigns.errors.schedule-invalid')
    expect(campaignError(p(409, 'idempotency-in-progress')).key).toBe('campaigns.errors.idempotency-in-progress')
    expect(campaignError(p(429, 'idempotency-budget-exceeded')).key).toBe('campaigns.errors.idempotency-budget-exceeded')
    expect(campaignError(p(404, 'not-found'))).toMatchObject({ key: 'campaigns.errors.not-found', effect: 'campaign' })
  })

  it('maps the consent refusals', () => {
    expect(campaignError(p(422, 'import-too-large')).key).toBe('campaigns.errors.import-too-large')
    expect(campaignError(p(422, 'validation-failed', { errors: { file: ['x'] } })).key).toBe('campaigns.errors.file-invalid')
    expect(campaignError(p(422, 'validation-failed', { errors: { attested: ['x'] } })).key).toBe('campaigns.errors.attestation-required')
    expect(campaignError(p(413, 'http-413')).key).toBe('campaigns.errors.file-invalid')
    expect(campaignError(p(403, 'missing-permission')).key).toBe('campaigns.errors.missing-permission')
  })

  it('falls back to the app-wide messages', () => {
    expect(campaignError(p(0, 'network'))).toEqual({ key: 'errors.network', effect: null })
    expect(campaignError(p(403, 'forbidden')).key).toBe('errors.forbidden')
    expect(campaignError(p(429, 'rate-limited')).key).toBe('errors.rate-limited')
    expect(campaignError(p(500, 'server-error')).key).toBe('errors.server-error')
    expect(campaignError(p(503, 'maintenance')).key).toBe('errors.maintenance')
  })
})

describe('consent', () => {
  const consent = { states: [{ channel: 'whatsapp', purpose: 'marketing', status: 'revoked', source: 'stop_word', attested: false, actor_id: null, changed_at: '2026-12-01T10:00:00Z' }] } as Parameters<typeof consentFor>[0]

  it('reads the state per purpose', () => {
    expect(consentStatus(consent, 'marketing')).toBe('revoked')
    expect(consentStatus(consent, 'utility')).toBe('none')
    expect(consentStatus(null, 'marketing')).toBe('none')
    expect(consentFor(consent, 'marketing')?.source).toBe('stop_word')
    expect([consentTone('granted'), consentTone('revoked'), consentTone('none')]).toEqual(['success', 'danger', 'neutral'])
    for (const s of ['granted', 'revoked', 'none']) {
      both(`consent.status.${s}`)
      both(`consent.explain.${s}`)
    }
    for (const s of ['manual', 'csv_import', 'stop_word', 'api']) both(`consent.source.${s}`)
  })

  it('uses the required attestation wording', () => {
    expect(en.consent.attest).toBe('I have proof these customers agreed to receive marketing messages')
    both('consent.attest')
  })

  it('checks the file before uploading', () => {
    expect(importFileProblem(null)).toBe('empty')
    expect(importFileProblem({ name: 'numbers.xlsx', size: 10 })).toBe('type')
    expect(importFileProblem({ name: 'numbers.csv', size: 0 })).toBe('empty')
    expect(importFileProblem({ name: 'numbers.csv', size: IMPORT_MAX_BYTES + 1 })).toBe('too-large')
    expect(importFileProblem({ name: 'Numbers.CSV', size: IMPORT_MAX_BYTES })).toBeNull()
    expect(importFileProblem({ name: 'numbers.txt', size: 20 })).toBeNull()
    for (const k of ['empty', 'too-large', 'type']) both(`consent.import.file.${k}`)
  })

  it('reports what the import did', () => {
    for (const r of REPORT_ROWS) both(`consent.import.report.${r.id}`)
    for (const r of ['missing-phone', 'invalid-phone']) both(`consent.import.errors.${r}`)
    expect(importOutcome({ accepted: 10, granted: 4 })).toBe('granted')
    expect(importOutcome({ accepted: 10, granted: 0 })).toBe('unchanged')
    expect(importOutcome({ accepted: 0, granted: 0 })).toBe('nothing')
    for (const o of ['granted', 'unchanged', 'nothing']) both(`consent.import.toast.${o}`)
  })
})
