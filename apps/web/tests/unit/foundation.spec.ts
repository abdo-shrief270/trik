import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { allow3D, bulkCollapseDelay, changedRows, CONFIRM_TIMELINE, confirmPhase, countUpValue, easeOutExpo, listShouldAnimate, MAX_MOVING_ROWS, MOTION, tiltAngles } from '../../layers/ui/utils/motion'
import { addDays, addMonths, clampDay, dayForKey, dayInRange, isDay, matchPreset, monthEnd, monthGrid, monthLabel, orderRange, placedDays, placedRange, presetRange, previousRange, rangeDays, weekdayLabels } from '../../layers/ui/utils/daterange'
import { filterOptions, highlightParts, matchRange, normalizeSearch, selectedSummary } from '../../layers/ui/utils/select'
import { commandGroups, commandScore, isCommandKey, isNumberQuery, parseCommandQuery, type CommandItem } from '../../layers/ui/utils/command'
import { parseThemeChoice, resolveTheme, THEME_KEY } from '../../layers/ui/utils/theme'
import { frameLayout, FRAME_QUERY } from '../../layers/ui/utils/frame'
import { physicalSide } from '../../layers/ui/composables/usePopover'
import { contrastRatio, placePopover } from '../../layers/ui/utils/kit'
import { ICONS } from '../../layers/ui/utils/icons'
import { variables } from '../../../../packages/design-tokens/build.mjs'
import { featureIsNew, featureMark, featureView, parseFeatureDetails, turnedOffInUse } from '../../app/utils/features'
import { pageCommands } from '../../app/utils/commands'
import { settingsNav, shellNav } from '../../app/utils/shell'
import webEn from '../../i18n/locales/en.json'
import webAr from '../../i18n/locales/ar.json'

const repo = join(import.meta.dirname, '../../../..')
const read = (file: string) => readFileSync(join(repo, file), 'utf8')
const tokens = JSON.parse(read('packages/design-tokens/tokens.json'))

