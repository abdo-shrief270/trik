import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'

/*
 * HQ's screens follow live changes (`useLive`), or say here why they stand still: as apps/web/tests/unit/liveCoverage.spec.ts does for the
 * seller app. The areas are the API's (apps/api/config/live.php, `hq`).
 */
const root = join(__dirname, '../..')
const files = (dir: string): string[] => readdirSync(join(root, dir)).flatMap((f) => {
  const path = join(dir, f)
  if (statSync(join(root, path)).isDirectory()) return f === 'types' ? [] : files(path)
  return /\.(vue|ts)$/.test(f) ? [path] : []
})
const sources = files('app').map((path) => ({ path: relative('.', path), text: readFileSync(join(root, path), 'utf8') }))

const STILL: Record<string, string> = {
  'app/composables/useAdmin.ts': 'the client and the session',
  'app/composables/useFeatureActions.ts': 'what a press sends, compared with what is there now',
  'app/composables/useFeatureWords.ts': 'the plans\' names',
  'app/composables/useHqCounts.ts': 'useHqLive reads the numbers again',
  'app/composables/useStaffNames.ts': 'the staff\'s names',
  'app/components/HqCommandBar.vue': 'an answer to what somebody typed',
  'app/components/HqWorkspaceFind.vue': 'an answer to what somebody typed',
  'app/components/FailedJobs.vue': 'what somebody is working through: read again when they press; the counts above it are live',
  'app/components/ReleaseSchedule.vue': 'the choices of a form',
}
const LIVE = /\buseLive\(/

describe('every screen of HQ is live, or says why not', () => {
  it('each file that reads', () => {
    const silent = sources.filter(({ path, text }) => /\.GET\('/.test(text) && !LIVE.test(text) && !STILL[path]).map((f) => f.path)
    expect(silent, 'use useLive(area, read), or say why not in STILL').toEqual([])
    const needless = Object.keys(STILL).filter((path) => { const f = sources.find((s) => s.path === path); return !f || !/\.GET\('/.test(f.text) || LIVE.test(f.text) })
    expect(needless, 'these are live now, or gone: take them out of STILL').toEqual([])
  })

  it('names only areas the API has, and leaves none unheard', () => {
    const config = readFileSync(join(root, '../api/config/live.php'), 'utf8')
    const hq = config.slice(config.indexOf("'hq' => ["))
    const areas = new Set([...hq.slice(0, hq.indexOf("'tables' => [")).matchAll(/^ {12}'([a-z_]+)' =>/gm)].map((m) => m[1]!))
    expect(areas.size).toBeGreaterThan(10)
    const used = new Set(sources.flatMap(({ text }) => [...text.matchAll(/useLive\((\[[^\]]*\]|'[a-z_]+')/g)].flatMap((m) => [...m[1]!.matchAll(/'([a-z_]+)'/g)].map((x) => x[1]!))))
    expect([...used].filter((a) => !areas.has(a))).toEqual([])
    expect([...areas].filter((a) => !used.has(a))).toEqual([])
  })
})
