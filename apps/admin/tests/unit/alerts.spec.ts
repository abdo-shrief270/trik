import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { alertFacts, humanBytes, humanDuration, humanPercent, opsAlertLines, opsAnnouncement, OPS_RUNBOOK, runbookAnchor } from '../../app/utils/alerts'
import type { OpsAlert } from '../../app/utils/alerts'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const at = '2026-12-14T10:00:00Z'
function alert(over: Partial<OpsAlert> & Pick<OpsAlert, 'key' | 'family'>): OpsAlert {
  return { subject: null, state: 'ok', readable: true, reason: null, since: at, checked_at: at, stale: false, notified_at: null, held: false, closes_after: null, reading: null, ...over }
}
const queue = alert({ key: 'queue.lag.default', family: 'queue_lag', subject: 'default', state: 'alert', notified_at: at, reading: { queue: 'default', pending: 1234, oldest_seconds: 754 } })
const webhooks = alert({ key: 'webhooks.backlog', family: 'webhooks_backlog', state: 'warn', reading: { pending: 5000, capped: true, oldest_seconds: 95, shards: 1, by_source: [{ source: 'whatsapp', pending: 5000, oldest_seconds: 95 }, { source: 'commerce', pending: 12, oldest_seconds: null }, { source: 'commerce', pending: 0, oldest_seconds: null }] } })
const scheduler = alert({ key: 'scheduler.overdue', family: 'scheduler_overdue', state: 'alert', reading: { overdue_seconds: 1200, tasks: [{ task: 'whatsapp:sweep', overdue_seconds: 1200 }, { task: 'commerce:sweep', overdue_seconds: 300 }], unseen: ['queue:prune-failed'] } })
const backups = alert({ key: 'backups.stale', family: 'backups_stale', state: 'alert', reading: { checked_at: at, check_age_seconds: 600, ok: false, problems: 2, last_backup_at: at, last_backup_age_seconds: 140400, last_full_at: null, last_full_age_seconds: null, reasons: ['not_ok', 'no_recent_backup', 'no_recent_full'] } })
const redis = alert({ key: 'redis.memory.queue', family: 'redis_memory', subject: 'queue', state: 'warn', reading: { role: 'queue', used_bytes: 1_660_000_000, max_bytes: 2_000_000_000, ratio: 0.83, policy: 'noeviction' } })
const cacheUnknown = alert({ key: 'redis.memory.cache', family: 'redis_memory', subject: 'cache', state: 'unknown', readable: false, reason: 'maxmemory is not set' })

// the Go services (ADR 0017): one family, a subject per question
const go = [
  alert({ key: 'go.down', family: 'go', subject: 'down', state: 'alert', reading: { services: ['message-writer'], behind_seconds: 240 } }),
  alert({ key: 'go.waiting.messages', family: 'go', subject: 'waiting.messages', state: 'alert', reading: { pending: 1, behind_seconds: 0 } }),
  alert({ key: 'go.waiting.statuses', family: 'go', subject: 'waiting.statuses', state: 'warn', reading: { pending: 4200, behind_seconds: 180 } }),
  alert({ key: 'go.waiting.campaigns', family: 'go', subject: 'waiting.campaigns', state: 'unknown', readable: false, reason: 'no reading' }),
  alert({ key: 'go.dead', family: 'go', subject: 'dead', state: 'alert', reading: { count: 2, topics: ['trik.whatsapp.deliveries'] } }),
  alert({ key: 'go.refused', family: 'go', subject: 'refused', state: 'warn', reading: { count: 3 } }),
  alert({ key: 'go.retries', family: 'go', subject: 'retries', state: 'warn', reading: { services: ['dispatcher'], behind_seconds: 200 } }),
  alert({ key: 'go.disk', family: 'go', subject: 'disk', state: 'alert', reading: { free_bytes: 18_000_000_000, min_bytes: 21_474_836_480, refusing: true } }),
]

const text = (messages: unknown, key: string): string => key.split('.').reduce<unknown>((o, k) => (o as Record<string, unknown> | undefined)?.[k], messages) as string

