import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import UiListMotion from '../../layers/ui/components/UiListMotion.vue'
import UiMenu from '../../layers/ui/components/UiMenu.vue'
import UiMenuItem from '../../layers/ui/components/UiMenuItem.vue'
import UiMultiSelect from '../../layers/ui/components/UiMultiSelect.vue'
import UiProblemState from '../../layers/ui/components/UiProblemState.vue'
import UiTable from '../../layers/ui/components/UiTable.vue'
import UiStat from '../../layers/ui/components/UiStat.vue'
import UiThemePicker from '../../layers/ui/components/UiThemePicker.vue'
import { useDialog } from '../../layers/ui/composables/useDialog'

/** Behaviour of the kit that only shows once a component is mounted. */
const settle = async () => { await nextTick(); await nextTick() }

describe('useDialog', () => {
  it('opens a dialog that is rendered after it was asked to open (details that load into the end panel)', async () => {
    const open = ref(false)
    const ready = ref(false)
    const Panel = { setup() { const { dialog } = useDialog(open); return () => (ready.value ? h('dialog', { ref: dialog }, 'x') : h('p')) } }
    const w = await mountSuspended(Panel, { attachTo: document.body })
    open.value = true
    await settle()
    ready.value = true
    await settle()
    expect((w.element.ownerDocument.querySelector('dialog') as HTMLDialogElement).open).toBe(true)
    w.unmount()
  })
  it('content that arrives after it opened takes the keyboard, and never from someone already on a control', async () => {
    const late = ref(0)
    const Panel = { setup() { const { dialog } = useDialog(ref(true)); return () => h('dialog', { ref: dialog }, late.value ? Array.from({ length: late.value }, (_, i) => h('button', { key: -i }, `b${i}`)).reverse() : 'Loading') } }
    const w = await mountSuspended(Panel, { attachTo: document.body })
    await settle()
    late.value = 1
    await settle()
    await new Promise((r) => setTimeout(r))
    expect(document.activeElement?.textContent).toBe('b0')
    late.value = 2
    await settle()
    await new Promise((r) => setTimeout(r))
    expect(document.activeElement?.textContent).toBe('b0')
    w.unmount()
  })
})

describe('useDialog, open for a while', () => {
  it('leaves someone who pressed on plain text where they are, but finds the keyboard again when its control goes', async () => {
    const news = ref(0)
    const gone = ref(false)
    const Panel = { setup() { const { dialog } = useDialog(ref(true)); return () => h('dialog', { ref: dialog }, [gone.value ? null : h('button', { id: 'first' }, 'first'), h('button', { id: 'second' }, 'second'), h('p', `news ${news.value}`), Array.from({ length: news.value }, () => h('i', 'x'))]) } }
    const w = await mountSuspended(Panel, { attachTo: document.body })
    const quiet = async () => { await settle(); await new Promise((r) => setTimeout(r)) }
    await quiet()
    const first = document.querySelector<HTMLElement>('#first')!
    first.focus()
    first.blur() // what a press on text that takes no focus does
    news.value++
    await quiet()
    expect(document.activeElement?.id).not.toBe('first')
    first.focus()
    gone.value = true
    await quiet()
    expect(document.activeElement?.id).toBe('second')
    w.unmount()
  })
})

describe('UiTable', () => {
  const columns = [{ id: 'name', label: 'Name' }, { id: 'fee', label: 'Fee', numeric: true }]
  const slots = { 'total-fee': () => 'EGP 90' } as never
  it('prints a row of sums under the rows, and none without rows', async () => {
    const w = await mountSuspended(UiTable, { props: { caption: 'x', columns, rows: [{ id: '1', name: 'a', fee: 90 }], totalLabel: 'Sum' } as never, slots })
    expect(w.find('[data-total]').text()).toContain('Sum')
    expect(w.find('[data-total]').text()).toContain('EGP 90')
    await w.setProps({ rows: [] } as never)
    expect(w.find('[data-total]').exists()).toBe(false)
    w.unmount()
  })
})

