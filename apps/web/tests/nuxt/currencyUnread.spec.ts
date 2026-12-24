import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { clearNuxtData } from '#imports'
import { defineComponent, h, ref } from 'vue'
import OrderItemsEditor from '../../layers/orders/components/OrderItemsEditor.vue'
import DiscountPanel from '../../layers/settings/components/DiscountPanel.vue'
import TargetDialog from '../../layers/team/components/TargetDialog.vue'
import { useWorkspaceSettings } from '../../app/composables/useWorkspaceSettings'
import { useSessionStore } from '../../app/stores/session'

// The shop's currency could not be read: no amount is typed (or shown for editing) with another currency's decimals.
const { api } = vi.hoisted(() => ({ api: { GET: vi.fn(), POST: vi.fn(), PATCH: vi.fn() } }))
mockNuxtImport('useApi', () => () => api)
mockNuxtImport('usePermissions', () => () => ({ can: () => true, loaded: ref(true) }))
const down = () => api.GET.mockResolvedValue({ error: { status: 500, code: 'internal-error' }, response: new Response(null, { status: 500 }) })
const up = () => api.GET.mockResolvedValue({ data: { data: { currency: 'KWD', timezone: 'Asia/Kuwait', country: 'KW', calendar: 'gregorian' } }, response: new Response(null, { status: 200 }) })
const notice = '[data-currency-unread]'

describe('amounts while the currency is unknown', () => {
  beforeEach(() => {
    api.GET.mockReset()
    clearNuxtData()
    useSessionStore().workspaceId = 'w1'
  })

  it('a new order waits for it, says why, and goes on after a retry', async () => {
    down()
    const w = await mountSuspended(OrderItemsEditor, { props: { modelValue: [{ title: 'Oud', variant: '', quantity: '1', price: '' }] } })
    await vi.waitFor(() => expect(w.find(notice).exists()).toBe(true))
    const price = () => w.get('input[inputmode=decimal]').element as HTMLInputElement
    expect(price().disabled).toBe(true)
    expect((w.get('input[inputmode=numeric]').element as HTMLInputElement).disabled).toBe(false) // the rest can be typed
    up()
    await w.get(`${notice} button`).trigger('click')
    await vi.waitFor(() => expect(price().disabled).toBe(false))
    expect(w.find(notice).exists()).toBe(false)
    expect(w.text()).toContain('KWD')
    w.unmount()
  })

  it('an order that has its own currency does not wait', async () => {
    down()
    const w = await mountSuspended(OrderItemsEditor, { props: { modelValue: [{ title: 'Oud', variant: '', quantity: '1', price: '1.250' }], currency: 'KWD' } })
    await vi.waitFor(() => expect(api.GET).toHaveBeenCalled())
    expect((w.get('input[inputmode=decimal]').element as HTMLInputElement).disabled).toBe(false)
    expect(w.find(notice).exists()).toBe(false)
    w.unmount()
  })

  it('a saved amount can be neither edited nor saved, then shows with the right decimals', async () => {
    down()
    const discount = { id: 'd1', name: 'Eid', automatic: false, code: 'EID', kind: 'fixed', value: 1250, max_discount: null, min_subtotal: 0, usage_limit: null, per_customer_limit: null, starts_at: null, ends_at: null, active: true, archived: false, used_count: 0 }
    const w = await mountSuspended(DiscountPanel, { props: { discount: discount as never, mayEdit: true } })
    await vi.waitFor(() => expect(w.find(notice).exists()).toBe(true))
    expect(w.get('fieldset').element.disabled).toBe(true)
    expect((w.get('button[type=submit]').element as HTMLButtonElement).disabled).toBe(true)
    up()
    await w.get(`${notice} button`).trigger('click')
    await vi.waitFor(() => expect(w.get('fieldset').element.disabled).toBe(false))
    expect(w.findAll('input[inputmode=decimal]').map((i) => (i.element as HTMLInputElement).value)).toContain('1.250')
    w.unmount()
  })

  afterEach(() => vi.useRealTimers())

  it('an answer that never comes is said after a few seconds, and asked for again', async () => {
    vi.useFakeTimers()
    api.GET.mockReturnValue(new Promise(() => {}))
    const w = await mountSuspended(OrderItemsEditor, { props: { modelValue: [{ title: 'Oud', variant: '', quantity: '1', price: '' }] } })
    await vi.advanceTimersByTimeAsync(4000)
    expect(w.find(notice).exists()).toBe(false) // a slow line is not a problem yet
    await vi.advanceTimersByTimeAsync(1500)
    expect(w.find(notice).exists()).toBe(true)
    up()
    await w.get(`${notice} button`).trigger('click')
    await vi.advanceTimersByTimeAsync(50)
    expect((w.get('input[inputmode=decimal]').element as HTMLInputElement).disabled).toBe(false)
    expect(w.find(notice).exists()).toBe(false)
    w.unmount()
  })

  it('a target typed before the currency came stays', async () => {
    let answer!: (v: unknown) => void
    api.GET.mockReturnValue(new Promise((r) => { answer = r }))
    const w = await mountSuspended(TargetDialog, { props: { modelValue: false, people: [{ id: 'u1', name: 'Mona' }], rows: [], month: '2026-12', monthName: 'December', pick: null, currency: 'KWD' } })
    await w.setProps({ modelValue: true })
    const field = () => w.get('#target input[inputmode=numeric]')
    await vi.waitFor(() => expect(w.find('#target').exists()).toBe(true))
    await field().setValue('40')
    answer({ data: { data: { currency: 'KWD', timezone: 'Asia/Kuwait' } }, response: new Response(null, { status: 200 }) })
    await vi.waitFor(() => expect((w.get('#target input[inputmode=decimal]').element as HTMLInputElement).disabled).toBe(false))
    expect((field().element as HTMLInputElement).value).toBe('40')
    w.unmount()
  })

  it('a later refresh that fails keeps the currency that was read', async () => {
    up()
    let s!: ReturnType<typeof useWorkspaceSettings>
    const w = await mountSuspended(defineComponent({ setup() { s = useWorkspaceSettings(); return () => h('div') } }))
    await vi.waitFor(() => expect(s.currencyKnown.value).toBe(true))
    down()
    await s.refresh()
    expect([s.currency.value, s.currencyKnown.value, s.currencyFailed.value]).toEqual(['KWD', true, false])
    w.unmount()
  })
})
