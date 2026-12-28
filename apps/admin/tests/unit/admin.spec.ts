import { describe, expect, it } from 'vitest'
import { baseCompile } from '@intlify/message-compiler'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { cronWords, auditSummary, clockTime, drillDuration, drillResult, drillRows, repoHealth, failed24hCapped, failedJobsProblemKey, failedJobsSearchState, searchedBackTo, failureKind, formatCount, groupScenarios, hasPermission, intlLocale, labRunning, labTone, navActive, relativeTime, shortJob, timelineDetail, timelineTone, toProblem, ApiError, userActionProblemKey, watchAnnouncement, watchLines } from '../../app/utils/admin'
import type { FailedJobsWatch } from '../../app/utils/admin'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

describe('failures', () => {
  it('treats a hidden 404 and an ended session as signed out, a step-up as a step-up', () => {
    expect(failureKind(toProblem(404, { code: 'not-found' }))).toBe('signed-out')
    expect(failureKind(toProblem(404, '<html>not found</html>'))).toBe('signed-out')
    expect(failureKind(toProblem(404, { code: 'unknown-limit-key' }))).toBe('other')
    expect(failureKind(toProblem(401, { code: 'admin-session-expired' }))).toBe('signed-out')
    expect(failureKind(toProblem(401, { code: 'step-up-required' }))).toBe('step-up')
    expect(failureKind(toProblem(403, { code: 'missing-permission' }))).toBe('other')
    expect(failureKind(toProblem(422, { code: 'validation-failed' }))).toBe('other')
  })

  it('says the user-action problems it knows in its own words, in both languages', () => {
    expect(userActionProblemKey(new ApiError(toProblem(429, { code: 'resend-throttled', detail: 'x' })))).toBe('actions.user.resendThrottled')
    for (const messages of [en, ar]) expect(messages.actions.user.resendThrottled).toContain('{n}')
    expect(userActionProblemKey(new ApiError(toProblem(409, { code: 'own-account' })))).toBe('actions.ownAccount')
    expect(userActionProblemKey(new ApiError(toProblem(403, { code: 'staff-account' })))).toBe('actions.staffAccount')
    expect(userActionProblemKey(new ApiError(toProblem(429, { code: 'too-many-attempts' })))).toBeNull()
    expect(userActionProblemKey(null)).toBeNull()
    for (const messages of [en, ar]) {
      expect(messages.actions.user.resendThrottled).toBeTruthy()
      expect(messages.actions.ownAccount).toBeTruthy()
      expect(messages.actions.staffAccount).toBeTruthy()
    }
  })

  it('reads problem+json, and anything else from a proxy', () => {
    expect(toProblem(422, { code: 'invalid-credentials', detail: 'x' })).toMatchObject({ status: 422, code: 'invalid-credentials', detail: 'x' })
    expect(toProblem(502, '<html>bad gateway</html>').code).toBe('server-error')
    expect(toProblem(0, null).code).toBe('network')
  })
})

describe('permissions and audit lines', () => {
  it('checks a permission in the staff list', () => {
    expect(hasPermission(['platform.audit.view'], 'platform.audit.view')).toBe(true)
    expect(hasPermission(['platform.audit.view'], 'platform.staff.view')).toBe(false)
    expect(hasPermission(undefined, 'platform.audit.view')).toBe(false)
  })

  it('summarises an audit event', () => {
    expect(auditSummary({ action: 'request', request: { method: 'GET', path: '/v1/admin/me' }, data: { status: 200 } })).toBe('GET /v1/admin/me · 200')
    expect(auditSummary({ action: 'staff.granted' })).toBe('staff.granted')
  })
})

