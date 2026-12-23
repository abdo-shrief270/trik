/**
 * The pages a shop's customer opens (`/pay/<token>`, `/track/<token>`) never ask who is signed in to Trik: the global
 * route middleware would load the seller's session (`GET /auth/me`, with cookies) first, one more request on a slow
 * phone and none of the page's business. As the website chat does, this marks the session loaded, with nobody in it.
 */
export default defineNuxtPlugin({
  name: 'trik:shopper-pages',
  setup() {
    if (isShopperPath(window.location.pathname)) useSessionStore().loaded = true
  },
})