describe('humanDuration', () => {
  it('prints the two largest units, in words, in English', () => {
    expect(humanDuration(45, 'en')).toBe('45 seconds')
    expect(humanDuration(60, 'en')).toBe('1 minute')
    expect(humanDuration(754, 'en')).toBe('13 minutes')
    expect(humanDuration(3 * 3600 + 20 * 60, 'en')).toBe('3 hours 20 minutes')
    expect(humanDuration(7200, 'en')).toBe('2 hours')
    expect(humanDuration(140400, 'en')).toBe('1 day 15 hours')
    expect(humanDuration(8 * 86400 + 59, 'en')).toBe('8 days')
  })

  it('carries a rounded-up minute into the hour, never "60 minutes"', () => {
    expect(humanDuration(3599, 'en')).toBe('1 hour')
    expect(humanDuration(86399, 'en')).toBe('1 day')
  })

  it('prints Arabic with Western digits', () => {
    expect(humanDuration(45, 'ar')).toBe('45 ثانية')
    expect(humanDuration(3 * 3600 + 20 * 60, 'ar')).toBe('3 ساعات و20 دقيقة')
    for (const s of [0, 59, 754, 4000, 140400, 900000]) expect(humanDuration(s, 'ar')).not.toMatch(/[٠-٩]/)
  })

  it('is a dash for nothing, and never negative', () => {
    expect(humanDuration(null, 'en')).toBe('–')
    expect(humanDuration(undefined, 'ar')).toBe('–')
    expect(humanDuration(-5, 'en')).toBe('0 seconds')
  })
})

describe('sizes and shares', () => {
  it('isolates them left to right for Arabic sentences', () => {
    expect(humanBytes(1_660_000_000)).toBe('⁦1.7 GB⁩')
    expect(humanBytes(512_000_000)).toBe('⁦512 MB⁩')
    expect(humanPercent(0.83)).toBe('⁦83%⁩')
  })
})