describe('system lab', () => {
  it('never shows a run in lime, and polls only moving runs', () => {
    expect([labTone('passed'), labTone('failed'), labTone('sent'), labTone('queued')]).toEqual(['success', 'danger', 'warning', 'warning'])
    expect([labRunning('queued'), labRunning('sent'), labRunning('passed'), labRunning('failed')]).toEqual([true, true, false, false])
  })

  it('groups scenarios by source in a fixed order, unknown sources last', () => {
    const groups = groupScenarios([{ source: 'easyorders' }, { source: 'beon' }, { source: 'whatsapp' }, { source: 'shopify' }, { source: 'whatsapp' }])
    expect(groups.map((g) => g.source)).toEqual(['whatsapp', 'shopify', 'easyorders', 'beon'])
    expect(groups[0]!.items).toHaveLength(2)
  })
})

describe('accounts screens', () => {
  it('marks a nav item active on its own page and the pages below it, never "/" for everything', () => {
    expect([navActive('/workspaces', '/workspaces'), navActive('/workspaces/01a2', '/workspaces'), navActive('/workspaces-x', '/workspaces')]).toEqual([true, true, false])
    expect([navActive('/', '/'), navActive('/users', '/')]).toEqual([true, false])
  })

  it('says how long ago, in both languages', () => {
    const now = Date.parse('2026-11-29T12:00:00Z')
    expect(relativeTime('2026-11-29T11:48:00Z', 'en', now)).toBe('12 minutes ago')
    expect(relativeTime('2026-11-26T12:00:00Z', 'en', now)).toBe('3 days ago')
    expect(relativeTime('2026-11-29T12:00:00Z', 'en', now)).toBe('this minute')
    expect(relativeTime('2026-11-26T12:00:00Z', 'ar', now)).toContain('3') // Western digits in Arabic too (brand book)
    expect(relativeTime('2026-11-26T12:00:00Z', 'ar', now)).not.toMatch(/[\u0660-\u0669]/)
  })
})

describe('restore drills (#352)', () => {
  it('says whether each repository restored, failed or was never drilled', () => {
    expect(drillResult({ at: '2026-12-01T02:00:00+00:00', ok: true })).toEqual({ key: 'drillPassed', tone: 'success' })
    expect(drillResult({ at: '2026-12-01T02:00:00+00:00', ok: false })).toEqual({ key: 'drillFailed', tone: 'danger' })
    expect(drillResult({ at: null, ok: null })).toEqual({ key: 'drillNever', tone: 'neutral' })
    for (const r of [drillResult({ at: null, ok: null }), drillResult({ at: 'x', ok: true })]) expect(en.ops[r.key]).toBeTruthy()
  })

  it('reads the old flat drill when the API predates `drills`, and never throws', () => {
    const drill = { repo: 1, at: '2026-12-01T02:00:00+00:00', seconds: 41, ok: true, due: false }
    expect(drillRows({ drill })).toEqual([{ ...drill, kind: 'local' }])
    expect(drillRows({ drill: { ...drill, repo: 2 } })[0]?.kind).toBe('offsite')
    expect(drillRows({ drill: null })).toEqual([])
    expect(drillRows({})).toEqual([])
    expect(drillRows({ drills: null, drill })).toHaveLength(1)
    const rows = [{ ...drill, kind: 'local' as const }]
    expect(drillRows({ drills: rows, drill: null })).toBe(rows)
    expect(drillRows({ drills: [] , drill })).toEqual([])
  })

  it('marks which repository is unhealthy, and nothing when unknown', () => {
    expect(repoHealth(true)).toEqual({ key: 'repoOk', tone: 'success' })
    expect(repoHealth(false)).toEqual({ key: 'repoFailing', tone: 'danger' })
    expect([repoHealth(null), repoHealth(undefined)]).toEqual([null, null])
    for (const l of [en, ar]) expect([l.ops.repoOk, l.ops.repoFailing].every(Boolean)).toBe(true)
  })

  it('shows a short drill in seconds and a long one in minutes', () => {
    expect(drillDuration(12.34)).toEqual({ key: 'took', m: 0, s: 12.3 })
    expect(drillDuration(119.96)).toEqual({ key: 'took', m: 0, s: 120 })
    expect(drillDuration(301.1)).toEqual({ key: 'tookMin', m: 5, s: 1 })
    expect(drillDuration(3600)).toEqual({ key: 'tookMin', m: 60, s: 0 })
    expect([drillDuration(null), drillDuration(-1), drillDuration(Number.NaN)]).toEqual([null, null, null])
  })
})

