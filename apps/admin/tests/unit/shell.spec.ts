import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { NAV, chartScale, navGroups, navKeyFor, permissionGroups } from '../../app/utils/shell'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const app = join(import.meta.dirname, '../../app')
const read = (file: string) => readFileSync(join(app, file), 'utf8')
const at = (messages: unknown, key: string) => key.split('.').reduce<unknown>((node, k) => (node as Record<string, unknown> | undefined)?.[k], messages)

describe('navigation', () => {
  it('shows a staff member only what their permissions allow, and drops an empty group', () => {
    const support = navGroups((p) => ['platform.desk.view', 'platform.users.view'].includes(p))
    expect(support.map((g) => g.id)).toEqual(['support'])
    expect(support[0]!.items.map((i) => i.key)).toEqual(['overview', 'desk', 'users'])
    // no permission at all: the overview only
    expect(navGroups(() => false).flatMap((g) => g.items.map((i) => i.to))).toEqual(['/'])
    // everything: three groups, every destination once
    const all = navGroups(() => true)
    expect(all.map((g) => g.id)).toEqual(['support', 'platform', 'governance'])
    expect(all.flatMap((g) => g.items).length).toBe(12)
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
  it('rounds the top up to a readable number whose half is whole', () => {
    expect(chartScale(0)).toEqual({ top: 4, ticks: [0, 2, 4] })
    expect(chartScale(3)).toEqual({ top: 4, ticks: [0, 2, 4] })
    expect(chartScale(5).top).toBe(6)
    expect(chartScale(7).top).toBe(10)
    expect(chartScale(42).top).toBe(50)
    expect(chartScale(180).top).toBe(200)
    expect(chartScale(201).top).toBe(250)
    expect(chartScale(1234).top).toBe(2000)
    expect(chartScale(Number.NaN).top).toBe(4)
    for (const max of [1, 9, 13, 99, 250, 251, 7654]) {
      const { top, ticks } = chartScale(max)
      expect(top).toBeGreaterThanOrEqual(max)
      expect(Number.isInteger(ticks[1])).toBe(true)
    }
  })
})

describe('the shell and its first pages (WP4a)', () => {
  const pages = ['pages/index.vue', 'pages/workspaces/index.vue', 'pages/workspaces/[id].vue', 'pages/users/index.vue', 'pages/users/[id].vue', 'pages/desk/index.vue', 'pages/desk/[id].vue']
  const parts = ['layouts/default.vue', 'components/HqNav.vue', 'components/HqBarChart.vue', 'components/OpsAlertSummary.vue', 'components/NotesPanel.vue', 'components/WorkspaceTimeline.vue', 'components/WorkspaceDiagnostics.vue']

  it('announces nothing by hand: no role="alert", role="status" or aria-live (the kit components own the live regions)', () => {
    for (const file of [...pages, ...parts]) expect(read(file), file).not.toMatch(/role="(alert|status)"|aria-live/)
  })

  it('frames every page with the kit (UiPage, UiPageHeader) and no fixed gutters', () => {
    for (const file of pages) {
      const source = read(file)
      expect(source, file).toContain('<UiPage')
      expect(source, file).toContain('<UiPageHeader')
      expect(source, file).not.toMatch(/px-8 py-10|text-\[1[35]px\]/)
    }
  })

  it('gives every list its loading, empty and error states', () => {
    for (const file of ['pages/workspaces/index.vue', 'pages/users/index.vue', 'pages/desk/index.vue']) {
      const source = read(file)
      expect(source, file).toMatch(/<UiTable[\s\S]*:loading="loading"[\s\S]*:error="failed"/)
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
