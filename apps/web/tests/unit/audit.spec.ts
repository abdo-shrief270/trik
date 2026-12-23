import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { NO_FILTERS, actionLabel, actionOptions, auditDetail, auditQuery, datesReversed, filterCount, type AuditActionInfo } from '../../layers/settings/utils/audit'
import { dayBounds, todayIn, zoneOffsetLabel, zoneOffsetMinutes } from '../../layers/ui/utils/format'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const ACTIONS: AuditActionInfo[] = [
  { action: 'workspace.settings_changed', group: 'workspace', label: { ar: 'تغيير إعدادات مساحة العمل', en: 'Workspace settings changed' } },
  { action: 'member.invited', group: 'member', label: { ar: 'دعوة عضو', en: 'Member invited' } },
  { action: 'member.role_changed', group: 'member', label: { ar: 'تغيير دور عضو', en: 'Member role changed' } },
]
const ACTOR = '0190a1b2-6a43-4c55-9f1e-000000000001'

describe('days in the workspace time zone', () => {
  it('knows a zone\'s distance from UTC, daylight saving included', () => {
    expect(zoneOffsetMinutes(new Date('2026-12-14T12:00:00Z'), 'Africa/Cairo')).toBe(120)
    expect(zoneOffsetMinutes(new Date('2026-07-01T12:00:00Z'), 'Africa/Cairo')).toBe(180)
    expect(zoneOffsetMinutes(new Date('2026-12-14T12:00:00Z'), 'Asia/Riyadh')).toBe(180)
    expect(zoneOffsetMinutes(new Date('2026-12-14T12:00:00Z'), 'America/New_York')).toBe(-300)
    expect(zoneOffsetMinutes(new Date('2026-12-14T12:00:00Z'), 'Asia/Kolkata')).toBe(330)
    expect(zoneOffsetMinutes(new Date('2026-12-14T12:00:00Z'), 'Not/AZone')).toBe(0)
  })

  it('turns a day into its first and last instant there', () => {
    expect(dayBounds('2026-12-14', 'Africa/Cairo')).toEqual({ from: '2026-12-13T22:00:00.000Z', to: '2026-12-14T21:59:59.999Z' })
    expect(dayBounds('2026-12-14', 'Asia/Dubai')).toEqual({ from: '2026-12-13T20:00:00.000Z', to: '2026-12-14T19:59:59.999Z' })
    expect(dayBounds('2026-12-14', 'America/New_York')).toEqual({ from: '2026-12-14T05:00:00.000Z', to: '2026-12-15T04:59:59.999Z' })
    expect(dayBounds('2026-12-14', 'UTC')).toEqual({ from: '2026-12-14T00:00:00.000Z', to: '2026-12-14T23:59:59.999Z' })
  })

  it('gets the short and the long day right when the clocks change', () => {
    // New York, 8 March 2026: clocks go forward at 02:00, the day has 23 hours
    expect(dayBounds('2026-03-08', 'America/New_York')).toEqual({ from: '2026-03-08T05:00:00.000Z', to: '2026-03-09T03:59:59.999Z' })
    // and back on 1 November: 25 hours
    expect(dayBounds('2026-11-01', 'America/New_York')).toEqual({ from: '2026-11-01T04:00:00.000Z', to: '2026-11-02T04:59:59.999Z' })
  })

  it('refuses what is not a real date', () => {
    expect(dayBounds('', 'Africa/Cairo')).toBeNull()
    expect(dayBounds('14/12/2026', 'Africa/Cairo')).toBeNull()
    expect(dayBounds('2026-02-30', 'Africa/Cairo')).toBeNull()
  })

  it('knows today on the workspace\'s clock, and labels offsets in Western digits', () => {
    expect(todayIn('Africa/Cairo', new Date('2026-12-14T22:30:00Z'))).toBe('2026-12-15')
    expect(todayIn('America/New_York', new Date('2026-12-14T03:00:00Z'))).toBe('2026-12-13')
    const at = new Date('2026-12-14T12:00:00Z')
    expect(zoneOffsetLabel('Africa/Cairo', at)).toBe('UTC+2')
    expect(zoneOffsetLabel('America/New_York', at)).toBe('UTC−5')
    expect(zoneOffsetLabel('Asia/Kolkata', at)).toBe('UTC+5:30')
    expect(zoneOffsetLabel('UTC', at)).toBe('UTC+0')
  })
})

