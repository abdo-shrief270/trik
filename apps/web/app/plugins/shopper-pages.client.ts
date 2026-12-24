/**
 * The pages a shop's customer opens (`/pay/<token>`, `/track/<token>`) never ask who is signed in to Trik: the global
 * route middleware would load the seller's session (`GET /auth/me`, with cookies) first, one more request on a slow
 * phone and none of the page's business. As the website chat does, this marks the session loaded, with nobody in it.
 * It also drops the list of the seller app's scripts that the browser would fetch ahead once the page is idle: a
 * customer never opens those screens.
 */
export default defineNuxtPlugin({
  name: 'trik:shopper-pages',
  setup() {
    if (!isShopperPath(window.location.pathname)) return
    useSessionStore().loaded = true
    document.querySelector('template[data-nuxt-prefetch]')?.remove()
  },
})