describe('timeline', () => {
  it('colours problems and staff actions', () => {
    expect([timelineTone('messages.failed'), timelineTone('store.problems'), timelineTone('staff.flags.changed'), timelineTone('number.connected')]).toEqual(['danger', 'danger', 'staff', 'plain'])
  })

  it('says what an event carries, in one line', () => {
    expect(timelineDetail('messages.failed', { count: 12, code: '131026' })).toBe('×12 · 131026')
    expect(timelineDetail('staff.flags.changed', { actor: 'salma@trik', reason: 'pilot week 1' })).toBe('“pilot week 1” · salma@trik')
    expect(timelineDetail('team.member.invited', { actor_id: 'u1', subject_user_id: 'u2' })).toBe('')
  })
})

describe('failed-jobs watch', () => {
  const quiet: FailedJobsWatch = {
    state: 'ok', since: '2026-12-13T09:00:00Z', checked_at: '2026-12-13T10:00:00Z', stale: false, notified_at: null,
    failed_last_5m: 0, by_queue: [], top_jobs: [], sampled: false, total_state: 'ok', total_estimate: 1200, total_bytes: 4e6, held: false, closes_after: null, total_held: false, total_closes_after: null,
  }
  const failing = (over: Partial<FailedJobsWatch>): FailedJobsWatch => ({
    ...quiet,
    since: '2026-12-13T09:50:00Z',
    failed_last_5m: 40,
    by_queue: [{ queue: 'default', count: 31, lab: false }, { queue: 'lab', count: 9, lab: true }, { queue: 'whatsapp', count: 0, lab: false }],
    top_jobs: [
      { job: 'Modules\\Inbox\\Application\\Jobs\\SendReply', count: 25, lab: 0 },
      { job: 'Modules\\Lab\\Jobs\\RunScenario', count: 9, lab: 9 },
      { job: 'unknown', count: 6, lab: 0 },
    ],
    ...over,
  })

  it('says quietly that the watch has not run yet', () => {
    expect(watchLines(null)).toEqual([{ kind: 'never' }])
    expect(watchLines(undefined)).toEqual([{ kind: 'never' }])
  })

  it('stays quiet when all is well: only when it last checked', () => {
    expect(watchLines(quiet)).toEqual([{ kind: 'ok', checkedAt: '2026-12-13T10:00:00Z' }])
  })

  it('warns in amber, with the count, the top jobs and the queues that failed', () => {
    const [line, ...rest] = watchLines(failing({ state: 'warn', failed_last_5m: 3 }))
    expect(rest).toEqual([])
    expect(line).toMatchObject({ kind: 'rate', tone: 'warning', state: 'warn', count: 3, sampled: false })
    if (line?.kind !== 'rate') throw new Error('rate line expected')
    expect(line.queues.map((q) => q.queue)).toEqual(['default', 'lab']) // empty queues left out
  })

  it('alerts in red, with since when, short job names, the lab share and whether the owners were told', () => {
    const [line] = watchLines(failing({ state: 'alert', sampled: true, notified_at: '2026-12-13T09:51:00Z' }))
    expect(line).toMatchObject({ kind: 'rate', tone: 'danger', state: 'alert', count: 40, since: '2026-12-13T09:50:00Z', notifiedAt: '2026-12-13T09:51:00Z', sampled: true })
    if (line?.kind !== 'rate') throw new Error('rate line expected')
    expect(line.jobs.map((j) => [j.short, j.count, j.lab])).toEqual([['SendReply', 25, 0], ['RunScenario', 9, 9], ['unknown', 6, 0]])
    expect(line.jobs[0]!.job).toBe('Modules\\Inbox\\Application\\Jobs\\SendReply') // the full name, for the tooltip
    expect(line.queues.find((q) => q.queue === 'lab')?.lab).toBe(true)
  })

  it('says calmly that failures dropped while the alert is held open, and until when', () => {
    const [line] = watchLines(failing({ state: 'alert', failed_last_5m: 0, notified_at: '2026-12-13T09:51:00Z', held: true, closes_after: '2026-12-13T10:51:00Z' }))
    expect(line).toMatchObject({ kind: 'rate', tone: 'warning', state: 'alert', count: 0, held: true, closesAfter: '2026-12-13T10:51:00Z' })
    expect(watchAnnouncement(line ? [line] : [])).toEqual(['held'])
    // an alert that is not held stays red, and a closing time only means something while held
    expect(watchLines(failing({ state: 'alert', closes_after: '2026-12-13T10:51:00Z' }))[0]).toMatchObject({ tone: 'danger', held: false, closesAfter: null })
    expect(watchLines(failing({ state: 'warn', held: true }))[0]).toMatchObject({ tone: 'warning', held: false })
    expect(clockTime('2026-12-13T10:51:00Z', 'en')).toBe('12:51') // Cairo time
    expect(clockTime('2026-12-13T10:51:00Z', 'ar')).toBe('12:51')
  })

  it('says calmly that the rows kept are back under the line while that alert is held open', () => {
    const lines = watchLines({ ...quiet, total_state: 'alert', total_estimate: 0, total_bytes: 9e4, total_held: true, total_closes_after: '2026-12-13T10:51:00Z' })
    expect(lines).toEqual([{ kind: 'total', tone: 'warning', estimate: 0, bytes: 9e4, held: true, closesAfter: '2026-12-13T10:51:00Z' }])
    expect(watchAnnouncement(lines)).toEqual(['totalHeld'])
    expect(watchLines({ ...quiet, total_state: 'alert', total_closes_after: '2026-12-13T10:51:00Z' })[0]).toMatchObject({ tone: 'danger', held: false, closesAfter: null })
  })

  it('says first that the watch stopped, then what it last saw', () => {
    expect(watchLines({ ...quiet, stale: true })).toEqual([{ kind: 'stale', tone: 'danger', checkedAt: '2026-12-13T10:00:00Z' }])
    expect(watchLines(failing({ state: 'alert', stale: true })).map((l) => l.kind)).toEqual(['stale', 'rate'])
  })

  it('alerts when too many failed jobs are kept, with or without an estimate', () => {
    expect(watchLines({ ...quiet, total_state: 'alert', total_estimate: 4_800_000, total_bytes: 9e9 })).toEqual([{ kind: 'total', tone: 'danger', estimate: 4_800_000, bytes: 9e9, held: false, closesAfter: null }])
    expect(watchLines({ ...quiet, total_state: 'alert', total_estimate: null })[0]).toMatchObject({ kind: 'total', estimate: null })
    expect(watchLines(failing({ state: 'alert', stale: true, total_state: 'alert' })).map((l) => l.kind)).toEqual(['stale', 'rate', 'total'])
  })

  it('announces only the states, never a count or a time, so a poll that moves them stays silent', () => {
    expect(watchAnnouncement(watchLines(null))).toEqual([])
    expect(watchAnnouncement(watchLines(quiet))).toEqual(['ok']) // an alert closing is heard; the page speaks it only after a warning
    expect(watchAnnouncement(watchLines(failing({ state: 'warn', failed_last_5m: 3 })))).toEqual(['warn'])
    const before = watchAnnouncement(watchLines(failing({ state: 'alert', stale: true, total_state: 'alert' })))
    const later = watchAnnouncement(watchLines(failing({ state: 'alert', stale: true, total_state: 'alert', failed_last_5m: 900, checked_at: '2026-12-13T10:30:00Z', notified_at: '2026-12-13T10:01:00Z' })))
    expect(before).toEqual(['stale', 'alert', 'total'])
    expect(later).toEqual(before)
    for (const key of [...before, 'ok' as const]) expect([en.health.watch.say[key], ar.health.watch.say[key]].join(' ')).not.toMatch(/[\d\u0660-\u0669{]/)
  })

  it('never uses lime', () => {
    const tones = watchLines(failing({ state: 'alert', stale: true, total_state: 'alert' })).map((l) => ('tone' in l ? l.tone : null))
    expect(tones.every((tone) => tone === 'danger' || tone === 'warning')).toBe(true)
  })

  it('shortens job classes and formats counts in the UI language', () => {
    expect(shortJob('Modules\\Inbox\\Jobs\\SendReply')).toBe('SendReply')
    expect(shortJob('unknown')).toBe('unknown')
    expect(shortJob('')).toBe('')
    expect(formatCount(4_800_000, 'en')).toBe('4,800,000')
    expect(formatCount(1000, 'ar')).toBe('1,000') // Western digits in Arabic too (brand book)
    expect(formatCount(4_800_000, 'ar')).toBe('4,800,000')
  })

  it('marks the 24-hour counts as lower bounds once they reach the cap', () => {
    expect(failed24hCapped([{ failed: 60_000 }, { failed: 40_000 }])).toBe(false)
    expect(failed24hCapped([{ failed: 60_000 }, { failed: 40_001 }])).toBe(true)
  })
})

describe('locale files', () => {
  const messages = (node: unknown, prefix = ''): [string, string][] =>
    typeof node === 'string'
      ? [[prefix, node]]
      : node && typeof node === 'object'
        ? Object.entries(node).flatMap(([k, v]) => messages(v, prefix ? `${prefix}.${k}` : k))
        : []

  it.each([['ar', ar], ['en', en]] as const)('every %s message compiles', (_lang, locale) => {
    const broken: string[] = []
    for (const [key, text] of messages(locale)) baseCompile(text, { onError: () => broken.push(key) })
    expect(broken).toEqual([])
  })

  it('has the same keys in both languages', () => {
    const keys = (l: unknown) => messages(l).map(([k]) => k).sort()
    expect(keys(ar)).toEqual(keys(en))
  })
})

describe('Western digits (brand book)', () => {
  const indic = /[\u0660-\u0669\u06F0-\u06F9]/ // Arabic-Indic and Eastern Arabic-Indic digits
  const strings = (o: unknown, path = ''): [string, string][] =>
    typeof o === 'string' ? [[path, o]] : o && typeof o === 'object' ? Object.entries(o).flatMap(([k, v]) => strings(v, path ? `${path}.${k}` : k)) : []

  it('uses no Arabic-Indic digit in any Arabic string', () => {
    expect(strings(ar).filter(([, s]) => indic.test(s)).map(([k]) => k)).toEqual([])
  })

  it('formats numbers, dates and relative times with Western digits in Arabic', () => {
    const at = new Date('2026-12-13T09:05:00Z')
    expect(intlLocale('ar')).toBe('ar-EG-u-nu-latn')
    expect(new Intl.DateTimeFormat(intlLocale('ar'), { dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Africa/Cairo' }).format(at)).not.toMatch(indic)
    expect(new Intl.NumberFormat(intlLocale('ar')).format(1234567)).toBe('1,234,567')
  })

  // every Intl formatter in HQ goes through intlLocale(): a plain 'ar-EG' prints Arabic-Indic digits
  function sources(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
      const path = join(dir, name)
      return statSync(path).isDirectory() ? (name === 'types' ? [] : sources(path)) : /\.(vue|ts)$/.test(path) ? [path] : []
    })
  }
  it.each(sources(join(__dirname, '../../app')))('%s names no Arabic locale without Western digits', (file) => {
    expect(readFileSync(file, 'utf8').match(/['"`]ar-EG['"`]|Intl\.\w+\(\s*['"`]ar/g) ?? []).toEqual([])
  })
})

describe('failed-jobs list problems', () => {
  it('maps the filter timeout to its inline message, in both languages', () => {
    const key = failedJobsProblemKey(new ApiError(toProblem(503, { code: 'failed-jobs-filter-timeout' })))
    expect(key).toBe('health.jobs.filterTimeout')
    expect(en.health.jobs.filterTimeout).toBeTruthy()
    expect(ar.health.jobs.filterTimeout).toBeTruthy()
  })
  it('leaves every other failure to the generic handling', () => {
    expect(failedJobsProblemKey(new ApiError(toProblem(503, { code: 'maintenance' })))).toBeNull()
    expect(failedJobsProblemKey(new ApiError(toProblem(500, null)))).toBeNull()
    expect(failedJobsProblemKey(new Error('x'))).toBeNull()
  })
})

describe('failed-jobs search state (#504)', () => {
  const at = '2026-12-14T07:30:00+00:00'
  it('offers more after a full page, keeps searching after a partial one, says how far back', () => {
    expect(failedJobsSearchState({ next_cursor: 'c', partial: false, searched_back_to: at }, 50, true)).toEqual({ kind: 'more' })
    expect(failedJobsSearchState({ next_cursor: 'c', partial: true, searched_back_to: at }, 3, true)).toEqual({ kind: 'searched', at })
    expect(failedJobsSearchState({ next_cursor: 'c', partial: true, searched_back_to: at }, 0, true)).toEqual({ kind: 'noMatch', at })
    expect(failedJobsSearchState({ next_cursor: 'c', partial: true, searched_back_to: at }, 0, false)).toEqual({ kind: 'noMatch', at }) // ?queue= alone
  })
  it('tells a search that found nothing in the window from an empty list and from the end of the results', () => {
    expect(failedJobsSearchState({ next_cursor: null, partial: false, searched_back_to: at }, 0, true)).toEqual({ kind: 'none' })
    expect(failedJobsSearchState({ next_cursor: null, partial: false, searched_back_to: null }, 0, false)).toEqual({ kind: 'empty' })
    expect(failedJobsSearchState({ next_cursor: null, partial: false, searched_back_to: at }, 7, true)).toEqual({ kind: 'end' })
    expect(failedJobsSearchState(null, 0, true)).toEqual({ kind: 'none' })
    expect(failedJobsSearchState({ next_cursor: 'c', partial: false, searched_back_to: null }, 25, false)).toEqual({ kind: 'more' })
  })
  it('writes the time in Cairo, Western digits, isolated, in both languages', () => {
    const en = searchedBackTo(at, 'en')
    const ar = searchedBackTo(at, 'ar')
    for (const s of [en, ar]) {
      expect(s.startsWith('\u2068') && s.endsWith('\u2069')).toBe(true)
      expect(s).toMatch(/09:30/) // UTC+2
      expect(s).not.toMatch(/[\u0660-\u0669]/)
    }
    expect(en).toMatch(/14/)
    expect(ar).toMatch(/[\u0600-\u06FF]/)
  })
  it('has the sentences in both languages', () => {
    for (const key of ['searchedBack', 'noMatchBack', 'keepSearching', 'noneWindow'] as const) {
      expect(en.health.jobs[key]).toBeTruthy()
      expect(ar.health.jobs[key]).toBeTruthy()
    }
    expect(en.health.jobs.searchedBack).toContain('{when}')
    expect(ar.health.jobs.noMatchBack).toContain('{when}')
  })
})

describe('the schedule in words', () => {
  it('says the plain intervals, and leaves a daily or odd line as it is (its time zone is not ours to guess)', () => {
    expect(cronWords('* * * * *')).toEqual({ key: 'minute', n: 1 })
    expect(cronWords('*/15 * * * *')).toEqual({ key: 'minutes', n: 15 })
    expect(cronWords('7 * * * *')).toEqual({ key: 'hour', n: 1 })
    for (const line of ['0 9 * * *', '0 0 * * 0', '', '*/5 8 * * *']) expect(cronWords(line)).toBeNull()
  })
})

describe('what ends a staff session', () => {
  it('is only the API saying so: a 429, a lost network or a deploy never signs anyone out', () => {
    for (const [status, code] of [[429, 'rate-limited'], [0, 'network'], [500, 'server-error'], [502, 'unknown'], [503, 'maintenance']] as const) {
      expect(failureKind({ status, code }), String(status)).toBe('other')
    }
    expect(failureKind({ status: 401, code: 'unauthenticated' })).toBe('signed-out')
  })
})