describe('UiMenu', () => {
  const press = (key: string) => document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
  const slots = (items: () => unknown) => ({ trigger: ({ toggle, attrs }: { toggle: () => void; attrs: Record<string, unknown> }) => h('button', { ...attrs, onClick: toggle }, 'open'), default: items })

  it('reaches choices (menuitemradio) with the keyboard, and Esc closes', async () => {
    const w = await mountSuspended(UiMenu, { attachTo: document.body, props: { label: 'Sort' }, slots: slots(() => ['a', 'b'].map((s) => h(UiMenuItem, { checked: s === 'a' }, () => s))) as never })
    await w.find('button').trigger('click')
    await settle()
    expect(document.activeElement?.textContent).toBe('a')
    press('ArrowDown')
    expect(document.activeElement?.textContent).toBe('b')
    press('Escape')
    await settle()
    expect(document.activeElement?.textContent).toBe('open')
    w.unmount()
  })

  it('the theme choice inside a menu is made of menu items', async () => {
    const w = await mountSuspended(UiThemePicker, { props: { compact: true, menu: true } })
    expect(w.findAll('[role=menuitemradio]')).toHaveLength(3)
    expect(w.find('[role=radiogroup]').exists()).toBe(false)
    w.unmount()
  })

  it('a disabled link is a disabled button, not a link that still works', async () => {
    const w = await mountSuspended(UiMenuItem, { props: { to: '/orders', disabled: true }, slots: { default: () => 'x' } })
    expect(w.find('a').exists()).toBe(false)
    expect(w.find('button').attributes('disabled')).toBeDefined()
    w.unmount()
  })
})

describe('UiMultiSelect', () => {
  const options = [{ value: 'c', label: 'Cairo' }, { value: 'g', label: 'Giza' }]
  const box = (w: { find: (s: string) => { attributes: (n: string) => string | undefined } }) => w.find('[role=combobox]').attributes('aria-expanded')

  it('stays closed after "Done", and typing opens it again', async () => {
    const w = await mountSuspended(UiMultiSelect, { attachTo: document.body, props: { label: 'City', options, modelValue: [] } })
    await w.find('[role=combobox]').trigger('click')
    expect(box(w)).toBe('true')
    const buttons = w.findAll('button')
    ;(buttons[buttons.length - 1]!.element as HTMLElement).focus()
    await buttons[buttons.length - 1]!.trigger('click')
    await settle()
    expect(box(w)).toBe('false')
    await w.find('[role=combobox]').setValue('gi')
    expect(box(w)).toBe('true')
    w.unmount()
  })

  it('a remote choice keeps its label when the next search answers other options', async () => {
    const w = await mountSuspended(UiMultiSelect, { props: { label: 'City', options, modelValue: ['g'], remote: true } })
    await w.setProps({ options: [{ value: 'a', label: 'Aswan' }] })
    expect(w.text()).toContain('Giza')
    w.unmount()
  })
})

describe('markup', () => {
  it('a stat with `to` is a real link', async () => {
    const w = await mountSuspended(UiStat, { props: { label: 'Unread', value: 3, to: '/inbox' } })
    expect(w.element.tagName).toBe('A')
    expect(w.attributes('href')).toBe('/inbox')
    w.unmount()
  })

  it('a problem state keeps its heading (the live region is around it)', async () => {
    const w = await mountSuspended(UiProblemState, { props: { kind: 'permission', title: 'No' } })
    expect(w.find('h2').attributes('role')).toBeUndefined()
    expect(w.find('[role=status] h2').text()).toBe('No')
    w.unmount()
  })

  it('rows of a list longer than 12 do not glide', async () => {
    const mount = (n: number) => { const keys = Array.from({ length: n }, (_, i) => `k${i}`); return mountSuspended(UiListMotion, { props: { tag: 'ul', keys }, slots: { default: () => keys.map((k) => h('li', { key: k }, k)) } }) }
    const short = await mount(12)
    const long = await mount(13)
    expect(short.classes()).not.toContain('ui-list-long')
    expect(long.classes()).toContain('ui-list-long')
    short.unmount(); long.unmount()
  })
})