describe('motion', () => {
  it('has four durations and an easing that never overshoots', () => {
    expect(MOTION).toEqual({ fast: 120, base: 200, glide: 240, draw: 400 })
    expect(easeOutExpo(0)).toBe(0)
    expect(easeOutExpo(1)).toBe(1)
    for (let t = 0; t <= 1; t += 0.05) { expect(easeOutExpo(t)).toBeGreaterThanOrEqual(0); expect(easeOutExpo(t)).toBeLessThanOrEqual(1) }
    expect(easeOutExpo(0.5)).toBeGreaterThan(0.9) // arrives quickly, then settles
  })

  it('counts up in whole numbers and never past the target', () => {
    expect(countUpValue(0, 1284, 0)).toBe(0)
    expect(countUpValue(0, 1284, 1)).toBe(1284)
    let last = 0
    for (let p = 0; p <= 1; p += 0.1) { const v = countUpValue(0, 23, p); expect(Number.isInteger(v)).toBe(true); expect(v).toBeGreaterThanOrEqual(last); expect(v).toBeLessThanOrEqual(23); last = v }
    expect(countUpValue(10, 4, 1)).toBe(4)
  })

  it('moves at most 12 rows, never under the pointer, never with reduced motion', () => {
    expect(MAX_MOVING_ROWS).toBe(12)
    expect(listShouldAnimate(1)).toBe(true)
    expect(listShouldAnimate(12)).toBe(true)
    expect(listShouldAnimate(13)).toBe(false)
    expect(listShouldAnimate(0)).toBe(false)
    expect(listShouldAnimate(2, { hovering: true })).toBe(false)
    expect(listShouldAnimate(2, { reduced: true })).toBe(false)
  })

  it('counts the rows a list change adds, removes or moves', () => {
    expect(changedRows(['a', 'b', 'c'], ['a', 'b', 'c'])).toBe(0)
    expect(changedRows(['a', 'b', 'c'], ['n', 'a', 'b', 'c'])).toBe(1) // a new row: the others only make room
    expect(changedRows(['a', 'b', 'c'], ['a', 'c'])).toBe(1)
    expect(changedRows(['a', 'b', 'c'], ['c', 'a', 'b'])).toBe(2)
    expect(changedRows([], Array.from({ length: 25 }, (_, i) => String(i)))).toBe(25) // a new page: swap, no animation
  })

  it('tilts a card at most 4 degrees toward the pointer, and not at all at its centre', () => {
    const rect = { left: 100, top: 100, width: 200, height: 100 }
    expect(tiltAngles({ x: 200, y: 150 }, rect)).toEqual({ x: 0, y: 0 })
    expect(tiltAngles({ x: 300, y: 100 }, rect)).toEqual({ x: 4, y: 4 })
    expect(tiltAngles({ x: 100, y: 200 }, rect)).toEqual({ x: -4, y: -4 })
    expect(tiltAngles({ x: 9999, y: -9999 }, rect, 6)).toEqual({ x: 6, y: 6 })
    expect(tiltAngles({ x: 1, y: 1 }, { left: 0, top: 0, width: 0, height: 0 })).toEqual({ x: 0, y: 0 })
  })

  it('plays the confirm signature in under 700 ms, holds, then lets the row go', () => {
    expect(CONFIRM_TIMELINE.settled).toBeLessThan(700)
    expect(confirmPhase(null)).toBe('idle')
    expect(confirmPhase(0)).toBe('drawing')
    expect(confirmPhase(599)).toBe('drawing')
    expect(confirmPhase(600)).toBe('held')
    expect(confirmPhase(1399)).toBe('held')
    expect(confirmPhase(1400)).toBe('leaving')
    expect(confirmPhase(1640)).toBe('done')
    // reduced motion: the chip reads Trik'd at once, and the row leaves without gliding
    expect(confirmPhase(0, true)).toBe('held')
    expect(confirmPhase(1400, true)).toBe('done')
    expect(bulkCollapseDelay(0)).toBe(0)
    expect(bulkCollapseDelay(7)).toBe(280)
    expect(bulkCollapseDelay(8)).toBe(0) // capped at 8: the rest leave at once
  })

  it('keeps the flat mark with reduced motion, Save-Data, no WebGL, a small device or under 40 px', () => {
    const ok = { reduced: false, saveData: false, webgl: true, deviceMemory: 8, cores: 8, size: 120 }
    expect(allow3D(ok)).toBe(true)
    expect(allow3D({ ...ok, deviceMemory: undefined, cores: undefined })).toBe(true)
    expect(allow3D({ ...ok, reduced: true })).toBe(false)
    expect(allow3D({ ...ok, saveData: true })).toBe(false)
    expect(allow3D({ ...ok, webgl: false })).toBe(false)
    expect(allow3D({ ...ok, deviceMemory: 2 })).toBe(false)
    expect(allow3D({ ...ok, cores: 2 })).toBe(false)
    expect(allow3D({ ...ok, size: 32 })).toBe(false)
    expect(allow3D({ ...ok, size: 40 })).toBe(true)
  })

  it('animates transform, opacity and stroke only, and turns everything off with reduced motion', () => {
    const css = read('apps/web/layers/ui/assets/css/kit.css')
    expect(css).toMatch(/@media \(prefers-reduced-motion: reduce\)[\s\S]*animation-duration: \.001ms !important/)
    const frames = [...css.matchAll(/@keyframes ([\w-]+) \{([^@]*?\})\s*\}/g)]
    expect(frames.length).toBeGreaterThan(8)
    for (const [, name, body] of frames) {
      const props = [...body!.matchAll(/([a-z-]+)\s*:/g)].map((m) => m[1])
      const allowed = name === 'ui-skeleton' || name === 'ui-trik-flood' ? ['background', 'background-color', 'color'] : ['opacity', 'transform', 'stroke-dashoffset']
      expect(props.filter((p) => !allowed.includes(p!)), name).toEqual([])
    }
    // no layout property is ever transitioned
    expect(css).not.toMatch(/transition:[^;]*\b(width|height|top|left|margin|padding)\b/)
  })

  it('never puts three in the first bundle: only UiTrik3D loads it, and only with a dynamic import', () => {
    const dir = join(repo, 'apps/web/layers/ui')
    const files = (d: string): string[] => readdirSync(d, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? files(join(d, e.name)) : /\.(vue|ts)$/.test(e.name) ? [join(d, e.name)] : []))
    const importers = files(dir).filter((f) => /from 'three'/.test(readFileSync(f, 'utf8'))).map((f) => f.replace(`${dir}/`, ''))
    expect(importers).toEqual(['utils/trik3d.ts'])
    expect(readFileSync(join(dir, 'utils/trik3d.ts'), 'utf8')).toMatch(/import \{[^}]*WebGLRenderer[^}]*\} from 'three'/) // by name, not `* as THREE`
    const users = files(join(repo, 'apps/web')).filter((f) => !f.includes('node_modules') && !f.includes('/.nuxt/') && !f.includes('/.output/') && !f.includes('/tests/') && /trik3d['"]/.test(readFileSync(f, 'utf8'))).map((f) => f.replace(`${repo}/apps/web/`, ''))
    expect(users).toEqual(['layers/ui/components/UiTrik3D.vue'])
    const component = readFileSync(join(dir, 'components/UiTrik3D.vue'), 'utf8')
    expect(component).toContain("await import('../utils/trik3d')")
    expect(component).not.toMatch(/^import \{[^}]*\} from '..\/utils\/trik3d'/m) // types only
    expect(component).toContain('handle?.dispose()')
    expect(readFileSync(join(dir, 'utils/trik3d.ts'), 'utf8')).toContain('Math.min(window.devicePixelRatio || 1, 2)')
  })
})

