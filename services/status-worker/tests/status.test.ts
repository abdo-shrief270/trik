import { describe, expect, it } from 'vitest'
import { cairoDay, combine, dayState, type Incident, inMaintenance, parseServerStatus, uptime } from '../src/shared/status'

const ok = { website: 'operational', web_app: 'operational', api: 'operational' } as const
const server = (over: Record<string, string> = {}) => ({
  components: { website: 'operational', web_app: 'operational', api: 'operational', whatsapp_receiving: 'operational', whatsapp_sending: 'operational', store_sync: 'operational', realtime: 'operational', email: 'operational', ...over } as never,
  incidents: [],
})
const maint = (over: Partial<Incident> = {}): Incident => ({
  id: '0193f000-0000-7000-8000-000000000001', kind: 'maintenance', status: 'scheduled', impact: 'minor', components: ['api', 'whatsapp_sending'],
  title: { ar: 'صيانة', en: 'Maintenance' }, started_at: '2026-12-04T01:00:00Z', resolved_at: null,
  scheduled_start: '2026-12-04T01:00:00Z', scheduled_end: '2026-12-04T01:30:00Z', updates: [], ...over,
})

describe('combining probes and what the API says', () => {
  it('is all operational when everything is', () => {
    expect(new Set(Object.values(combine(ok, server(), new Set())))).toEqual(new Set(['operational']))
  })

  it('takes the worse of a probe and the API for the website, web app and API', () => {
    const s = combine({ ...ok, website: 'degraded' }, server({ web_app: 'outage' }), new Set())
    expect(s.website).toBe('degraded')
    expect(s.web_app).toBe('outage')
  })

  it('takes everything on the server down with the API', () => {
    const s = combine({ ...ok, api: 'outage' }, null, new Set())
    expect([s.api, s.whatsapp_receiving, s.whatsapp_sending, s.store_sync, s.realtime, s.email]).toEqual(Array(6).fill('outage'))
    expect(s.website).toBe('operational')
  })

  it('says degraded, not fine, when the API is up but /v1/status did not answer', () => {
    const s = combine(ok, null, new Set())
    expect(s.whatsapp_sending).toBe('degraded')
    expect(s.api).toBe('operational')
  })

  it('shows running maintenance as maintenance, even while the API is down for it', () => {
    const s = combine({ ...ok, api: 'outage' }, null, new Set(['api', 'whatsapp_sending']))
    expect(s.api).toBe('maintenance')
    expect(s.whatsapp_sending).toBe('maintenance')
    expect(s.store_sync).toBe('outage')
  })
})

describe('maintenance windows', () => {
  it('runs inside its window, or when staff set it in progress', () => {
    expect(inMaintenance([maint()], new Date('2026-12-04T00:59:00Z')).size).toBe(0)
    expect([...inMaintenance([maint()], new Date('2026-12-04T01:10:00Z'))]).toEqual(['api', 'whatsapp_sending'])
    expect(inMaintenance([maint()], new Date('2026-12-04T01:31:00Z')).size).toBe(0)
    expect(inMaintenance([maint({ status: 'in_progress' })], new Date('2026-12-04T03:00:00Z')).size).toBe(2)
    expect(inMaintenance([maint({ resolved_at: '2026-12-04T01:20:00Z', status: 'completed' })], new Date('2026-12-04T01:25:00Z')).size).toBe(0)
  })
})

describe('days and uptime', () => {
  it('counts degraded and maintenance minutes as up', () => {
    expect(uptime({ operational: 1400, maintenance: 20, degraded: 10, outage: 10 })).toBeCloseTo(1430 / 1440)
    expect(uptime({ operational: 0, maintenance: 0, degraded: 0, outage: 0 })).toBeNull()
  })

  it('colours a day by its worst stretch', () => {
    expect(dayState(null)).toBeNull()
    expect(dayState({ operational: 1440, maintenance: 0, degraded: 0, outage: 0 })).toBe('operational')
    expect(dayState({ operational: 1400, maintenance: 0, degraded: 20, outage: 0 })).toBe('degraded')
    expect(dayState({ operational: 1438, maintenance: 0, degraded: 0, outage: 2 })).toBe('degraded')
    expect(dayState({ operational: 1430, maintenance: 0, degraded: 0, outage: 10 })).toBe('outage')
    expect(dayState({ operational: 1410, maintenance: 30, degraded: 0, outage: 0 })).toBe('maintenance')
  })

  it('uses Cairo days', () => {
    expect(cairoDay(Date.parse('2026-12-03T22:30:00Z'))).toBe('2026-12-04') // 00:30 in Cairo
  })
})

describe('reading /v1/status', () => {
  it('keeps only known components, states and incident fields', () => {
    const s = parseServerStatus({ data: {
      components: [{ key: 'api', state: 'degraded' }, { key: 'database', state: 'outage' }, { key: 'email', state: 'on fire' }],
      incidents: [{ ...maint(), created_by: 'staff@trik.chat', host: 'db-1.internal', updates: [{ status: 'scheduled', body: { ar: 'x', en: 'y' }, at: '2026-12-04T00:00:00Z', by: 'staff@trik.chat' }] },
        { id: 'not-a-uuid', kind: 'incident', title: { ar: 'x', en: 'y' } }],
    } })!
    expect(s.components).toEqual({ api: 'degraded' })
    expect(s.incidents).toHaveLength(1)
    expect(JSON.stringify(s)).not.toContain('staff@')
    expect(JSON.stringify(s)).not.toContain('internal')
  })

  it('refuses anything that is not a status document', () => {
    expect(parseServerStatus(null)).toBeNull()
    expect(parseServerStatus({ data: { components: 'all good' } })).toBeNull()
  })
})
