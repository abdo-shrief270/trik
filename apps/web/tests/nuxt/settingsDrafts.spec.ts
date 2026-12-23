import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h, nextTick, ref } from 'vue'
import UiEndPanel from '../../layers/ui/components/UiEndPanel.vue'
import UiFrame from '../../layers/ui/components/UiFrame.vue'
import { useDirtyPanel } from '../../layers/settings/composables/useDirtyPanel'
import { useSettingsDraft } from '../../layers/settings/composables/useSettingsDraft'

/** Unsaved changes of the settings pages: never lost silently, never written over what somebody else saved, never carried into another workspace. */
const { asked, answer } = vi.hoisted(() => ({ asked: [] as string[], answer: { leave: false } }))
mockNuxtImport('useConfirm', () => () => async (o: { title: string }) => { asked.push(o.title); return answer.leave })
mockNuxtImport('onBeforeRouteLeave', () => () => {})
const settle = async () => { for (let i = 0; i < 4; i++) await nextTick() }
async function mount<T>(setup: () => T) {
  let out!: T
  const w = await mountSuspended(defineComponent({ setup() { out = setup(); return () => h('div') } }))
  return { out, unmount: () => w.unmount() }
}
beforeEach(() => { asked.length = 0; answer.leave = false; useSessionStore().workspaceId = 'w1' })

describe('useSettingsDraft', () => {
  it('a refresh keeps what was typed, takes the rest, and one that failed changes nothing', async () => {
    const saved = ref<{ name: string; zone: string } | null>({ name: 'A', zone: 'Cairo' })
    const { out: form, unmount } = await mount(() => useSettingsDraft(() => saved.value))
    form.draft.value!.name = 'typed'
    saved.value = { name: 'A', zone: 'Riyadh' } // a colleague moved the workspace meanwhile
    await settle()
    expect(form.draft.value).toEqual({ name: 'typed', zone: 'Riyadh' })
    expect(form.patch()).toEqual({ name: 'typed' })
    saved.value = null
    await settle()
    expect(form.patch()).toEqual({ name: 'typed' })
    unmount()
  })

  it('after a save the answer is the draft, also when the API writes it another way', async () => {
    const saved = ref({ amount: '10' })
    const { out: form, unmount } = await mount(() => useSettingsDraft(() => saved.value))
    form.draft.value!.amount = '1,000'
    saved.value = { amount: '1000' }
    form.commit(saved.value)
    await settle()
    expect(form.changes.value).toBe(0)
    expect(form.draft.value).toEqual({ amount: '1000' })
    unmount()
  })

  it('another workspace starts clean', async () => {
    const saved = ref<{ name: string } | null>({ name: 'A' })
    const { out: form, unmount } = await mount(() => useSettingsDraft(() => saved.value))
    form.draft.value!.name = 'typed in w1'
    useSessionStore().workspaceId = 'w2'
    saved.value = null
    await settle()
    expect(form.draft.value).toBeNull()
    saved.value = { name: 'B' }
    await settle()
    expect(form.draft.value).toEqual({ name: 'B' })
    unmount()
  })
})

describe('useDirtyPanel', () => {
  it('asks before an edited row is replaced or closed, and the open row itself never asks', async () => {
    const [a, b] = [{ id: 'a' }, { id: 'b' }]
    const { out: p, unmount } = await mount(() => useDirtyPanel<{ id: string }>())
    await p.open(a)
    p.dirty.value = true
    await p.open(a)
    expect(asked).toHaveLength(0)
    await p.open(b)
    expect(asked).toHaveLength(1)
    expect(p.item.value).toEqual(a)
    expect(p.panel.value).toBe(true)
    answer.leave = true
    await p.open(undefined)
    expect(p.item.value).toBeUndefined()
    expect([p.dirty.value, p.panel.value]).toEqual([false, false])
    unmount()
  })

  it('a row of the workspace just left closes, without another question', async () => {
    const { out: p, unmount } = await mount(() => useDirtyPanel<{ id: string }>())
    await p.open({ id: 'a' })
    p.dirty.value = true
    useSessionStore().workspaceId = 'w2'
    await settle()
    expect([p.item.value, p.dirty.value, asked.length]).toEqual([undefined, false, 0])
    unmount()
  })
})

describe('UiFrame with a held end panel (a phone\'s sheet)', () => {
  const frame = async (held: boolean) => {
    const open = ref(true)
    const events: string[] = []
    const w = await mountSuspended(defineComponent({
      setup: () => () => h(UiFrame, { asideOpen: open.value, 'onUpdate:asideOpen': (v: boolean) => { open.value = v }, asideHeld: held, onAsideDismiss: () => events.push('dismiss') }, {
        aside: () => h(UiEndPanel, { title: 'Rate', onClose: () => events.push('close') }, () => h('input', { id: 'typed' })),
      }),
    }), { attachTo: document.body })
    await settle()
    return { w, open, events, dialog: () => w.element.ownerDocument.querySelector('dialog') as HTMLDialogElement }
  }
  it('keeps the form while it holds changes: the backdrop and the close button only ask', async () => {
    const { w, open, events, dialog } = await frame(true)
    dialog().dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await settle()
    expect([open.value, events]).toEqual([true, ['dismiss']])
    ;[...dialog().querySelectorAll('button')].at(-1)!.click()
    await settle()
    expect([open.value, events]).toEqual([true, ['dismiss', 'close']])
    expect(dialog().querySelector('#typed')).not.toBeNull()
    w.unmount()
  })
  it('folds away as before when there is nothing to lose', async () => {
    const { w, open, events, dialog } = await frame(false)
    dialog().dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await settle()
    expect([open.value, events]).toEqual([false, []])
    w.unmount()
  })
})