describe('date range', () => {
  const today = '2026-12-22'
  it('does day and month maths without a time zone', () => {
    expect(isDay('2026-02-30')).toBe(false)
    expect(isDay('2026-12-22')).toBe(true)
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28')
    expect(addMonths('2026-12-22', 1)).toBe('2027-01-01')
    expect(monthEnd('2028-02-10')).toBe('2028-02-29')
    expect(rangeDays({ from: '2026-12-16', to: '2026-12-22' })).toBe(7)
    expect(orderRange('2026-12-22', '2026-12-16')).toEqual({ from: '2026-12-16', to: '2026-12-22' })
    expect(previousRange({ from: '2026-12-16', to: '2026-12-22' })).toEqual({ from: '2026-12-09', to: '2026-12-15' })
    expect(clampDay('2026-12-25', undefined, today)).toBe(today)
  })

  it('knows the quick ranges, and names a range that is one', () => {
    expect(presetRange('today', today)).toEqual({ from: today, to: today })
    expect(presetRange('last7', today)).toEqual({ from: '2026-12-16', to: today })
    expect(presetRange('last30', today)).toEqual({ from: '2026-11-23', to: today })
    expect(presetRange('thisMonth', today)).toEqual({ from: '2026-12-01', to: today })
    expect(presetRange('lastMonth', today)).toEqual({ from: '2026-11-01', to: '2026-11-30' })
    expect(matchPreset({ from: '2026-12-16', to: today }, today)).toBe('last7')
    expect(matchPreset({ from: '2026-12-15', to: today }, today)).toBeNull()
    expect(matchPreset(null, today)).toBeNull()
    // the days that move, and the dates that don't
    const days = { placed: null, from: '2026-12-16', to: today }
    expect(placedDays(placedRange(days, today), today)).toEqual({ placed: 'last_7_days', from: null, to: null })
    expect(placedDays({ from: '2026-12-15', to: today }, today)).toEqual({ placed: null, from: '2026-12-15', to: today })
    expect(placedRange({ placed: 'yesterday', from: null, to: null }, today)).toEqual({ from: '2026-12-21', to: '2026-12-21' })
    expect(placedDays(null, today)).toEqual({ placed: null, from: null, to: null })
  })

  it('lays a month out in weeks that start on Saturday', () => {
    const grid = monthGrid('2026-12-01')
    expect(grid.every((w) => w.length === 7)).toBe(true)
    expect(grid[0]).toEqual([null, null, null, '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04']) // 1 Dec 2026 is a Tuesday
    expect(grid.flat().filter(Boolean)).toHaveLength(31)
    expect(monthGrid('2026-12-01', 0)[0]![2]).toBe('2026-12-01') // Sunday first
    expect(dayInRange('2026-12-18', { from: '2026-12-16', to: '2026-12-22' })).toBe('inside')
    expect(dayInRange('2026-12-16', { from: '2026-12-16', to: '2026-12-22' })).toBe('from')
    expect(dayInRange('2026-12-16', { from: '2026-12-16', to: '2026-12-16' })).toBe('both')
    expect(dayInRange('2026-12-23', { from: '2026-12-16', to: '2026-12-22' })).toBeNull()
  })

  it('moves by day, week and month with the keyboard, mirrored in RTL', () => {
    expect(dayForKey(today, 'ArrowRight', false)).toBe('2026-12-23')
    expect(dayForKey(today, 'ArrowRight', true)).toBe('2026-12-21')
    expect(dayForKey(today, 'ArrowLeft', true)).toBe('2026-12-23')
    expect(dayForKey(today, 'ArrowDown', true)).toBe('2026-12-29')
    expect(dayForKey('2026-03-31', 'PageUp', false)).toBe('2026-02-28')
    expect(dayForKey('2026-01-31', 'PageDown', false)).toBe('2026-02-28')
    expect(dayForKey(today, 'Enter', false)).toBeNull()
  })

  it('prints months and weekdays with Western digits in both languages', () => {
    for (const locale of ['ar', 'en']) {
      expect(monthLabel('2026-12-01', locale)).toMatch(/2026/)
      expect(monthLabel('2026-12-01', locale)).not.toMatch(/[\u0660-\u0669]/)
      expect(weekdayLabels(locale)).toHaveLength(7)
    }
    expect(weekdayLabels('en')[0]!.long).toBe('Saturday')
    expect(weekdayLabels('en', 0)[0]!.long).toBe('Sunday')
  })
})