describe('the audit log query (#87)', () => {
  it('sends `to` as the END of that day in the workspace time zone, and `from` as its start', () => {
    expect(auditQuery({ ...NO_FILTERS, from: '2026-12-01', to: '2026-12-14' }, 'Africa/Cairo')).toEqual({ from: '2026-11-30T22:00:00.000Z', to: '2026-12-14T21:59:59.999Z' })
    expect(auditQuery({ ...NO_FILTERS, to: '2026-12-14' }, 'Asia/Riyadh')).toEqual({ to: '2026-12-14T20:59:59.999Z' })
  })

  it('sends a person and an action or a whole group, and nothing the API would refuse', () => {
    expect(auditQuery({ ...NO_FILTERS, actor: ACTOR, action: 'member.*' }, 'Africa/Cairo')).toEqual({ actor: ACTOR, action: 'member.*' })
    expect(auditQuery({ ...NO_FILTERS, action: 'member.role_changed' }, 'Africa/Cairo')).toEqual({ action: 'member.role_changed' })
    expect(auditQuery({ actor: 'me', action: 'Member Invited', from: 'yesterday', to: '' }, 'Africa/Cairo')).toEqual({})
    expect(auditQuery(NO_FILTERS, 'Africa/Cairo')).toEqual({})
  })

  it('notices dates the wrong way round, and counts the filters that are on', () => {
    expect(datesReversed({ from: '2026-12-14', to: '2026-12-01' })).toBe(true)
    expect(datesReversed({ from: '2026-12-14', to: '2026-12-14' })).toBe(false)
    expect(datesReversed({ from: '', to: '2026-12-01' })).toBe(false)
    expect(filterCount(NO_FILTERS)).toBe(0)
    expect(filterCount({ actor: ACTOR, action: '', from: '2026-12-01', to: '' })).toBe(2)
  })
})

describe('audit rows and filters', () => {
  it('labels an action in the reader\'s language, and shows an unknown one as stored', () => {
    expect(actionLabel('member.invited', ACTIONS, 'ar')).toBe('دعوة عضو')
    expect(actionLabel('member.invited', ACTIONS, 'en')).toBe('Member invited')
    expect(actionLabel('billing.plan_changed', ACTIONS, 'en')).toBe('billing.plan_changed')
  })

  it('offers each group as a whole, then its actions; a group of one is just that action', () => {
    const options = actionOptions(ACTIONS, 'en', { groupName: (g) => g.toUpperCase(), wholeGroup: (n) => `${n}: everything`, inGroup: (n, l) => `${n}: ${l}` })
    expect(options).toEqual([
      { value: 'workspace.settings_changed', label: 'WORKSPACE: Workspace settings changed' },
      { value: 'member.*', label: 'MEMBER: everything' },
      { value: 'member.invited', label: 'MEMBER: Member invited' },
      { value: 'member.role_changed', label: 'MEMBER: Member role changed' },
    ])
  })

  it('reads the detail it knows from the event data and never prints the rest', () => {
    expect(auditDetail({ from: 'agent', to: 'admin', custom_role_id: null })).toEqual({ kind: 'roles', from: 'agent', to: 'admin' })
    expect(auditDetail({ email: 'sara@example.test', role: 'agent' })).toEqual({ kind: 'email', email: 'sara@example.test' })
    expect(auditDetail({ requested: 12, succeeded: 10, order_ids: ['a'] })).toEqual({ kind: 'bulk', done: 10, total: 12 })
    expect(auditDetail({ via: 'organization' })).toBeNull()
    expect(auditDetail(null)).toBeNull()
    expect(auditDetail('<img onerror=1>')).toBeNull()
  })

  it('has a name in both languages for every group the API writes today', () => {
    for (const group of ['workspace', 'member', 'role', 'orders', 'campaign', 'compliance', 'support_access']) {
      expect((ar.audit.groups as Record<string, string>)[group], group).toBeTruthy()
      expect((en.audit.groups as Record<string, string>)[group], group).toBeTruthy()
    }
  })
})

describe('the areas of the log (S29)', () => {
  it('every group the API writes has a name in Arabic and English', () => {
    const php = readFileSync(join(process.cwd(), '../api/modules/Workspaces/src/Domain/AuditActions.php'), 'utf8')
    const groups = [...new Set([...php.matchAll(/^\s+'([a-z_]+)\.[a-z_]+'/gm)].map((m) => m[1]!))]
    expect(groups.length).toBeGreaterThan(15)
    for (const g of groups) for (const l of [ar, en]) expect((l.audit.groups as Record<string, string>)[g], g).toBeTypeOf('string')
  })
})
