import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { NAV, chartScale, navGroups, navKeyFor, pagePermission, permissionGroups } from '../../app/utils/shell'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const app = join(import.meta.dirname, '../../app')
const read = (file: string) => readFileSync(join(app, file), 'utf8')
/** The page's one h1: UiFrame writes it from `title`, or the page writes its own in the title slot. */
const H1 = /<h1|<UiFrame[^>]* :title=/g
const at = (messages: unknown, key: string) => key.split('.').reduce<unknown>((node, k) => (node as Record<string, unknown> | undefined)?.[k], messages)

describe('navigation', () => {
  it('shows a staff member only what their permissions allow, and drops an empty group', () => {
    const support = navGroups((p) => ['platform.desk.view', 'platform.users.view'].includes(p))
    expect(support.map((g) => g.id)).toEqual(['customers'])
    expect(support[0]!.items.map((i) => i.key)).toEqual(['overview', 'users', 'desk'])
    // no permission at all: the overview only
    expect(navGroups(() => false).flatMap((g) => g.items.map((i) => i.to))).toEqual(['/'])
    // everything: four groups, every destination once
    const all = navGroups(() => true)
    expect(all.map((g) => g.id)).toEqual(['customers', 'system', 'money', 'company'])
    const paths = all.flatMap((g) => g.items.map((i) => i.to))
    expect(paths.length).toBe(16)
    expect(new Set(paths).size).toBe(16)
  })

  it('knows what a page needs before it is drawn, a detail page and Plans and features included', () => {
    for (const item of NAV.flatMap((g) => g.items)) expect(pagePermission(item.to)).toBe(item.permission)
    expect(pagePermission('/workspaces/1')).toBe('platform.workspaces.view')
    expect(pagePermission('/desk/1')).toBe('platform.desk.view')
    expect(pagePermission('/plans/features')).toBe('platform.workspaces.view')
    expect(pagePermission('/plans')).toBe('platform.plans.manage')
    expect(read('layouts/default.vue')).toMatch(/v-if="barred"[\s\S]*<slot v-else/)
  })

  it('gates every item but the overview behind a platform permission', () => {
    for (const item of NAV.flatMap((g) => g.items)) {
      if (item.to === '/') expect(item.permission).toBeNull()
      else expect(item.permission).toMatch(/^platform\.[a-z_]+\.[a-z_]+$/)
    }
  })

  it('names the section of a path for the phone top bar', () => {
    expect(navKeyFor('/')).toBe('overview')
    expect(navKeyFor('/workspaces')).toBe('workspaces')
    expect(navKeyFor('/workspaces/0f1e')).toBe('workspaces')
    expect(navKeyFor('/desk/42')).toBe('desk')
    expect(navKeyFor('/deletions')).toBe('deletions')
    expect(navKeyFor('/nowhere')).toBeNull()
  })

  it('has every nav and group label in both languages', () => {
    for (const messages of [en, ar]) {
      for (const g of NAV) {
        expect(at(messages, `nav.groups.${g.id}`), g.id).toBeTruthy()
        for (const item of g.items) expect(at(messages, `nav.${item.key}`), item.key).toBeTruthy()
      }
    }
  })
})

describe('permissions in words', () => {
  it('groups permissions by area in a fixed order and keeps unknown ones', () => {
    const groups = permissionGroups(['platform.users.view', 'platform.desk.view', 'platform.desk.reply', 'platform.future.thing', 'odd'])
    expect(groups.map((g) => g.area)).toEqual(['desk', 'users', 'other'])
    expect(groups[0]!.lines).toEqual([{ slug: 'platform.desk.reply', key: 'desk.reply' }, { slug: 'platform.desk.view', key: 'desk.view' }])
    expect(groups[2]!.lines).toEqual([{ slug: 'odd', key: '' }, { slug: 'platform.future.thing', key: '' }])
    expect(permissionGroups(null)).toEqual([])
  })

  it('has a label for every permission the API grants today, in both languages', () => {
    const granted = ['accounts.manage', 'accounts.suspend', 'audit.view', 'billing.manage', 'deletions.approve', 'deletions.request', 'desk.assign', 'desk.reply', 'desk.view', 'diagnostics.view', 'flags.manage', 'lab.run', 'limits.above_ceiling', 'maintenance.manage', 'notes.write', 'staff.manage', 'staff.view', 'support.break_glass', 'support.session', 'users.audit', 'users.view', 'workspaces.view']
    for (const messages of [en, ar]) {
      for (const key of granted) {
        expect(at(messages, `shell.permissions.${key}`), key).toBeTruthy()
        expect(at(messages, `shell.areas.${key.split('.')[0]}`), key).toBeTruthy()
      }
      expect(at(messages, 'shell.areas.other')).toBeTruthy()
    }
    // every permission falls in a named area, never in "other"
    expect(permissionGroups(granted.map((k) => `platform.${k}`)).map((g) => g.area)).not.toContain('other')
  })
})

