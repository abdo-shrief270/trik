import { execFileSync } from 'node:child_process'
import { readdirSync, readFileSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { addIdRef, CHIP_TONE, checklistProgress, contrastRatio, deltaTone, describedBy, FOCUSABLE, isStacked, overflowEdges, placePopover, removeIdRef, rovingIndex, selectedTab, selectionState, tabDomId, tabPanelId, toggleAll, toggleOne } from '../../layers/ui/utils/kit'
import { ICONS, MIRRORED } from '../../layers/ui/utils/icons'
import { useConfirm, useConfirmQueue } from '../../layers/ui/composables/useConfirm'
import { useToast } from '../../layers/ui/composables/useToast'

const repo = join(import.meta.dirname, '../../../..')
const kitFile = (name: string) => readFileSync(join(repo, 'apps/web/layers/ui', name), 'utf8')

describe('roving focus (tabs, segmented control, menu)', () => {
  it('moves with the arrows and wraps at the ends', () => {
    expect(rovingIndex('ArrowRight', 0, 3)).toBe(1)
    expect(rovingIndex('ArrowRight', 2, 3)).toBe(0)
    expect(rovingIndex('ArrowLeft', 0, 3)).toBe(2)
    expect(rovingIndex('Home', 2, 3)).toBe(0)
    expect(rovingIndex('End', 0, 3)).toBe(2)
  })

  it('mirrors the horizontal arrows in RTL', () => {
    expect(rovingIndex('ArrowLeft', 0, 3, { rtl: true })).toBe(1)
    expect(rovingIndex('ArrowRight', 0, 3, { rtl: true })).toBe(2)
  })

  it('uses up and down for a vertical list, whatever the direction', () => {
    expect(rovingIndex('ArrowDown', 0, 3, { orientation: 'vertical', rtl: true })).toBe(1)
    expect(rovingIndex('ArrowUp', 0, 3, { orientation: 'vertical' })).toBe(2)
    expect(rovingIndex('ArrowRight', 0, 3, { orientation: 'vertical' })).toBe(-1)
  })

  it('skips disabled items and ignores other keys', () => {
    expect(rovingIndex('ArrowRight', 0, 4, { enabled: [0, 2, 3] })).toBe(2)
    expect(rovingIndex('End', 0, 4, { enabled: [0, 2] })).toBe(2)
    expect(rovingIndex('ArrowRight', 1, 4, { enabled: [0, 2] })).toBe(0) // focus was on a disabled item
    expect(rovingIndex('Enter', 0, 3)).toBe(-1)
    expect(rovingIndex('ArrowRight', 0, 0)).toBe(-1)
  })
})

describe('table selection', () => {
  const ids = ['a', 'b', 'c']
  it('knows none, some and all', () => {
    expect(selectionState([], ids)).toBe('none')
    expect(selectionState(['b'], ids)).toBe('some')
    expect(selectionState(['c', 'a', 'b'], ids)).toBe('all')
    expect(selectionState(['x'], ids)).toBe('none')
    expect(selectionState(['a'], [])).toBe('none')
  })

  it('"select all" selects the visible rows, then clears them, and keeps rows from other pages', () => {
    expect(toggleAll([], ids)).toEqual(['a', 'b', 'c'])
    expect(toggleAll(['b'], ids)).toEqual(['a', 'b', 'c'])
    expect(toggleAll(['a', 'b', 'c'], ids)).toEqual([])
    expect(toggleAll(['x', 'a', 'b', 'c'], ids)).toEqual(['x'])
    expect(toggleAll(['x'], ids)).toEqual(['x', 'a', 'b', 'c'])
  })

  it('toggles one row', () => {
    expect(toggleOne(['a'], 'b')).toEqual(['a', 'b'])
    expect(toggleOne(['a', 'b'], 'a')).toEqual(['b'])
  })
})

describe('popover placement (tooltip, help)', () => {
  const viewport = { width: 390, height: 800 }
  const size = { width: 200, height: 40 }

  it('centres above the trigger when there is room', () => {
    expect(placePopover({ top: 300, left: 150, width: 40, height: 20 }, size, viewport)).toEqual({ top: 252, left: 70, side: 'top' })
  })

  it('flips below near the top of the screen, and above near the bottom', () => {
    expect(placePopover({ top: 10, left: 150, width: 40, height: 20 }, size, viewport).side).toBe('bottom')
    expect(placePopover({ top: 780, left: 150, width: 40, height: 20 }, size, viewport, 'bottom').side).toBe('top')
  })

  it('stays inside the viewport at both edges (RTL and LTR alike)', () => {
    expect(placePopover({ top: 300, left: 0, width: 24, height: 24 }, size, viewport).left).toBe(8)
    expect(placePopover({ top: 300, left: 366, width: 24, height: 24 }, size, viewport).left).toBe(390 - 8 - 200)
  })
})

describe('scroll fade edges', () => {
  it('shows no fade when everything fits', () => {
    expect(overflowEdges(0, 300, 300, false)).toEqual({ left: false, right: false })
  })

  it('fades the side that hides content, left to right', () => {
    expect(overflowEdges(0, 600, 300, false)).toEqual({ left: false, right: true })
    expect(overflowEdges(150, 600, 300, false)).toEqual({ left: true, right: true })
    expect(overflowEdges(300, 600, 300, false)).toEqual({ left: true, right: false })
  })

  it('and right to left, where scrollLeft is negative', () => {
    expect(overflowEdges(0, 600, 300, true)).toEqual({ left: true, right: false })
    expect(overflowEdges(-150, 600, 300, true)).toEqual({ left: true, right: true })
    expect(overflowEdges(-300, 600, 300, true)).toEqual({ left: false, right: true })
  })
})

describe('checklist progress', () => {
  it('counts done steps and highlights the first one still to do', () => {
    const steps = [{ id: 'a', state: 'done' }, { id: 'b', state: 'pending' }, { id: 'c', state: 'todo' }, { id: 'd', state: 'todo' }] as const
    expect(checklistProgress(steps)).toEqual({ done: 1, total: 4, nextId: 'c', complete: false })
  })

  it('has no next step while only waiting, or when complete', () => {
    expect(checklistProgress([{ id: 'a', state: 'done' }, { id: 'b', state: 'pending' }]).nextId).toBeNull()
    expect(checklistProgress([{ id: 'a', state: 'done' }])).toEqual({ done: 1, total: 1, nextId: null, complete: true })
    expect(checklistProgress([]).complete).toBe(false)
  })
})

describe('small helpers', () => {
  it('colours a change by whether up is good', () => {
    expect(deltaTone(1)).toBe('success')
    expect(deltaTone(-1)).toBe('danger')
    expect(deltaTone(1, false)).toBe('danger')
    expect(deltaTone(-1, false)).toBe('success')
    expect(deltaTone(0)).toBe('neutral')
  })

  it('joins aria-describedby ids, or leaves the attribute out', () => {
    expect(describedBy('a-error', false, 'a-hint')).toBe('a-error a-hint')
    expect(describedBy(undefined, '', null)).toBeUndefined()
  })

  it('only mirrors icons that exist', () => {
    for (const name of MIRRORED) expect(ICONS[name]).toBeTypeOf('string')
  })

  it('no call site flips a mirrored icon in RTL itself (UiIcon already does: two flips point it the wrong way)', () => {
    const files = (dir: string): string[] => readdirSync(dir, { withFileTypes: true }).flatMap((e) =>
      e.isDirectory() ? (['node_modules', '.nuxt', '.output'].includes(e.name) ? [] : files(join(dir, e.name))) : e.name.endsWith('.vue') ? [join(dir, e.name)] : [])
    const app = join(repo, 'apps/web')
    const tag = new RegExp(`<UiIcon[^>]*name="(${MIRRORED.join('|')})"[^>]*\\brtl:[^>]*>`)
    const offenders = [...files(join(app, 'app')), ...files(join(app, 'layers')), ...files(join(repo, 'apps/admin/app'))]
      .filter((f) => tag.test(readFileSync(f, 'utf8')))
      .map((f) => relative(repo, f))
    expect(offenders).toEqual([])
  })
})

describe('tooltip target', () => {
  it('adds its id to aria-describedby without dropping what is there, and only once', () => {
    expect(addIdRef(null, 'tip')).toBe('tip')
    expect(addIdRef('f-error  f-hint', 'tip')).toBe('f-error f-hint tip')
    expect(addIdRef('f-hint tip', 'tip')).toBe('f-hint tip')
  })

  it('takes only its own id back out', () => {
    expect(removeIdRef('f-hint tip', 'tip')).toBe('f-hint')
    expect(removeIdRef('tip', 'tip')).toBeUndefined()
    expect(removeIdRef(null, 'tip')).toBeUndefined()
  })

  it('merges instead of overwriting, and makes a target without a focusable element focusable', () => {
    const src = kitFile('components/UiTooltip.vue')
    expect(src).not.toMatch(/setAttribute\('aria-describedby', id\)/)
    expect(src).toContain('addIdRef(el.getAttribute(\'aria-describedby\'), id)')
    expect(src).toContain("setAttribute('tabindex', '0')")
    // tabindex="-1" and disabled controls are not keyboard-reachable
    expect(FOCUSABLE).toContain('[tabindex]:not([tabindex="-1"])')
    expect(FOCUSABLE).toContain('button:not([disabled])')
  })
})

describe('tabs', () => {
  it('prefixes tab and panel ids with the instance id', () => {
    expect(tabDomId('orders', 'open')).toBe('orders-tab-open')
    expect(tabPanelId('orders', 'open')).toBe('orders-panel-open')
    expect(tabDomId('a', 'open')).not.toBe(tabDomId('b', 'open'))
    const src = kitFile('components/UiTabs.vue')
    expect(src).toContain('useId()')
    expect(src).not.toMatch(/:id="`tab-\$\{/)
  })

  it('selects the first tab when there is no model, or it names no tab', () => {
    const tabs = [{ id: 'open' }, { id: 'done' }]
    expect(selectedTab(tabs, undefined)).toBe('open')
    expect(selectedTab(tabs, 'gone')).toBe('open')
    expect(selectedTab(tabs, 'done')).toBe('done')
    expect(selectedTab([], undefined)).toBeUndefined()
  })
})

describe('kit source rules', () => {
  // The approved design (SPEC, "The look") lets lime onto a surface in one place: the "Trik'd" chip, with ink text.
  it("lime is the brand mark and the Trik'd chip only: no other kit component has a lime class, and lime text is never used", () => {
    const dir = join(repo, 'apps/web/layers/ui/components')
    const read = (f: string) => readFileSync(join(dir, f), 'utf8')
    const offenders = readdirSync(dir).filter((f) => /(?:text|bg|border|ring|fill|stroke)-lime\b/.test(read(f)))
    expect(offenders).toEqual(['UiTrikChip.vue'])
    expect(read('UiTrikChip.vue')).toMatch(/bg-lime[^"]*text-on-lime/)
    expect(CHIP_TONE.trik).toBe('bg-lime text-on-lime')
    for (const [tone, classes] of Object.entries(CHIP_TONE)) if (tone !== 'trik') expect(classes, tone).not.toContain('lime')
    for (const f of readdirSync(dir)) expect(read(f), f).not.toMatch(/(?:text|border)-lime\b/)
  })

  // In a template the build does not see the name and leaves it as text: the browser gets a dead <nuxtlink>.
  it('no template calls resolveComponent()', () => {
    for (const root of ['apps/web/app', 'apps/web/layers', 'apps/admin/app']) {
      for (const f of readdirSync(join(repo, root), { recursive: true, encoding: 'utf8' }).filter((x) => x.endsWith('.vue') && !x.includes('node_modules'))) {
        const src = readFileSync(join(repo, root, f), 'utf8')
        expect(src.slice(src.search(/^<template/m)), `${root}/${f}`).not.toContain('resolveComponent(')
      }
    }
  })

  it('UiInput calls useSlots() in setup, not inside a computed', () => {
    const src = kitFile('components/UiInput.vue')
    expect(src).toMatch(/^const slots = useSlots\(\)/m)
    expect(src).not.toMatch(/computed\([^\n]*useSlots\(\)/)
  })

  it('stacked-table row links and "Learn more" links are 44 px tall at phone width', () => {
    expect(kitFile('components/UiTable.vue')).toMatch(/<NuxtLink v-if="c\.primary[^>]*hit-44[^>]*stacked \? 'inline-flex min-h-11/)
    for (const f of ['components/UiHelp.vue', 'components/UiEmptyState.vue']) {
      const link = kitFile(f).match(/<a v-if="(?:href|learnMoreHref)"[^>]*>/)?.[0] ?? ''
      expect(link, f).toContain('max-md:min-h-11')
    }
  })

  it('UiTable stacks by the window, or by its own width with stackBelow', () => {
    // no stackBelow: the window being below `md` decides
    expect(isStacked(undefined, null, true)).toBe(true)
    expect(isStacked(undefined, 1200, true)).toBe(true)
    expect(isStacked(undefined, 300, false)).toBe(false)
    // stackBelow: the table's own width decides (a 700 px space beside a rail on a 1024 px window stacks)
    expect(isStacked(900, 700, false)).toBe(true)
    expect(isStacked(900, 900, false)).toBe(false)
    expect(isStacked(900, 1100, true)).toBe(false)
    // not measured yet: fall back to the window
    expect(isStacked(900, null, true)).toBe(true)
    expect(isStacked(900, null, false)).toBe(false)
  })

  it('a stacked UiTable never mixes the two layouts\' classes, keeps every card\'s border and tints a selected card', () => {
    const src = kitFile('components/UiTable.vue')
    // the old bugs: `last:border-0` beat the card border, and `bg-surface` beat the selected tint
    expect(src).not.toContain('max-md:')
    expect(src).toMatch(/const CARD = '[^']*\bborder\b[^']*'/)
    expect(src.match(/const CARD = '([^']*)'/)?.[1]).not.toContain('border-0')
    expect(src).toMatch(/stacked\.value\s*\? \[CARD, chosen \? 'border-indigo bg-indigo-soft' : 'border-line bg-surface'\]/)
    expect(src).toContain(':data-row-key="keyOf(row, i)"')
    expect(readFileSync(join(repo, 'apps/web/app/assets/css/main.css'), 'utf8')).toMatch(/@custom-variant stacked \(&:where\(\[data-stacked\], \[data-stacked\] \*\)\)/)
  })

  it('the token generator names the test that runs its --check', () => {
    const src = readFileSync(join(repo, 'packages/design-tokens/build.mjs'), 'utf8')
    expect(src).toContain('kit.spec.ts')
    expect(src).not.toContain('tokens.spec')
  })
})

describe('useConfirm', () => {
  it('queues questions and resolves each with its answer', async () => {
    const confirm = useConfirm()
    const { queue, settle } = useConfirmQueue()
    const first = confirm({ title: 'Delete?', tone: 'danger' })
    const second = confirm({ title: 'Send?' })
    expect(queue.value.map((q) => q.title)).toEqual(['Delete?', 'Send?'])
    settle(false)
    expect(await first).toBe(false)
    expect(queue.value.map((q) => q.title)).toEqual(['Send?'])
    settle(true)
    expect(await second).toBe(true)
    expect(queue.value).toEqual([])
    settle(true) // nothing left: a no-op
  })
})

describe('useToast', () => {
  it('announces the latest message, keeps four at most, and dismisses on time', () => {
    vi.useFakeTimers()
    const toast = useToast()
    toast.success('Saved')
    toast.error('Failed')
    expect(toast.toasts.value.map((t) => [t.tone, t.message])).toEqual([['success', 'Saved'], ['error', 'Failed']])
    expect(toast.announcement.value).toBe('Failed')
    vi.advanceTimersByTime(5000)
    expect(toast.toasts.value.map((t) => t.message)).toEqual(['Failed'])
    vi.advanceTimersByTime(3000)
    expect(toast.toasts.value).toEqual([])
    for (const n of [1, 2, 3, 4, 5]) toast.info(`m${n}`)
    expect(toast.toasts.value.map((t) => t.message)).toEqual(['m2', 'm3', 'm4', 'm5'])
    vi.runAllTimers()
    vi.useRealTimers()
  })

  it('announces the same message again when it comes twice in a row', () => {
    vi.useFakeTimers()
    const toast = useToast()
    toast.success('Saved')
    const first = toast.announcement.value
    toast.success('Saved')
    const second = toast.announcement.value
    toast.success('Saved')
    expect(second).not.toBe(first) // the live region's text changed, so it is read
    expect(toast.announcement.value).not.toBe(second)
    expect([first, second, toast.announcement.value].map((m) => m.trim())).toEqual(['Saved', 'Saved', 'Saved'])
    expect(toast.toasts.value.every((t) => t.message === 'Saved')).toBe(true)
    vi.runAllTimers()
    vi.useRealTimers()
  })

  it('keeps a toast with an action long enough to use it', () => {
    vi.useFakeTimers()
    const toast = useToast()
    const undo = vi.fn()
    const id = toast.success('Cancelled', { action: { label: 'Undo', onClick: undo } })
    vi.advanceTimersByTime(7000)
    expect(toast.toasts.value.map((t) => t.id)).toEqual([id])
    toast.toasts.value[0]!.action!.onClick()
    expect(undo).toHaveBeenCalledOnce()
    vi.advanceTimersByTime(1000)
    expect(toast.toasts.value).toEqual([])
    vi.useRealTimers()
  })
})

describe('design tokens', () => {
  const tokens = JSON.parse(readFileSync(join(repo, 'packages/design-tokens/tokens.json'), 'utf8'))

  it('tokens.css is generated from tokens.json (run `node packages/design-tokens/build.mjs`)', () => {
    expect(() => execFileSync('node', [join(repo, 'packages/design-tokens/build.mjs'), '--check'], { stdio: 'pipe' })).not.toThrow()
  })

  // WCAG 1.4.11: the boundary of a form control needs 3:1 against what is next to it
  it('form-control borders reach 3:1 on white and on paper', () => {
    const border = tokens.surface['border-control'].value
    expect(contrastRatio(border, tokens.surface.card.value)).toBeGreaterThanOrEqual(3)
    expect(contrastRatio(border, tokens.surface.page.value)).toBeGreaterThanOrEqual(3)
  })

  it('text colours reach 4.5:1 on their backgrounds', () => {
    const c = tokens.color
    const pairs: [string, string][] = [
      [c.muted.value, c.paper.value], [c.ink.value, c.paper.value], [c.indigo.value, c.white.value], [c.white.value, c.indigo.value],
      [c.success.value, c.success.bg], [c.warning.value, c.warning.bg], [c.danger.value, c.danger.bg], [c.info.value, c.info.bg],
      [c['risk-medium'].value, c.white.value], [c.white.value, c['danger-strong'].value], [c.clay.value, c.clay.bg],
      [c['danger-on-dark'].value, c.ink.value], [c.lime.value, c.ink.value], [c.mist.value, c.ink.value],
    ]
    for (const [fg, bg] of pairs) expect(contrastRatio(fg, bg), `${fg} on ${bg}`).toBeGreaterThanOrEqual(4.5)
  })

  it('the kit uses tokens only: no one-off hex colours or px font sizes in layers/ui', () => {
    const dir = join(repo, 'apps/web/layers/ui')
    const files = execFileSync('find', [dir, '-name', '*.vue', '-o', '-name', '*.ts'], { encoding: 'utf8' }).trim().split('\n')
    const offenders = files.filter((f) => /#[0-9A-Fa-f]{6}\b|#[0-9A-Fa-f]{3}\b(?![0-9A-Za-z])|text-\[\d+px\]/.test(readFileSync(f, 'utf8').replace(/#\{?[0-9]+/g, '')))
    expect(offenders.map((f) => f.replace(`${dir}/`, ''))).toEqual([])
  })
})
