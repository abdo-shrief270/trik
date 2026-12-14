import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { buildHelpUrl, HELP_GUIDES, HELP_TOPICS, helpTopicForPath, type HelpTopic } from '../../app/utils/help'
import { BANNER_STYLE, moreIsCurrent, orderBanners, SETTINGS_NAV, settingsNav, settingsSection, SHELL_NAV, shellNav, shellSection, visibleBanners } from '../../app/utils/shell'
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
    expect(helpTopicForPath('/settings')).toBeNull()
    expect(helpTopicForPath('/')).toBe('getting-started')
  })

  it('no component writes a guide URL by hand', () => {
    for (const f of ['app/components/HelpMenu.vue', 'app/components/AppMoreSheet.vue', 'app/components/AppRail.vue', 'app/layouts/default.vue']) {
      expect(app(f), f).not.toMatch(/trik\.chat|\/help\//)
    }
  })
})

describe('shell navigation', () => {
  it('puts Home, Inbox, Confirm and Orders on the phone tab bar, and the rest behind More', () => {
    const nav = shellNav(all)
    expect(nav.tabs.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders'])
    expect(nav.more.map((i) => i.id)).toEqual(['results'])
    expect(nav.rail.map((i) => i.id)).toEqual(['home', 'inbox', 'confirmations', 'orders', 'results'])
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
  it('groups the sections and keeps every existing route', () => {
    expect(SETTINGS_NAV.flatMap((g) => g.items.map((i) => i.to))).toEqual([
      '/settings', '/settings/team', '/settings/whatsapp', '/settings/stores', '/confirmations/settings', '/settings/risk', '/settings/privacy',
    ])
    for (const item of SETTINGS_NAV.flatMap((g) => g.items)) {
      for (const locale of [ar, en]) expect((locale.settingsNav as Record<string, unknown>)[item.id], item.id).toBeTypeOf('string')
    }
  })

  it('drops sections, and empty groups, the member may not open', () => {
    expect(settingsNav(none).map((g) => g.id)).toEqual(['account'])
    expect(settingsNav((p) => p === 'risk.settings.view').map((g) => [g.id, g.items.map((i) => i.id)])).toEqual([['account', ['account']], ['orders', ['risk']]])
  })

  it('finds the open section', () => {
    expect(settingsSection('/settings')).toBe('account')
    expect(settingsSection('/settings/team')).toBe('team')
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
    for (const f of ['AppTabBar', 'AppMoreSheet', 'AppBanners', 'AppRail', 'AppRailItem', 'AppTopBar', 'HelpMenu', 'AccountMenu', 'WorkspaceSwitcher', 'WorkspaceList']) {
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