describe('chart scale', () => {
  it('draws gridlines a round step apart, the top at or above the largest value', () => {
    expect(chartScale(0)).toEqual({ top: 4, ticks: [0, 2, 4] })
    expect(chartScale(3)).toEqual({ top: 4, ticks: [0, 2, 4] })
    expect(chartScale(5).ticks).toEqual([0, 1, 2, 3, 4, 5])
    expect(chartScale(7).ticks).toEqual([0, 2, 4, 6, 8])
    // 25 used to be 0 / 13 / 26
    expect(chartScale(25)).toEqual({ top: 25, ticks: [0, 5, 10, 15, 20, 25] })
    expect(chartScale(26).ticks).toEqual([0, 10, 20, 30])
    expect(chartScale(42).ticks).toEqual([0, 10, 20, 30, 40, 50])
    expect(chartScale(180).ticks).toEqual([0, 50, 100, 150, 200])
    expect(chartScale(201).top).toBe(250)
    expect(chartScale(1234).ticks).toEqual([0, 500, 1000, 1500])
    expect(chartScale(Number.NaN).top).toBe(4)
  })

  it('never draws a fraction, never more than five steps, and starts at zero', () => {
    for (const max of [1, 4, 5, 6, 9, 13, 25, 99, 100, 101, 250, 251, 999, 7654, 123456]) {
      const { top, ticks } = chartScale(max)
      expect(top, String(max)).toBeGreaterThanOrEqual(max)
      expect(ticks[0]).toBe(0)
      expect(ticks.at(-1)).toBe(top)
      expect(ticks.length, String(max)).toBeGreaterThanOrEqual(3)
      expect(ticks.length, String(max)).toBeLessThanOrEqual(6)
      const step = ticks[1]! - ticks[0]!
      expect(String(step), String(max)).toMatch(/^[125]0*$/)
      for (const [i, tick] of ticks.entries()) expect(tick).toBe(i * step)
    }
  })
})

describe('the shell and its first pages (WP4a)', () => {
  const pages = ['pages/index.vue', 'pages/workspaces/index.vue', 'pages/workspaces/[id].vue', 'pages/users/index.vue', 'pages/users/[id].vue', 'pages/desk/index.vue', 'pages/desk/[id].vue']
  const parts = ['layouts/default.vue', 'components/HqNav.vue', 'components/HqBarChart.vue', 'components/OpsAlertSummary.vue', 'components/NotesPanel.vue', 'components/WorkspaceTimeline.vue', 'components/WsChannels.vue', 'components/DeskQueue.vue']

  it('announces nothing by hand: no role="alert", role="status" or aria-live (the kit components own the live regions)', () => {
    for (const file of [...pages, ...parts]) expect(read(file), file).not.toMatch(/role="(alert|status)"|aria-live/)
  })

  it('frames every page with the kit (UiFrame, one h1) and no fixed gutters', () => {
    for (const file of pages) {
      const source = read(file)
      expect(source, file).toContain('<UiFrame')
      expect(source.match(H1), file).toHaveLength(1)
      expect(source, file).not.toMatch(/px-8 py-10|text-\[1[35]px\]/)
    }
  })

  it('gives every list its loading, empty and error states', () => {
    for (const file of ['pages/workspaces/index.vue', 'pages/users/index.vue', 'components/DeskQueue.vue']) {
      const source = read(file)
      expect(source, file).toMatch(file.startsWith('pages') ? /<HqTable[\s\S]*:loading="loading"[\s\S]*:error="failed"/ : /v-if="failed"[\s\S]*<UiSkeletonRows v-else-if="loading/)
      expect(source, file).toContain('<UiEmptyState')
      expect(source, file).toMatch(/<UiErrorState[^>]*@retry/)
    }
  })

  it('keeps the drawer a native dialog (focus trap, Esc, focus return) and the sidebar sticky', () => {
    const layout = read('layouts/default.vue')
    expect(layout).toContain('useDialog(drawer)')
    expect(layout).toMatch(/<dialog[\s\S]*@cancel="onCancel"/)
    expect(layout).toMatch(/<aside class="sticky top-0[^"]*h-dvh/)
    expect(layout).toContain('<StepUpDialog />')
    expect(read('components/HqNav.vue')).toContain("navActive(route.path, item.to) ? 'page' : undefined")
  })
})

