import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { buildHelpUrl, HELP_GUIDES, HELP_TOPICS, helpTopicForPath, type HelpTopic } from '../../app/utils/help'
import { BANNER_STYLE, CORE_FEATURES, cacheFeatures, clearCachedFeatures, readCachedFeatures, featureEnabled, featureForPath, moreIsCurrent, orderBanners, SETTINGS_NAV, settingsNav, settingsSection, SHELL_NAV, shellNav, shellSection, switcherOrder, visibleBanners } from '../../app/utils/shell'
import { ICONS } from '../../layers/ui/utils/icons'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const repo = join(import.meta.dirname, '../../../..')
const app = (file: string) => readFileSync(join(repo, 'apps/web', file), 'utf8')
const all = () => true
const none = () => false

describe('help links', () => {
  it('builds <help>/<slug> in Arabic and the same path under /en in English', () => {
    expect(buildHelpUrl('https://trik.chat/help', 'inbox', 'ar')).toBe('https://trik.chat/help/inbox')
    expect(buildHelpUrl('https://trik.chat/help', 'inbox', 'en')).toBe('https://trik.chat/en/help/inbox')
    expect(buildHelpUrl('https://trik.chat/help/', 'index', 'ar')).toBe('https://trik.chat/help')
    expect(buildHelpUrl('https://trik.chat/help', 'index', 'en')).toBe('https://trik.chat/en/help')
    expect(buildHelpUrl('https://staging.example.test/help', 'message-window', 'en')).toBe('https://staging.example.test/en/help/message-templates#24-hour-window')
    expect(buildHelpUrl('http://localhost:3100/help', 'board-row', 'ar')).toBe('http://localhost:3100/help/confirmation-board#read-a-row')
  })

  it('reads the Help Center address from one setting, public.helpUrl', () => {
    expect(app('nuxt.config.ts')).toMatch(/helpUrl: 'https:\/\/trik\.chat\/help'/)
    expect(app('app/utils/help.ts')).toMatch(/useRuntimeConfig\(\)\.public\.helpUrl/)
  })

  it('every topic points at a listed guide, with a URL-safe slug and anchor', () => {
    for (const [topic, entry] of Object.entries(HELP_TOPICS) as [HelpTopic, { guide: string | null; anchor?: string }][]) {
      if (entry.guide !== null) expect(HELP_GUIDES as readonly string[], topic).toContain(entry.guide)
      if (entry.anchor) expect(entry.anchor, topic).toMatch(/^[a-z0-9-]+$/)
    }
    for (const slug of HELP_GUIDES) expect(slug).toMatch(/^[a-z0-9-]+$/)
    expect(new Set(HELP_GUIDES).size).toBe(HELP_GUIDES.length)
  })

  // docs/guides/<ar|en>/<slug>.md, served at trik.chat/help/<slug> and /en/help/<slug> (docs/guides/README.md).
  it('every listed guide exists in both languages, with its front matter, one h1 and the anchors topics use', () => {
    for (const locale of ['ar', 'en']) {
      const dir = join(repo, 'docs/guides', locale)
      expect(existsSync(join(dir, 'index.md')), `${locale}/index.md`).toBe(true)
      for (const slug of [...HELP_GUIDES, 'index']) {
        const file = join(dir, `${slug}.md`)
        expect(existsSync(file), `${locale}/${slug}.md`).toBe(true)
        const text = readFileSync(file, 'utf8')
        const front = text.match(/^---\n([\s\S]*?)\n---\n/)?.[1] ?? ''
        for (const key of ['title', 'description', 'order', 'updated']) expect(front, `${locale}/${slug}.md: ${key}`).toMatch(new RegExp(`^${key}: \\S`, 'm'))
        const h1 = text.replace(/```[\s\S]*?```/g, '').split('\n').filter((l) => l.startsWith('# '))
        expect(h1, `${locale}/${slug}.md: one h1`).toHaveLength(1)
        expect(text, `${locale}/${slug}.md: Western digits`).not.toMatch(/[\u0660-\u0669\u06F0-\u06F9]/)
      }
      for (const [topic, entry] of Object.entries(HELP_TOPICS) as [HelpTopic, { guide: string | null; anchor?: string }][]) {
        if (!entry.guide || !entry.anchor) continue
        expect(readFileSync(join(dir, `${entry.guide}.md`), 'utf8'), `${locale}/${entry.guide}.md#${entry.anchor} (${topic})`).toContain(`<a id="${entry.anchor}"></a>`)
      }
    }
  })

  it('knows the guide for each screen', () => {
    expect(helpTopicForPath('/inbox')).toBe('inbox')
    expect(helpTopicForPath('/confirmations')).toBe('confirmation-board')
    expect(helpTopicForPath('/confirmations/settings')).toBe('confirmation-rules')
    expect(helpTopicForPath('/orders/abc')).toBe('orders')
    expect(helpTopicForPath('/reports/confirmation')).toBe('results')
    expect(helpTopicForPath('/settings/team')).toBe('team-and-roles')
    expect(helpTopicForPath('/settings/audit')).toBe('audit-log')
    expect(helpTopicForPath('/settings/workspace')).toBe('workspace-settings')
    expect(helpTopicForPath('/settings/organisation')).toBe('organisation')
    expect(helpTopicForPath('/settings/shipping')).toBe('shipping-updates')
    expect(helpTopicForPath('/contacts')).toBe('customers')
    expect(helpTopicForPath('/contacts/abc')).toBe('customers')
    expect(helpTopicForPath('/contacts/import')).toBe('customer-import')
    expect(helpTopicForPath('/settings/custom-fields')).toBe('customer-fields')
    expect(helpTopicForPath('/settings')).toBeNull()
    expect(helpTopicForPath('/')).toBe('getting-started')
  })

  it('no component writes a guide URL by hand', () => {
    for (const f of ['app/components/HelpMenu.vue', 'app/components/AppMore.vue', 'app/components/AppMoreSheet.vue', 'app/components/AppCommandBar.vue', 'app/components/AppRail.vue', 'app/layouts/default.vue']) {
      expect(app(f), f).not.toMatch(/trik\.chat|\/help\//)
    }
  })
})

describe('shell navigation', () => {
  it('puts Home, Inbox, Confirm and Orders on the phone tab bar, and the rest behind More', () => {
    const nav = shellNav(all)
    expect(nav.tabs.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders'])
    expect(nav.more.map((i) => i.id)).toEqual(['results', 'contacts'])
    expect(nav.rail.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders', 'contacts', 'results'])
  })

  it('hides the destinations of a feature that is off in the workspace (#32)', () => {
    const on = (features: Record<string, boolean> | null) => (f: Parameters<typeof featureEnabled>[1]) => featureEnabled(features, f)
    expect(shellNav(all, on({ inbox: true, orders: true, commerce: false, risk: false, campaigns: true })).rail.map((i) => i.id)).toContain('campaigns')
    expect(shellNav(all, on({ inbox: false, orders: true, campaigns: false, automations: false })).rail.map((i) => i.id)).toEqual(['home', 'confirmations', 'orders', 'contacts', 'results'])
    expect(shellNav(all, on({ inbox: true, orders: false })).tabs.map((i) => i.id)).toEqual(['home', 'inbox'])
    // the list has not arrived (or could not be read): the core destinations only
    expect(shellNav(all, on(null)).rail.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders', 'contacts', 'results'])
  })

  it('reads a feature from the list: off only when the API says so; core features alone while it loads', () => {
    expect(CORE_FEATURES).toEqual(['inbox', 'orders'])
    expect(featureEnabled({ risk: false }, 'risk')).toBe(false)
    expect(featureEnabled({ risk: true }, 'risk')).toBe(true)
    expect(featureEnabled({}, 'commerce')).toBe(true) // not a flag the API knows: not gated
    expect(featureEnabled(null, 'orders')).toBe(true)
    expect(featureEnabled(undefined, 'commerce')).toBe(false)
  })

  it('knows which feature a work page needs; settings pages explain it themselves', () => {
    expect(featureForPath('/inbox')).toBe('inbox')
    expect(featureForPath('/confirmations')).toBe('orders')
    expect(featureForPath('/orders/new')).toBe('orders')
    expect(featureForPath('/campaigns/consent')).toBe('campaigns')
    expect(featureForPath('/confirmations/settings')).toBeNull()
    expect(featureForPath('/settings/stores')).toBeNull()
    expect(featureForPath('/contacts')).toBeNull()
    expect(featureForPath('/')).toBeNull()
  })

  it('one composable asks for the features, and nothing probes an endpoint for them any more', () => {
    const src = app('app/composables/useFeatures.ts')
    expect(src).toContain("GET('/workspace/features'")
    expect(src).not.toContain("GET('/campaigns'")
    for (const f of ['app/components/AppRail.vue', 'app/components/AppTabBar.vue', 'app/components/AppMore.vue', 'app/components/AppCommandBar.vue', 'app/layouts/default.vue', 'layers/settings/composables/useSettingsNav.ts']) {
      expect(app(f), f).toContain('useFeatures()')
    }
  })

  it('orders the workspaces as the switcher lists them, for Ctrl / Cmd + 1…9 (#369)', () => {
    const [a, b, c, d] = [{ id: 'a' }, { id: 'b' }, { id: 'c' }, { id: 'd' }]
    expect(switcherOrder([], [a, b]).map((w) => w.id)).toEqual(['a', 'b'])
    expect(switcherOrder([{ workspaces: [b] }, { workspaces: [c, a] }], [a, b, c, d]).map((w) => w.id)).toEqual(['b', 'c', 'a', 'd'])
  })

  it('hides what the member may not open', () => {
    expect(shellNav(none).rail.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders'])
    expect(shellNav(none).more).toEqual([])
  })

  it('finds the current section, without prefix accidents', () => {
    expect(shellSection('/')).toBe('home')
    expect(shellSection('/inbox')).toBe('inbox')
    expect(shellSection('/orders/new')).toBe('orders')
    expect(shellSection('/orders-archive')).toBeNull()
    expect(shellSection('/confirmations')).toBe('confirmations')
    expect(shellSection('/confirmations/settings')).toBe('settings')
    expect(shellSection('/settings/team')).toBe('settings')
    expect(shellSection('/reports/confirmation')).toBe('results')
    expect(shellSection('/support/1')).toBe('support')
  })

  it('marks More as current for the pages it holds', () => {
    expect(moreIsCurrent('/results')).toBe(true)
    expect(moreIsCurrent('/settings/stores')).toBe(true)
    expect(moreIsCurrent('/support')).toBe(true)
    expect(moreIsCurrent('/orders')).toBe(false)
    expect(moreIsCurrent('/')).toBe(false)
  })

  it('every destination has an icon and a label in both languages', () => {
    for (const item of SHELL_NAV) {
      expect(ICONS[item.icon], item.id).toBeTypeOf('string')
      for (const locale of [ar, en]) {
        expect((locale.nav as Record<string, unknown>)[item.id], item.id).toBeTypeOf('string')
        expect((locale.nav.short as Record<string, string>)[item.id], item.id).toBeTypeOf('string')
      }
    }
  })
})

describe('settings navigation', () => {
  it('groups the sections as approved and keeps every existing route', () => {
    expect(SETTINGS_NAV.map((g) => [g.id, g.items.map((i) => i.to)])).toEqual([
      ['you', ['/settings/profile', '/settings/security']],
      ['workspace', ['/settings/workspace', '/settings/team', '/settings/team-hours', '/settings/branches', '/settings/organisation', '/settings/billing', '/settings/features']],
      ['channels', ['/settings/whatsapp', '/settings/stores', '/settings/social', '/settings/website-chat', '/settings/chat-links']],
      ['selling', ['/confirmations/settings', '/settings/risk', '/settings/shipping', '/settings/payments', '/settings/ai', '/settings/selling', '/settings/message-costs']],
      ['inbox', ['/settings/quick-replies', '/settings/tags', '/settings/custom-fields']],
      ['control', ['/settings/report-emails', '/settings/privacy', '/settings/developers', '/settings/audit']],
    ])
    for (const group of SETTINGS_NAV) {
      for (const locale of [ar, en]) expect(((locale.settingsNav as Record<string, unknown>).groups as Record<string, unknown>)[group.id], group.id).toBeTypeOf('string')
      for (const item of group.items) {
        for (const locale of [ar, en]) expect((locale.settingsNav as Record<string, unknown>)[item.id], item.id).toBeTypeOf('string')
      }
    }
  })

  it('drops sections, and empty groups, the member may not open', () => {
    // every member has a profile, and reads the workspace's time zone, currency and features
    const base = [['you', ['profile', 'security']], ['workspace', ['workspace', 'features']]]
    expect(settingsNav(none).map((g) => [g.id, g.items.map((i) => i.id)])).toEqual(base)
    expect(settingsNav((p) => p === 'risk.settings.view').map((g) => [g.id, g.items.map((i) => i.id)])).toEqual([...base, ['selling', ['risk']]])
    expect(settingsNav((p) => p === 'workspace.audit.view').find((g) => g.id === 'control')?.items.map((i) => i.id)).toEqual(['audit'])
  })

  it('hides a section where its feature is off, and Organisation from someone outside it', () => {
    const ids = (groups: ReturnType<typeof settingsNav>) => groups.flatMap((g) => g.items.map((i) => i.id))
    expect(ids(settingsNav(all, () => false))).toEqual(['profile', 'security', 'workspace', 'team', 'features', 'whatsapp', 'widget', 'chatLinks', 'confirmation', 'shipping', 'customFields', 'privacy', 'audit'])
    expect(ids(settingsNav(all, (f) => f === 'commerce'))).toContain('stores')
    // Social channels: Instagram or Messenger is enough
    expect(ids(settingsNav(all, (f) => f === 'messenger'))).toContain('social')
    expect(ids(settingsNav(all))).not.toContain('organisation')
    expect(ids(settingsNav(all, () => true, true))).toContain('organisation')
  })

  it('keeps a locked or coming-soon section in its place with a mark, and marks a new one', () => {
    const find = (groups: ReturnType<typeof settingsNav>, id: string) => groups.flatMap((g) => g.items).find((i) => i.id === id)
    const off = () => false
    expect(find(settingsNav(all, off, false, (f) => ({ view: f === 'ai_agent' ? 'locked' : 'hidden' })), 'ai')?.mark).toBe('locked')
    expect(find(settingsNav(all, off, false, (f) => ({ view: f === 'developer_api' ? 'coming_soon' : 'hidden' })), 'developers')?.mark).toBe('soon')
    expect(find(settingsNav(all, off, false, () => ({ view: 'hidden' })), 'ai')).toBeUndefined()
    expect(find(settingsNav(all, (f) => f === 'risk', false, () => ({ view: 'on', isNew: true })), 'risk')?.mark).toBe('new')
    expect(find(settingsNav(all, () => true, false, () => ({ view: 'on' })), 'risk')?.mark).toBeUndefined()
    // the permission still decides: a locked feature is not shown to someone who could not open it anyway
    expect(find(settingsNav(none, off, false, () => ({ view: 'locked' })), 'ai')).toBeUndefined()
  })

  it('finds the open section', () => {
    expect(settingsSection('/settings')).toBe('profile')
    expect(settingsSection('/settings/profile')).toBe('profile')
    expect(settingsSection('/settings/security/two-step')).toBe('security')
    expect(settingsSection('/settings/whatsapp/templates')).toBe('whatsapp')
    expect(settingsSection('/settings/team')).toBe('team')
    expect(settingsSection('/settings/audit')).toBe('audit')
    expect(settingsSection('/settings/workspace')).toBe('workspace')
    expect(settingsSection('/settings/organisation')).toBe('organisation')
    expect(settingsSection('/confirmations/settings')).toBe('confirmation')
    expect(settingsSection('/orders')).toBeNull()
  })
})

describe('notices region', () => {
  const list = [{ id: 'a:1', kind: 'info' as const }, { id: 'verify', kind: 'verify' as const }, { id: 'a:2', kind: 'incident' as const }, { id: 'a:3', kind: 'info' as const }, { id: 'suspended', kind: 'suspended' as const }]

  it('orders by urgency and keeps the order within a kind', () => {
    expect(orderBanners(list).map((b) => b.id)).toEqual(['suspended', 'a:2', 'verify', 'a:1', 'a:3'])
  })

  it('always shows suspension, maintenance and incidents; one other notice at most, the rest counted until opened', () => {
    expect(visibleBanners(list, false)).toEqual({ shown: [{ id: 'suspended', kind: 'suspended' }, { id: 'a:2', kind: 'incident' }], hidden: 3, live: 2 })
    expect(visibleBanners(list, true)).toMatchObject({ hidden: 0, live: 2 })
    expect(visibleBanners(list, true).shown).toHaveLength(5)
    const calm = list.filter((b) => b.kind === 'info' || b.kind === 'verify')
    expect(visibleBanners(calm, false)).toEqual({ shown: [{ id: 'verify', kind: 'verify' }], hidden: 2, live: 1 })
    const urgent = [{ id: 'maintenance', kind: 'maintenance' as const }, { id: 'suspended', kind: 'suspended' as const }]
    expect(visibleBanners(urgent, false)).toEqual({ shown: [urgent[1], urgent[0]], hidden: 0, live: 2 })
    expect(visibleBanners([], false)).toEqual({ shown: [], hidden: 0, live: 0 })
  })

  it('never uses lime, and only urgent kinds interrupt', () => {
    for (const style of Object.values(BANNER_STYLE)) expect(style.tone).not.toContain('lime')
    expect(Object.entries(BANNER_STYLE).filter(([, s]) => s.role === 'alert').map(([k]) => k).sort()).toEqual(['incident', 'maintenance', 'suspended'])
  })
})

describe('shell rules', () => {
  it('no lime on the light phone bars, and no physical left/right classes in the shell', () => {
    for (const f of ['AppTabBar', 'AppMore', 'AppMoreSheet', 'AppBanners', 'AppRail', 'AppTopBar', 'AppCommandBar', 'HelpMenu', 'AccountMenu', 'AgentStatusMenu', 'WorkspaceSwitcher', 'WorkspaceList']) {
      const src = app(`app/components/${f}.vue`)
      expect(src, f).not.toMatch(/(?:text|bg|border)-lime/)
      expect(src, f).not.toMatch(/\b(?:ml|mr|pl|pr|left|right)-\d/)
    }
  })

  it('the layout has a skip link, one main landmark and moves focus to it on a new page', () => {
    const src = app('app/layouts/default.vue')
    expect(src).toContain('href="#main"')
    expect(src.match(/<main id=/g)).toHaveLength(1)
    expect(src).toMatch(/watch\(\(\) => route\.path/)
  })

  it('adds no key under ui.* (the kit owns that namespace)', () => {
    const before = ['ui']
    expect(Object.keys(ar).filter((k) => k.startsWith('ui'))).toEqual(before)
  })
})

describe('features fallback', () => {
  const mem = () => { const m = new Map<string, string>(); return { getItem: (k: string) => m.get(k) ?? null, setItem: (k: string, v: string) => void m.set(k, v) } }
  it('keeps the last list per workspace', async () => {
    const { cacheFeatures, readCachedFeatures } = await import('../../app/utils/shell')
    const store = mem()
    expect(readCachedFeatures(store, 'w1')).toBeNull()
    cacheFeatures(store, 'w1', { campaigns: true, stores: false })
    expect(readCachedFeatures(store, 'w1')).toEqual({ campaigns: true, stores: false })
    expect(readCachedFeatures(store, 'w2')).toBeNull()
    store.setItem('trik.features.w3', 'not json')
    expect(readCachedFeatures(store, 'w3')).toBeNull()
    expect(readCachedFeatures(null, 'w1')).toBeNull()
  })
  it('backs off between retries', async () => {
    const { featuresRetryDelay } = await import('../../app/utils/shell')
    expect([0, 1, 2, 3, 9].map(featuresRetryDelay)).toEqual([15, 30, 60, 120, 120])
  })
})

describe('features cache', () => {
  it('is kept per workspace and cleared for every workspace on sign-out', () => {
    const m = new Map<string, string>([['other', 'x']])
    const store = { get length() { return m.size }, key: (i: number) => [...m.keys()][i] ?? null, getItem: (k: string) => m.get(k) ?? null, setItem: (k: string, v: string) => void m.set(k, v), removeItem: (k: string) => void m.delete(k) }
    cacheFeatures(store, 'w1', { risk: false })
    cacheFeatures(store, 'w2', { risk: true })
    store.setItem('trik.wa.onboarding.w1', '{}')
    expect(readCachedFeatures(store, 'w1')).toEqual({ risk: false })
    expect(readCachedFeatures(store, 'w2')).toEqual({ risk: true })
    clearCachedFeatures(store)
    expect(readCachedFeatures(store, 'w1')).toBeNull()
    expect(readCachedFeatures(store, 'w2')).toBeNull()
    expect(m.get('other')).toBe('x')
    // a WhatsApp signup left half-way does not outlive the session
    expect(m.has('trik.wa.onboarding.w1')).toBe(false)
  })
})