describe('alertFacts', () => {
  const keys = (a: OpsAlert, locale = 'en') => alertFacts(a, locale).map((f) => f.key)

  it('queue lag: the oldest age, then how many wait', () => {
    expect(alertFacts(queue, 'en')).toEqual([{ key: 'oldestJob', params: { age: '13 minutes' } }, { key: 'pendingJobs', params: { n: '1,234' }, count: 1234 }])
    expect(keys(alert({ key: 'queue.lag.x', family: 'queue_lag', reading: { queue: 'x', pending: 0, oldest_seconds: null } }))).toEqual(['pendingJobs'])
  })

  it('webhook backlog: a capped count says "at least"; sources with nothing waiting are left out', () => {
    const facts = alertFacts(webhooks, 'en')
    expect(facts.map((f) => f.key)).toEqual(['deliveriesCapped', 'oldestDelivery', 'source.whatsapp', 'source.commerceNoAge'])
    expect(facts[0]!.params.n).toBe('5,000')
    expect(facts[2]!.params).toEqual({ n: '5,000', age: '2 minutes' })
    expect(keys({ ...webhooks, reading: { pending: 40, capped: false, oldest_seconds: 10, by_source: [] } })).toEqual(['deliveries', 'oldestDelivery'])
  })

  it('Go services: every line has a title, its facts and the runbook, in both languages', () => {
    const { lines } = opsAlertLines(go, 'en')
    expect(lines).toHaveLength(8)
    for (const line of lines) {
      for (const messages of [en, ar]) {
        expect(text(messages, `health.alerts.title.${line.title}`), line.title).toBeTypeOf('string')
        for (const f of line.facts) expect(text(messages, `health.alerts.fact.${f.key}`), f.key).toBeTypeOf('string')
      }
      expect(line.runbook).toContain('go-services.md')
    }
    expect(alertFacts(go[0]!, 'en')).toEqual([{ key: 'services', params: {}, items: ['message-writer'] }, { key: 'forLong', params: { age: '4 minutes' } }])
    expect(keys(go[1]!)).toEqual(['records'])
    expect(keys(go[4]!)).toEqual(['putAside', 'topics'])
    expect(keys(go[5]!)).toEqual(['refused'])
    expect(keys(go[7]!)).toEqual(['diskRefusing'])
    expect(keys({ ...go[7]!, reading: { free_bytes: 30_000_000_000, min_bytes: 21_474_836_480, refusing: false } })).toEqual(['diskFree'])
  })

  it('scheduler: each late task by name with its delay, then the ones that never ran', () => {
    expect(alertFacts(scheduler, 'en')).toEqual([
      { key: 'taskLate', params: { age: '20 minutes' }, code: 'whatsapp:sweep' },
      { key: 'taskLate', params: { age: '5 minutes' }, code: 'commerce:sweep' },
      { key: 'tasksUnseen', params: {}, items: ['queue:prune-failed'] },
    ])
  })

  it('backups: the reasons first, then the ages; a backup that never ran is said, not "–"', () => {
    const facts = alertFacts(backups, 'en')
    expect(facts.map((f) => f.key)).toEqual(['backup.not_ok', 'backup.no_recent_backup', 'backup.no_recent_full', 'backup.last', 'backup.fullNever', 'backup.checked'])
    expect(facts[0]!.params.n).toBe('2')
    expect(facts[3]!.params.age).toBe('1 day 15 hours')
    const stale = { ...backups, reading: { ...backups.reading, reasons: ['check_stale' as const], check_age_seconds: 7200 } }
    expect(keys(stale)).toEqual(['backup.check_stale', 'backup.last', 'backup.fullNever']) // the check's age is not said twice
    expect(keys({ ...backups, reading: { ...backups.reading, reasons: ['check_stale' as const], check_age_seconds: null } })[0]).toBe('backup.check_never')
  })

  it('Redis memory: used of max with the share, and the policy as code', () => {
    expect(alertFacts(redis, 'ar')).toEqual([{ key: 'memory', params: { used: '⁦1.7 GB⁩', max: '⁦2.0 GB⁩', percent: '⁦83%⁩' } }, { key: 'policy', params: {}, code: 'noeviction' }])
  })

  it('an unreadable source says why: known reasons in HQ words, an error class as code, none as a plain sentence', () => {
    expect(alertFacts(cacheUnknown, 'en')).toEqual([{ key: 'unreadable.noMaxmemory', params: {} }])
    expect(keys({ ...cacheUnknown, family: 'backups_stale', reason: 'backups.json is missing or unreadable' })).toEqual(['unreadable.noBackupStatus'])
    expect(keys({ ...cacheUnknown, reason: 'no reading' })).toEqual(['unreadable.noReading'])
    expect(alertFacts({ ...cacheUnknown, reason: 'RedisException' }, 'en')).toEqual([{ key: 'unreadable.error', params: {}, code: 'RedisException' }])
    expect(keys({ ...cacheUnknown, reason: null })).toEqual(['unreadable.noReason'])
  })

  it('an open alert that became unreadable keeps its last reading after the reason', () => {
    expect(keys({ ...queue, readable: false, reason: 'RedisException' })).toEqual(['unreadable.error', 'oldestJob', 'pendingJobs'])
  })

  it('skips fields the API left out', () => {
    expect(keys(alert({ key: 'redis.memory.queue', family: 'redis_memory', subject: 'queue', state: 'warn', reading: {} }))).toEqual([])
    expect(keys(alert({ key: 'scheduler.overdue', family: 'scheduler_overdue', state: 'alert', reading: { overdue_seconds: 0 } }))).toEqual([])
  })

  it('has every fact, title and state it can produce in both languages, with the same placeholders', () => {
    const all = [queue, webhooks, scheduler, backups, redis, cacheUnknown, { ...webhooks, reading: { pending: 1, oldest_seconds: 1, by_source: [{ source: 'whatsapp' as const, pending: 1, oldest_seconds: null }, { source: 'commerce' as const, pending: 1, oldest_seconds: 4 }] } },
      { ...backups, reading: { reasons: ['check_stale' as const], check_age_seconds: 9, last_backup_age_seconds: null, last_full_age_seconds: 5 } }, { ...backups, reading: { reasons: ['check_stale' as const], check_age_seconds: null } },
      { ...cacheUnknown, reason: 'x' }, { ...cacheUnknown, reason: null }, { ...cacheUnknown, reason: 'no reading' }, { ...cacheUnknown, reason: 'backups.json is missing or unreadable' }]
    for (const a of all) {
      for (const f of alertFacts(a, 'en')) {
        for (const messages of [en, ar]) {
          const message = text(messages, `health.alerts.fact.${f.key}`)
          expect(message, f.key).toBeTypeOf('string')
          for (const used of message.match(/\{(\w+)\}/g) ?? []) expect(Object.keys(f.params).map((p) => `{${p}}`), f.key).toContain(used)
        }
      }
    }
    for (const line of opsAlertLines([...all, alert({ key: 'queue.lag.q', family: 'queue_lag', subject: 'q', state: 'unknown', readable: false }), { ...redis, state: 'unknown' }, { ...cacheUnknown, state: 'warn' }, { ...scheduler, state: 'unknown' }, { ...webhooks, state: 'unknown' }, { ...backups, state: 'unknown' }], 'en').lines) {
      for (const messages of [en, ar]) {
        expect(text(messages, `health.alerts.title.${line.title}`), line.title).toBeTypeOf('string')
        expect(text(messages, `health.alerts.state.${line.held ? 'held' : line.state}`)).toBeTypeOf('string')
      }
    }
    for (const messages of [en, ar]) for (const k of ['stale', 'alert', 'held', 'unknown', 'warn', 'ok']) expect(text(messages, `health.alerts.say.${k}`)).toBeTypeOf('string')
  })
})