describe('the remaining pages (WP4b)', () => {
  const framed = ['pages/health.vue', 'pages/operations.vue', 'pages/status.vue', 'pages/announcements.vue', 'pages/lab.vue', 'pages/deletions/index.vue', 'pages/audit.vue', 'pages/staff.vue']
  const all = [...framed, 'pages/sign-in.vue']
  const parts = ['components/ActionDialog.vue', 'components/HqDateTimeField.vue', 'components/HqDetailSkeleton.vue']

  it('announces nothing by hand: the only hand-made live region is HqAnnounce', () => {
    for (const file of [...all, ...parts]) expect(read(file), file).not.toMatch(/role="(alert|status)"|aria-live/)
    expect(read('components/HqAnnounce.vue')).toContain('role="status"')
  })

  it('frames every page with the kit (UiFrame, one h1), with no fixed gutters, raw controls or off-token sizes', () => {
    for (const file of framed) {
      const source = read(file)
      expect(source, file).toContain('<UiFrame')
    }
    for (const file of all) {
      const source = read(file)
      expect(source, file).not.toMatch(/px-8 py-10|text-\[1[35]px\]|min-w-\[\d/)
      expect(source, file).not.toMatch(/<select|<input|<textarea|<table/)
      expect(source, file).not.toMatch(/bg-white|window\.confirm|[^.\w]confirm\(t\(/)
      expect(source.match(H1), file).toHaveLength(1)
    }
  })

  it('gives every list its loading, empty and error states', () => {
    for (const file of ['pages/audit.vue', 'pages/staff.vue', 'components/FailedJobs.vue', 'pages/announcements.vue', 'pages/deletions/index.vue']) {
      const source = read(file)
      expect(source, file).toMatch(/<HqTable[\s\S]*:loading="[\s\S]*:error="/)
      expect(source, file).toContain('<UiEmptyState')
      expect(source, file).toMatch(/<UiErrorState[^>]*@retry/)
    }
    for (const file of ['pages/operations.vue', 'pages/status.vue', 'pages/health.vue', 'pages/lab.vue']) {
      const source = read(file)
      expect(source, file).toMatch(/<UiErrorState[^>]*@retry/)
      expect(source, file).toContain('<UiEmptyState')
      expect(source, file).toMatch(/<HqDetailSkeleton|<UiSkeleton/)
    }
  })

  it('gives every table its phone layout, so no HQ page scrolls sideways', () => {
    const files = readdirSync(app, { recursive: true, encoding: 'utf8' }).filter((f) => f.endsWith('.vue') && !f.endsWith('HqTable.vue'))
    // HqTable is the kit table with compact phone rows; a plain UiTable still has to stack
    for (const f of files) for (const table of read(f).match(/<UiTable\s(?:"[^"]*"|[^">])*>/g) ?? []) expect(table, f).toMatch(/\sstack[\s>]/)
    const tables = files.flatMap((f) => (read(f).match(/<HqTable\s[\s\S]*?<\/HqTable>/g) ?? []).map((table) => ({ f, table })))
    expect(tables.length).toBeGreaterThan(30)
    for (const { f, table } of tables) expect(table, f).toContain('<template #phone="{ row }"><HqRow')
    expect(read('components/HqTable.vue')).toMatch(/<UiTable[\s\S]*\sstack\s/)
  })

  it('asks before deleting a lab environment with the kit dialog, and says the result in a toast', () => {
    const lab = read('pages/lab.vue')
    expect(lab).toMatch(/await confirm\(\{ title: t\('lab\.delete'\), .*tone: 'danger' \}\)/)
    expect(lab).toContain("toast.error(")
    for (const file of ['pages/status.vue', 'components/IncidentForm.vue', 'components/AnnouncementForm.vue', 'pages/deletions/index.vue', 'components/FailedJobs.vue']) expect(read(file), file).toContain('useToast().success(')
  })

  it('names the navigation without a heading: nothing comes before the page h1', () => {
    const nav = read('components/HqNav.vue')
    expect(nav).not.toMatch(/<h[1-6]/)
    expect(nav).toContain(`:aria-label="t('nav.main')"`)
    expect(read('layouts/default.vue')).not.toMatch(/<h[1-6]/)
  })

  it('keeps the desk counts fresh after more pages are loaded, without dropping the rows', () => {
    const desk = read('components/DeskQueue.vue')
    expect(desk).toMatch(/if \(items\.value\.length > 50\) refreshCounts\(\)\s+else load\(undefined, true\)/)
    const refresh = desk.slice(desk.indexOf('async function refreshCounts'), desk.indexOf('function refresh()'))
    expect(refresh).toContain('counts.value = res.meta.counts')
    expect(refresh).not.toContain('items.value')
  })

  it('has every key the pages use under states.*, in both languages', () => {
    const used = new Set<string>()
    for (const file of [...all, 'components/DeskQueue.vue', 'pages/index.vue', 'pages/workspaces/index.vue', 'pages/users/index.vue']) for (const m of read(file).matchAll(/t\('(states\.[\w.]+)'/g)) used.add(m[1]!)
    expect(used.size).toBeGreaterThan(30)
    for (const messages of [en, ar]) for (const key of used) expect(typeof at(messages, key), key).toBe('string')
  })
})

