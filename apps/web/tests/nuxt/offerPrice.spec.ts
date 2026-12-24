import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { clearNuxtData } from '#imports'
import OfferPrice from '../../layers/confirmations/components/OfferPrice.vue'
import { useSessionStore } from '../../app/stores/session'

const { api } = vi.hoisted(() => ({ api: { GET: vi.fn() } }))
mockNuxtImport('useApi', () => () => api)

describe('the price of an add-on offer', () => {
  beforeEach(() => { clearNuxtData(); useSessionStore().workspaceId = 'w1' })
  const mount = async (currency: string, modelValue: number) => {
    api.GET.mockResolvedValue({ data: { data: { currency, timezone: 'Africa/Cairo' } }, response: new Response(null, { status: 200 }) })
    const w = await mountSuspended(OfferPrice, { props: { modelValue, 'onUpdate:modelValue': (v: number) => void w.setProps({ modelValue: v }) } })
    const input = w.get('input')
    await vi.waitFor(() => expect(input.element.disabled).toBe(false))
    return { w, input, model: () => w.props('modelValue') as number }
  }

  it('shows the saved price as its currency writes it, and takes Arabic digits', async () => {
    const { w, input, model } = await mount('EGP', 12_050)
    expect(input.element.value).toBe('120.50')
    await input.setValue('١٥٠٫٧٥')
    expect(model()).toBe(15_075)
    expect(input.element.value).toBe('١٥٠٫٧٥') // what was typed stays
    w.unmount()
  })

  it('refuses decimals the currency does not have instead of rounding them, and says so', async () => {
    const { w, input, model } = await mount('EGP', 5000)
    await input.setValue('49.999')
    expect(model()).toBeNaN()
    expect(input.element.value).toBe('49.999')
    await input.trigger('focusout')
    expect(input.attributes('aria-invalid')).toBe('true')
    await input.setValue('49.99')
    expect(model()).toBe(4999)
    expect(input.attributes('aria-invalid')).not.toBe('true')
    w.unmount()
  })

  it('takes three decimals in Kuwaiti dinars', async () => {
    const { w, input, model } = await mount('KWD', 1250)
    expect(input.element.value).toBe('1.250')
    await input.setValue('2.375')
    expect(model()).toBe(2375)
    w.unmount()
  })
})