describe('search matching (multi-select, command bar)', () => {
  it('ignores case, Arabic letter variants, diacritics and Arabic-Indic digits', () => {
    expect(normalizeSearch('  Mona   ADEL ')).toBe('mona adel')
    expect(normalizeSearch('المنصورة')).toBe(normalizeSearch('المنصوره'))
    expect(normalizeSearch('أحمد')).toBe(normalizeSearch('احمد'))
    expect(normalizeSearch('١٠٤٨')).toBe('1048')
    expect(matchRange('Mansoura, Dakahlia', 'man')).toEqual([0, 3])
    expect(matchRange('Damanhour, Beheira', 'MAN')).toEqual([2, 5])
    expect(matchRange('Cairo', 'x')).toBeNull()
    expect(matchRange('Cairo', '')).toBeNull()
    expect(highlightParts('المنصورة، الدقهلية', 'منصوره')).toEqual(['ال', 'منصورة', '، الدقهلية'])
    expect(highlightParts('Cairo', 'zz')).toEqual(['Cairo', '', ''])
  })

  it('keeps the options that match, a match at the start of a word first', () => {
    const options = [{ label: 'Damanhour' }, { label: 'Mansoura' }, { label: 'New Mansoura' }, { label: 'Cairo' }]
    expect(filterOptions(options, 'man').map((o) => o.label)).toEqual(['Mansoura', 'New Mansoura', 'Damanhour'])
    expect(filterOptions(options, '')).toHaveLength(4)
    expect(filterOptions(options, 'zz')).toEqual([])
  })

  it('shows the first two choices and how many more', () => {
    const options = [{ value: 'a', label: 'Cairo' }, { value: 'b', label: 'Giza' }, { value: 'c', label: 'Alexandria' }]
    expect(selectedSummary(options, ['a', 'b', 'c'])).toEqual({ labels: ['Cairo', 'Giza'], more: 1 })
    expect(selectedSummary(options, ['c'])).toEqual({ labels: ['Alexandria'], more: 0 })
    expect(selectedSummary(options, ['gone'])).toEqual({ labels: [], more: 0 })
  })
})

describe('command bar', () => {
  const items: CommandItem[] = [
    { id: 'p1', kind: 'page', group: 'Jump to', label: 'Confirmations', to: '/confirmations' },
    { id: 'p2', kind: 'page', group: 'Jump to', label: 'Inbox', to: '/inbox' },
    { id: 'p3', kind: 'page', group: 'Jump to', label: 'Orders', to: '/orders' },
    { id: 'p4', kind: 'page', group: 'Jump to', label: 'Contacts', to: '/contacts' },
    { id: 'p5', kind: 'page', group: 'Settings', label: 'Confirmation rules', to: '/confirmations/settings', keywords: ['settings'] },
    { id: 'a1', kind: 'action', group: 'Actions', label: 'New order', to: '/orders/new' },
    { id: 'a2', kind: 'action', group: 'Actions', label: 'Set my status to Away', run: () => {} },
  ]

  it('reads the prefixes: > actions, # orders, @ people', () => {
    expect(parseCommandQuery('  conf')).toEqual({ mode: 'all', text: 'conf' })
    expect(parseCommandQuery('> conf ')).toEqual({ mode: 'actions', text: 'conf' })
    expect(parseCommandQuery('#1048')).toEqual({ mode: 'orders', text: '1048' })
    expect(parseCommandQuery('@mona')).toEqual({ mode: 'people', text: 'mona' })
    expect(isNumberQuery('1039')).toBe(true)
    expect(isNumberQuery('+20 10')).toBe(true)
    expect(isNumberQuery('mona')).toBe(false)
  })

  it('ranks a label that starts with the text above one that only contains it', () => {
    expect(commandScore({ label: 'Confirmations' }, 'conf')).toBe(3)
    expect(commandScore({ label: 'Open confirmation rules' }, 'conf')).toBe(2)
    expect(commandScore({ label: 'Reconfigure' }, 'conf')).toBe(1)
    expect(commandScore({ label: 'Plans', keywords: ['billing'] }, 'bill')).toBe(1)
    expect(commandScore({ label: 'Inbox' }, 'conf')).toBe(0)
  })

  it('lists pages while the box is empty, and actions only when asked', () => {
    const empty = commandGroups(items, parseCommandQuery(''))
    expect(empty.map((g) => g.title)).toEqual(['Jump to', 'Settings'])
    expect(empty[0]!.items).toHaveLength(4)
    expect(commandGroups(items, parseCommandQuery('>')).map((g) => g.title)).toEqual(['Actions'])
    expect(commandGroups(items, parseCommandQuery('> away'))[0]!.items.map((i) => i.id)).toEqual(['a2'])
  })

  it('groups what matches, at most 3 per group, with search results first', () => {
    const found: CommandItem[] = [1, 2, 3, 4].map((n) => ({ id: `c${n}`, kind: 'result', group: 'Customers', label: `Mona ${n}`, to: `/contacts/${n}` }))
    const groups = commandGroups(items, parseCommandQuery('o'), found)
    expect(groups[0]!.title).toBe('Customers')
    expect(groups[0]!.items).toHaveLength(3)
    expect(groups.find((g) => g.title === 'Jump to')!.items.map((i) => i.label)).toEqual(['Orders', 'Confirmations', 'Inbox'])
    expect(commandGroups(items, parseCommandQuery('zzz'))).toEqual([])
    // actions never show search results
    expect(commandGroups(items, parseCommandQuery('> o'), found).map((g) => g.title)).toEqual(['Actions'])
  })

  it('opens with Ctrl+K or Cmd+K only', () => {
    const key = (o: object) => ({ key: 'k', code: 'KeyK', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, ...o })
    expect(isCommandKey(key({ ctrlKey: true }))).toBe(true)
    expect(isCommandKey(key({ metaKey: true }))).toBe(true)
    expect(isCommandKey(key({ ctrlKey: true, key: 'ن' }))).toBe(true) // an Arabic layout: matched by position
    expect(isCommandKey(key({}))).toBe(false)
    expect(isCommandKey(key({ ctrlKey: true, shiftKey: true }))).toBe(false)
  })

  it('offers a new order only to a member who may create one', () => {
    expect(read('apps/web/app/components/AppCommandBar.vue')).toContain("if (enabled('orders') && can('orders.orders.create')) list.push({ id: 'do:new-order'")
  })

  it('offers only the pages the member may open, and never a locked or coming-soon one', () => {
    const all = () => true
    const nav = shellNav(all, (f) => f !== 'campaigns', (f) => ({ view: f === 'campaigns' ? 'locked' : 'on' })).rail
    expect(nav.find((i) => i.id === 'campaigns')?.mark).toBe('locked')
    const pages = pageCommands(nav, settingsNav(all, () => true, false), (k) => k, { pages: 'Jump to', settings: 'Settings' })
    expect(pages.map((p) => p.id)).not.toContain('page:campaigns')
    expect(pages.map((p) => p.id)).toContain('page:orders')
    expect(pages.find((p) => p.id === 'settings:team')).toMatchObject({ kind: 'page', group: 'Settings', to: '/settings/team', label: 'settingsNav.team' })
    expect(pageCommands(shellNav(() => false).rail, settingsNav(() => false), (k) => k, { pages: 'a', settings: 'b' }).map((p) => p.id)).toEqual(['page:home', 'page:inbox', 'page:confirmations', 'page:orders', 'settings:profile', 'settings:security', 'settings:workspace', 'settings:features'])
  })
})