describe('opsAlertLines', () => {
  it('shows alert, then unknown, then warn, keeping the API order inside a state, and only counts the quiet ones', () => {
    const quiet = alert({ key: 'queue.lag.mail', family: 'queue_lag', subject: 'mail', reading: { queue: 'mail', pending: 0, oldest_seconds: null } })
    const view = opsAlertLines([redis, quiet, cacheUnknown, scheduler, webhooks, queue, backups], 'en')
    expect(view.lines.map((l) => l.key)).toEqual(['scheduler.overdue', 'queue.lag.default', 'backups.stale', 'redis.memory.cache', 'redis.memory.queue', 'webhooks.backlog'])
    expect(view.lines.map((l) => l.state)).toEqual(['alert', 'alert', 'alert', 'unknown', 'warn', 'warn'])
    expect(view).toMatchObject({ ok: 1, total: 7, stale: false, checkedAt: at })
  })

  it('is quiet when every check is ok, and empty before the first run', () => {
    expect(opsAlertLines([alert({ key: 'webhooks.backlog', family: 'webhooks_backlog' })], 'en')).toMatchObject({ lines: [], ok: 1, total: 1 })
    expect(opsAlertLines([], 'en')).toEqual({ lines: [], ok: 0, total: 0, stale: false, checkedAt: null })
    expect(opsAlertLines(undefined, 'en').total).toBe(0)
  })

  it('tones: red for an open alert, amber for a warning and for a held alert, neutral for unknown (never lime)', () => {
    const held = { ...queue, held: true, closes_after: '2026-12-14T11:00:00Z' }
    const [a, h, u, w] = opsAlertLines([queue, { ...held, key: 'queue.lag.mail' }, cacheUnknown, redis], 'en').lines
    expect([a!.tone, h!.tone, u!.tone, w!.tone]).toEqual(['danger', 'warning', 'neutral', 'warning'])
    expect(h).toMatchObject({ held: true, closesAfter: '2026-12-14T11:00:00Z' })
    expect(a).toMatchObject({ held: false, closesAfter: null, notifiedAt: at, subject: 'default', title: 'queue_lag' })
    expect(u!.title).toBe('unknown.redis_cache')
    expect(w!.title).toBe('redis_queue')
    // held only means something on an alert
    expect(opsAlertLines([{ ...redis, held: true, closes_after: at }], 'en').lines[0]).toMatchObject({ held: false, closesAfter: null, tone: 'warning' })
  })

  it('says once that the watch stopped, with its newest check', () => {
    const view = opsAlertLines([{ ...queue, stale: true, checked_at: '2026-12-14T09:00:00Z' }, alert({ key: 'webhooks.backlog', family: 'webhooks_backlog', stale: true, checked_at: '2026-12-14T09:30:00Z' })], 'en')
    expect(view).toMatchObject({ stale: true, checkedAt: '2026-12-14T09:30:00Z' })
  })
})

