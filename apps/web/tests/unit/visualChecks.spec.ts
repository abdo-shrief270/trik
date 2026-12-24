import { afterEach, describe, expect, it, vi } from 'vitest'
// @ts-expect-error plain JavaScript, run by `pnpm visual`
import { crash, failures, mounted } from '../visual/audit.mjs'

/** A page as the two in-page checks see it. */
function page(o: { app?: object; lang?: string; text?: string; h1?: string }) {
  vi.stubGlobal('document', {
    documentElement: { lang: o.lang ?? 'ar' },
    body: { innerText: o.text ?? '' },
    querySelector: (s: string) => (s === 'h1' ? { textContent: o.h1 ?? 'الطلبات' } : { __vue_app__: o.app }),
  })
}
afterEach(() => vi.unstubAllGlobals())

describe('the visual checks wait for a page that is there', () => {
  it('needs the app mounted, the language set and something to read', () => {
    page({ app: {}, text: 'الطلبات' })
    expect(mounted()).toBe(true)
    page({ text: 'الطلبات' }) // prerendered, and its script never ran
    expect(mounted()).toBe(false)
    page({ app: {}, text: ' \n' })
    expect(mounted()).toBe(false)
    page({ app: {}, text: 'الطلبات', lang: '' })
    expect(mounted()).toBe(false)
  })
  it('an empty page fails, though nothing on it is cut off or unnamed', () => {
    const clean = { overflowX: 0, clipped: [], unnamed: [], unlabelled: [] }
    expect(failures({ ...clean, blank: false })).toEqual([])
    expect(failures({ ...clean, blank: true })).toEqual(['did not load: the page is empty'])
  })
  it('a table may scroll in its own box, except on a page that must fit', () => {
    const page = { blank: false, overflowX: 0, clipped: [], unnamed: [], unlabelled: [], tableOverflow: 55 }
    expect(failures(page)).toEqual([])
    expect(failures({ ...page, fits: true })).toEqual(['a table scrolls sideways by 55 px'])
    expect(failures({ ...page, fits: true, tableOverflow: 0 })).toEqual([])
  })
  it('sees a crash whatever the error page looks like', () => {
    const app = (error: unknown) => ({ $nuxt: { payload: { error } } })
    page({ app: app({ statusCode: 500, message: 'x is not a function' }), text: 'مفيش صفحة هنا', h1: 'مفيش صفحة هنا' })
    expect(crash()).toBe('500 x is not a function')
    page({ app: app(undefined), text: '404 Page not found', h1: ' 404 ' })
    expect(crash()).toBe('404 Page not found')
    page({ app: app(undefined), text: 'Order 500', h1: '#500' })
    expect(crash()).toBe('')
  })
})