describe('feature states (M9)', () => {
  const features = { inbox: true, orders: true, campaigns: false, risk: false, reports: true }

  it("works on today's contract: on, or hidden", () => {
    expect(featureView(features, {}, 'inbox')).toBe('on')
    expect(featureView(features, {}, 'campaigns')).toBe('hidden')
    expect(featureView(features, {}, 'not_listed')).toBe('on') // a feature the API does not list is not gated
    // the list has not arrived (or could not be read): the core features only
    expect(featureView(null, {}, 'inbox')).toBe('on')
    expect(featureView(null, {}, 'campaigns')).toBe('hidden')
  })

  it('reads the new fields when the API sends them, as a list or keyed by feature', () => {
    const list = parseFeatureDetails({ features, views: [
      { key: 'campaigns', view: 'locked', plan: 'Growth' },
      { key: 'risk', view: 'coming_soon', expected_at: '2027-01-19' },
      { key: 'reports', view: 'on', new_since: '2026-12-20T00:00:00Z', seen: false },
      { key: 'broken', view: 'whatever' }, null, 7,
    ] })
    const rest = { planNames: null, badge: null, until: null, notify: false, upgradeRequested: false, hiddenForTeam: false, canHide: false }
    expect(list.campaigns).toEqual({ view: 'locked', plan: 'Growth', newSince: null, seen: true, expected: null, ...rest })
    // the contract's own shape (WorkspaceFeatureItem): `items`, `feature`, and the plan's key
    expect(parseFeatureDetails({ features, items: [
      { feature: 'campaigns', view: 'locked', plan: 'growth', plan_names: { ar: 'النمو', en: 'Growth' }, seen: true, notify: false, upgrade_requested: true, hidden_for_team: false, can_hide: false },
      { feature: 'profit', view: 'on', badge: 'beta', plan: null, until: '2027-01-15T00:00:00Z', seen: false, notify: false, upgrade_requested: false, hidden_for_team: true, can_hide: true },
    ] })).toEqual({
      campaigns: { view: 'locked', plan: 'growth', newSince: null, seen: true, expected: null, ...rest, planNames: { ar: 'النمو', en: 'Growth' }, upgradeRequested: true },
      profit: { view: 'on', plan: null, newSince: null, seen: false, expected: null, ...rest, badge: 'beta', until: '2027-01-15T00:00:00Z', hiddenForTeam: true, canHide: true },
    })
    expect(list.risk).toMatchObject({ view: 'coming_soon', expected: '2027-01-19' })
    expect(list.broken).toBeUndefined()
    expect(parseFeatureDetails({ features, details: { campaigns: { view: 'locked', plan: { name: 'Growth' } } } }).campaigns!.plan).toBe('Growth')
    expect(parseFeatureDetails({ features })).toEqual({})
    expect(parseFeatureDetails(null)).toEqual({})

    expect(featureView(features, list, 'campaigns')).toBe('locked')
    expect(featureView(features, list, 'risk')).toBe('coming_soon')
    expect(featureView(features, list, 'reports')).toBe('on')
    // the server's `false` is never shown as on, whatever a detail says; and absent from the new list means hidden
    expect(featureView(features, { campaigns: { ...list.campaigns!, view: 'on' } }, 'campaigns')).toBe('hidden')
    expect(featureView(features, { inbox: list.campaigns! }, 'campaigns')).toBe('hidden')
  })

  it('marks a feature New for 14 days, until the person opens it', () => {
    const now = Date.parse('2026-12-23T00:00:00Z')
    const fresh = { ...parseFeatureDetails({ items: [{ feature: 'x', view: 'on' }] }).x!, newSince: '2026-12-20T00:00:00Z', seen: false }
    expect(featureIsNew(fresh, now)).toBe(true)
    expect(featureIsNew({ ...fresh, seen: true }, now)).toBe(false)
    expect(featureIsNew({ ...fresh, newSince: '2026-12-01T00:00:00Z' }, now)).toBe(false)
    expect(featureIsNew({ ...fresh, newSince: null }, now)).toBe(false)
    expect(featureIsNew(undefined, now)).toBe(false)
    expect(featureMark('on', true)).toBe('new')
    expect(featureMark('on', false)).toBeUndefined()
    expect(featureMark('locked', true)).toBe('locked') // one mark per state, never two
    expect(featureMark('coming_soon', false)).toBe('soon')
    expect(featureMark('hidden', false)).toBeUndefined()
  })

  it('keeps a locked or coming-soon destination in the menu with its mark, and hides a hidden one', () => {
    const all = () => true
    const enabled = (f: string) => f === 'inbox' || f === 'orders'
    expect(shellNav(all, enabled).rail.map((i) => i.id)).not.toContain('campaigns')
    const nav = shellNav(all, enabled, (f) => ({ view: f === 'campaigns' ? 'coming_soon' : enabled(f) ? 'on' : 'hidden', isNew: f === 'inbox' }))
    expect(nav.rail.find((i) => i.id === 'campaigns')?.mark).toBe('soon')
    expect(nav.rail.find((i) => i.id === 'inbox')?.mark).toBe('new')
    expect(nav.rail.find((i) => i.id === 'home')?.mark).toBeUndefined()
    // the permission still decides first
    expect(shellNav(() => false, enabled, () => ({ view: 'locked' })).rail.map((i) => i.id)).not.toContain('campaigns')
  })

  it('says "turned off a moment ago" only for a page that was on when it opened', () => {
    expect(turnedOffInUse('on', 'hidden')).toBe(true)
    expect(turnedOffInUse('on', 'locked')).toBe(true)
    expect(turnedOffInUse('on', 'on')).toBe(false)
    expect(turnedOffInUse('hidden', 'hidden')).toBe(false)
    expect(turnedOffInUse(null, 'hidden')).toBe(false)
  })

  it('one composable decides for menus and routes, and the shell uses it', () => {
    const src = read('apps/web/app/composables/useFeatures.ts')
    for (const name of ['enabled', 'view', 'detail', 'isNew', 'mark']) expect(src).toMatch(new RegExp(`const ${name} = `))
    expect(src).toContain('parseFeatureDetails(answer)')
    // the layout replaces the page of a feature that is not on; which page each state gets is featurePageKind (featurePages.spec.ts)
    expect(read('apps/web/app/layouts/default.vue')).toMatch(/<FeatureStatePage v-if="pageFeature && \(turnedOff \|\| pageView !== 'on'\)"[^>]*:view="pageView"[^>]*\/>\s*<slot v-else \/>/)
    expect(read('apps/web/layers/onboarding/components/FeatureStatePage.vue')).toMatch(/kind === 'locked'[\s\S]*kind === 'turned-off'[\s\S]*kind === 'soon'/)
    for (const f of ['AppRail', 'AppMore', 'AppCommandBar']) expect(read(`apps/web/app/components/${f}.vue`), f).toMatch(/shellNav\(can, enabled, \(f\) => \(\{ view: view\(f\), isNew: isNew\(f\) \}\)\)/)
  })
})

