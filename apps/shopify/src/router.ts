import { ref } from 'vue'

/** The pages: Shopify's address bar shows the same path under the app (App Bridge follows history.pushState). */
export type Page = 'home' | 'confirmation'
export const pageOf = (path: string): Page => (path.replace(/\/+$/, '') === '/confirmation' ? 'confirmation' : 'home')

export const page = ref<Page>(pageOf(location.pathname))

export function go(path: string): void {
  if (location.pathname !== path) history.pushState(null, '', path)
  page.value = pageOf(path)
}

/** Clicks on the page's own links, Shopify's menu included, change the page without loading it again. */
export function followLinks(): void {
  document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey) return
    const link = event.composedPath().find((n): n is HTMLElement => n instanceof HTMLElement && ['S-LINK', 'A', 'S-BUTTON'].includes(n.tagName) && !!n.getAttribute('href'))
    const href = link?.getAttribute('href')
    if (!link || !href?.startsWith('/') || href.startsWith('//') || link.getAttribute('target') === '_blank') return
    event.preventDefault()
    go(href)
  })
  addEventListener('popstate', () => (page.value = pageOf(location.pathname)))
}