describe('opsAnnouncement', () => {
  it('names what is open per state, with no count and no time, so a poll announces nothing new', () => {
    const view = opsAlertLines([queue, { ...scheduler, held: true }, cacheUnknown, redis], 'en')
    expect(opsAnnouncement(view)).toEqual([{ key: 'alert', titles: ['queue.lag.default'] }, { key: 'held', titles: ['scheduler.overdue'] }, { key: 'unknown', titles: ['redis.memory.cache'] }, { key: 'warn', titles: ['redis.memory.queue'] }])
    const later = opsAlertLines([{ ...queue, reading: { queue: 'default', pending: 9999, oldest_seconds: 5000 } }, { ...scheduler, held: true }, cacheUnknown, redis], 'en')
    expect(opsAnnouncement(later)).toEqual(opsAnnouncement(view))
  })

  it('says the watch stopped first, and "all clear" when nothing is open', () => {
    expect(opsAnnouncement(opsAlertLines([{ ...queue, stale: true }], 'en')).map((k) => k.key)).toEqual(['stale', 'alert'])
    expect(opsAnnouncement(opsAlertLines([alert({ key: 'webhooks.backlog', family: 'webhooks_backlog' })], 'en'))).toEqual([{ key: 'ok', titles: [] }])
  })

  it('says a stopped watch once: when the failed-jobs region already said it, this one does not repeat it', () => {
    // it is one watch (platform:watch): both regions used to announce the stop
    const stopped = opsAlertLines([{ ...queue, stale: true }], 'en')
    expect(opsAnnouncement(stopped, true).map((k) => k.key)).toEqual(['alert'])
    // nothing else open: silent, not "all clear" (the readings are old)
    const quiet = opsAlertLines([alert({ key: 'webhooks.backlog', family: 'webhooks_backlog', stale: true })], 'en')
    expect(opsAnnouncement(quiet, true)).toEqual([])
    expect(opsAnnouncement(quiet).map((k) => k.key)).toEqual(['stale'])
    // the watch is back: "all clear" again
    expect(opsAnnouncement(opsAlertLines([alert({ key: 'webhooks.backlog', family: 'webhooks_backlog' })], 'en'), false)).toEqual([{ key: 'ok', titles: [] }])
    const health = readFileSync(join(__dirname, '../../app/pages/health.vue'), 'utf8')
    expect(health).toContain("opsAnnouncement(ops.value, announceKeys.value.includes('stale'))")
  })
})

describe('runbook links', () => {
  // GitHub's heading anchors: lower case, punctuation dropped, spaces to hyphens
  const slug = (heading: string) => heading.toLowerCase().replace(/[^\p{L}\p{N}\s_-]/gu, '').trim().replace(/\s/g, '-')
  const sections = (file: string) => readFileSync(join(__dirname, '../../../../docs/runbooks', file), 'utf8').split('\n').filter((l) => /^#{2,3} /.test(l)).map((l) => slug(l.replace(/^#+ /, '')))
  const headings = sections('ops-alerts.md')

  it('of the Go services point at their own runbook', () => {
    for (const a of go) expect(sections('go-services.md'), a.key).toContain(runbookAnchor(a))
  })

  it('point at a section that exists in docs/runbooks/ops-alerts.md', () => {
    const cases = [queue, webhooks, scheduler, backups, redis, { ...cacheUnknown, state: 'warn' as const }, cacheUnknown]
    for (const a of cases) expect(headings, a.key).toContain(runbookAnchor(a))
    expect(new Set(cases.map(runbookAnchor)).size).toBe(cases.length)
    expect(opsAlertLines([queue], 'en').lines[0]!.runbook).toBe(`${OPS_RUNBOOK}#queuelagqueue-a-queue-is-falling-behind`)
    expect(runbookAnchor(cacheUnknown)).toBe('unknown')
  })
})
