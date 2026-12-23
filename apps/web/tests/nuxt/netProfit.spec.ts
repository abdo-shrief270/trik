import { describe, expect, it } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import NetProfit from '../../layers/orders/components/NetProfit.vue'

let manages = true
mockNuxtImport('usePermissions', () => () => ({ can: () => manages }))
const profit = (o: object) => ({ amount: 96_000, currency: 'EGP', estimated: false, costed: true, ...o })
const show = (p: object, worded = false) => mountSuspended(NetProfit, { props: { profit: profit(p), worded } })

describe('an order\'s net profit', () => {
  it('is never the order\'s amount when no product has a cost: a dash that leads to the costs', async () => {
    const w = await show({ costed: false, estimated: true })
    expect(w.text()).toBe('–')
    expect(w.get('a').attributes('href')).toBe('/settings/message-costs/products')
    expect(w.get('a').attributes('title')).toBeTruthy()
    manages = false // may see profit, not enter costs
    const reader = await show({ costed: false, estimated: true })
    expect(reader.find('a').exists()).toBe(false)
    expect((await show({ costed: false, estimated: true }, true)).text()).not.toContain('960')
    manages = true
  })

  it('keeps a table column narrow: "est." goes under the amount', async () => {
    const w = await mountSuspended(NetProfit, { props: { profit: profit({ estimated: true }), below: true } })
    expect(w.findAll('span').at(-1)!.classes()).toContain('unstacked:block')
  })

  it('is green or red only when it is final; an estimate says so in words', async () => {
    expect((await show({})).html()).toContain('text-success')
    expect((await show({ amount: -500 })).html()).toContain('text-danger')
    const w = await show({ estimated: true })
    expect(w.text()).toContain('960')
    expect(w.html()).not.toMatch(/text-(success|danger)/)
    expect(w.findAll('span').at(-1)!.text()).not.toBe('')
  })
})
