import { describe, expect, it, vi } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { defineComponent, h, nextTick } from 'vue'
import CsvImportModal from '../../layers/settings/components/CsvImportModal.vue'

describe('importing a CSV', () => {
  it('sends its own file when the page holds two imports (product costs and ad spend)', async () => {
    const done = { saved: 1, rows: 1, rejected: 0, errors: [] }
    const [ads, costs] = [vi.fn(async () => done), vi.fn(async () => done)]
    const w = await mountSuspended(defineComponent(() => () => h('div', [ads, costs].map((send, i) => h(CsvImportModal, { modelValue: i === 1, title: `import ${i}`, hint: '', send })))), { attachTo: document.body })
    const second = w.findAllComponents(CsvImportModal)[1]!
    const input = second.find('input[type=file]')
    const file = new File(['sku,cost\nA,1'], 'costs.csv', { type: 'text/csv' })
    Object.defineProperty(input.element, 'files', { value: [file] })
    await input.trigger('change')
    const button = second.findAll('button[type=submit]').at(-1)!.element as HTMLButtonElement
    expect(button.form).toBe(second.find('form').element)
    second.find('form').element.requestSubmit(button)
    await vi.waitFor(() => expect(costs).toHaveBeenCalledOnce())
    await nextTick()
    expect(ads).not.toHaveBeenCalled()
    w.unmount()
  })
})