describe('theme', () => {
  it('follows the device unless the person chose', () => {
    expect(parseThemeChoice('dark')).toBe('dark')
    expect(parseThemeChoice('light')).toBe('light')
    expect(parseThemeChoice(null)).toBe('device')
    expect(parseThemeChoice('blue')).toBe('device')
    expect(resolveTheme('device', true)).toBe('dark')
    expect(resolveTheme('device', false)).toBe('light')
    expect(resolveTheme('light', true)).toBe('light')
    expect(resolveTheme('dark', false)).toBe('dark')
  })

  it('is set before the first paint by a file, not an inline script (the CSP stays as it is)', () => {
    const script = read('apps/web/layers/ui/public/theme.js')
    expect(script).toContain(`localStorage.getItem('${THEME_KEY}')`)
    expect(script).toContain("setAttribute('data-theme'")
    expect(script).toContain('prefers-color-scheme: dark')
    for (const app of ['web', 'admin']) {
      const config = read(`apps/${app}/nuxt.config.ts`)
      expect(config, app).toContain("script: [{ src: '/theme.js', tagPosition: 'head' }]")
      expect(config, app).not.toMatch(/innerHTML|textContent:/)
    }
    expect(read('infra/edge/Caddyfile')).not.toMatch(/fonts\.googleapis|fonts\.gstatic|unpkg|jsdelivr/)
  })

  it('has a dark value for every colour, surface and shadow that changes, generated into one block', () => {
    const dark = Object.fromEntries(variables(tokens, 'dark'))
    const light = Object.fromEntries(variables(tokens, 'light'))
    for (const name of Object.keys(tokens.surface)) if (name !== 'x') expect(dark[`--trik-surface-${name}`], name).toBeTypeOf('string')
    for (const name of Object.keys(dark)) expect(light[name], name).toBeTypeOf('string') // dark only overrides what light defines
    const css = read('packages/design-tokens/tokens.css')
    expect(css).toMatch(/:root, \[data-theme="light"\] \{\n {2}color-scheme: light;/)
    // the dark values are left out of print: paper is white, and dark-theme text would be pale on it
    expect(css).toMatch(/@media not print \{\n\[data-theme="dark"\] \{\n {2}color-scheme: dark;/)
    // lime is the same in both themes, with ink text
    expect(dark['--trik-color-lime']).toBeUndefined()
    expect(dark['--trik-color-on-lime']).toBeUndefined()
  })

  it('keeps text at 4.5:1 and control borders at 3:1 in the dark theme too', () => {
    const d = Object.fromEntries(variables(tokens, 'dark'))
    const l = Object.fromEntries(variables(tokens, 'light'))
    const v = (name: string) => (d[`--trik-${name}`] ?? l[`--trik-${name}`]) as string
    const text: [string, string][] = [
      ['surface-text', 'surface-card'], ['surface-text', 'surface-page'], ['surface-text', 'surface-raised'], ['surface-text-muted', 'surface-card'], ['surface-text-muted', 'surface-page'],
      ['surface-text-soft', 'surface-sunken'], ['color-ink', 'surface-card'], ['color-muted', 'surface-hover'],
      ['color-indigo-text', 'surface-card'], ['color-indigo-text', 'surface-page'], ['color-indigo-strong-text', 'color-indigo-soft'], ['color-indigo-strong-text', 'surface-selected'],
      ['color-success-text', 'color-success-bg'], ['color-warning-text', 'color-warning-bg'], ['color-danger-text', 'color-danger-bg'], ['color-info-text', 'color-info-bg'],
      ['color-success-text', 'surface-card'], ['color-danger-text', 'surface-card'], ['color-warning-text', 'surface-card'], ['color-risk-medium-text', 'surface-card'],
      ['color-white', 'color-indigo'], ['color-white', 'color-danger'], ['color-white', 'color-alert'], ['color-white', 'surface-inverse'], ['color-on-lime', 'color-lime'],
      ['color-clay-text', 'color-clay-bg'], ['color-haze-text', 'color-haze-bg'], ['color-mist', 'color-night'],
      ['color-tag-teal-text', 'surface-card'], ['color-tag-blue-text', 'surface-card'], ['color-tag-purple-text', 'surface-card'], ['color-tag-pink-text', 'surface-card'],
    ]
    for (const [fg, bg] of text) expect(contrastRatio(v(fg), v(bg)), `dark: ${fg} on ${bg}`).toBeGreaterThanOrEqual(4.5)
    // and the new light pairs
    const lv = (name: string) => l[`--trik-${name}`] as string
    // a checkbox sits on hovered and selected rows too
    for (const bg of ['surface-card', 'surface-page', 'surface-raised', 'surface-hover', 'surface-selected', 'surface-sunken']) {
      expect(contrastRatio(v('surface-border-control'), v(bg)), `dark: ${bg}`).toBeGreaterThanOrEqual(3)
      expect(contrastRatio(lv('surface-border-control'), lv(bg)), `light: ${bg}`).toBeGreaterThanOrEqual(3)
    }
    for (const [fg, bg] of [['surface-text', 'surface-page'], ['surface-text-muted', 'surface-page'], ['surface-text-muted', 'surface-hover'], ['surface-text-soft', 'surface-sunken'], ['color-indigo-strong', 'surface-selected'], ['color-white', 'color-alert'], ['color-on-lime', 'color-lime']] as const) {
      expect(contrastRatio(lv(fg), lv(bg)), `light: ${fg} on ${bg}`).toBeGreaterThanOrEqual(4.5)
    }
  })

  it('names Geist and Cairo in the theme and in every app, and no component names a font', () => {
    const theme = read('packages/design-tokens/theme.css')
    expect(theme).toMatch(/--font-sans: 'Geist', 'Cairo'/)
    expect(theme).toMatch(/--font-arabic: 'Cairo', 'Geist'/)
    expect(tokens.font.ui.value).toBe("'Geist', 'Cairo', system-ui, sans-serif")
    for (const app of ['web', 'admin', 'landing']) {
      const config = read(`apps/${app}/nuxt.config.ts`)
      expect(config, app).toMatch(/name: 'Geist', weights: \[400, 500, 600, 700\]/)
      expect(config, app).toMatch(/name: 'Cairo', weights: \[400, 500, 600, 700\]/)
      expect(config, app).not.toMatch(/Space Grotesk|Inter'|IBM Plex/)
    }
    const dir = join(repo, 'apps/web/layers/ui/components')
    for (const f of readdirSync(dir).filter((x) => x.endsWith('.vue'))) expect(readFileSync(join(dir, f), 'utf8'), f).not.toMatch(/Geist|Cairo|font-family/)
  })
})

describe('the frame and popovers', () => {
  it('shows all columns from 1200 px, drawers on a tablet and sheets on a phone', () => {
    expect(FRAME_QUERY.desk).toBe('(min-width: 75rem)')
    expect(frameLayout(true, true)).toEqual({ side: 'inline', aside: 'inline' })
    expect(frameLayout(false, true)).toEqual({ side: 'drawer', aside: 'drawer' })
    expect(frameLayout(false, false)).toEqual({ side: 'sheet', aside: 'sheet' })
    expect(read('apps/web/app/assets/css/main.css')).toContain('--breakpoint-desk: 75rem')
  })

  it('places a tooltip beside its control at the reading end, whatever the direction', () => {
    expect(physicalSide('end', false)).toBe('right')
    expect(physicalSide('end', true)).toBe('left')
    expect(physicalSide('start', true)).toBe('right')
    expect(physicalSide('top', true)).toBe('top')
    const viewport = { width: 1440, height: 900 }
    expect(placePopover({ top: 100, left: 10, width: 40, height: 40 }, { width: 80, height: 24 }, viewport, 'right')).toEqual({ top: 108, left: 58, side: 'right' })
    // no room at the right edge: it flips to the left
    expect(placePopover({ top: 100, left: 1390, width: 40, height: 40 }, { width: 80, height: 24 }, viewport, 'right').side).toBe('left')
    expect(placePopover({ top: 100, left: 1390, width: 40, height: 40 }, { width: 80, height: 24 }, viewport, 'left')).toMatchObject({ left: 1302, side: 'left' })
  })

  it('keeps the SPEC names and props of the frame, the side group and the chip', () => {
    const frame = read('apps/web/layers/ui/components/UiFrame.vue')
    expect(frame).toMatch(/defineProps<\{ title\?: string; sideLabel\?: string;/)
    for (const slot of ['side', 'topbar', 'aside']) expect(frame, slot).toContain(`<slot name="${slot}"`)
    const group = read('apps/web/layers/ui/components/UiSideGroup.vue')
    expect(group).toMatch(/defineProps<\{ title: string; items: SideItem\[\]; collapsible\?: boolean \}>/)
    expect(group).toContain('defineEmits<{ select: [key: string] }>()')
    for (const field of ['key: string', 'label: string', 'to?: RouteLocationRaw', 'icon?: IconName', 'count?: number | string | null', "tone?: 'default' | 'danger'", 'active?: boolean']) expect(group, field).toContain(field)
    expect(read('apps/web/layers/ui/utils/kit.ts')).toContain("export type ChipTone = 'ok' | 'warn' | 'bad' | 'info' | 'mute' | 'out' | 'trik'")
  })

  it('every icon is one path on the 24 px grid', () => {
    for (const [name, d] of Object.entries(ICONS)) expect(d, name).toMatch(/^[Mm][\d\s.,a-zA-Z-]+$/)
  })
})

describe('the kit in both apps', () => {
  const keys = (node: unknown, prefix = ''): string[] => (node && typeof node === 'object' ? Object.entries(node).flatMap(([k, v]) => keys(v, prefix ? `${prefix}.${k}` : k)) : [prefix])
  const adminEn = JSON.parse(read('apps/admin/i18n/locales/en.json'))
  const adminAr = JSON.parse(read('apps/admin/i18n/locales/ar.json'))

  it('has the same ui.* keys in the seller app and Trik HQ, in both languages', () => {
    const web = keys(webEn.ui).sort()
    expect(keys(webAr.ui).sort()).toEqual(web)
    expect(keys(adminEn.ui).sort()).toEqual(web)
    expect(keys(adminAr.ui).sort()).toEqual(web)
  })

  it('every ui.* key a kit component asks for exists', () => {
    const dir = join(repo, 'apps/web/layers/ui/components')
    const have = new Set(keys(webEn.ui).map((k) => `ui.${k}`))
    const missing: string[] = []
    for (const f of readdirSync(dir)) {
      for (const m of readFileSync(join(dir, f), 'utf8').matchAll(/\bt\('(ui\.[\w.]+)'/g)) if (!have.has(m[1]!)) missing.push(`${f}: ${m[1]}`)
    }
    expect(missing).toEqual([])
  })

  it('every kit component is on a preview page', () => {
    const dir = join(repo, 'apps/web/layers/ui/components')
    const pages = ['kit', 'frame', 'motion'].map((p) => read(`apps/web/app/pages/dev/${p}.vue`)).join('\n')
    const inside = new Set(['UiField', 'UiConfirmDialog', 'UiSpinner', 'UiFilterGroup']) // shown through the components that render them (fields, useConfirm, a loading button, UiFilterSide)
    const absent = readdirSync(dir).filter((f) => f.endsWith('.vue')).map((f) => f.replace('.vue', '')).filter((name) => !inside.has(name) && !new RegExp(`<${name}[\\s/>]`).test(pages))
    expect(absent).toEqual([])
  })
})
