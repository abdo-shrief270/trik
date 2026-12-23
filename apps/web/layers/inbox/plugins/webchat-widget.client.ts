/**
 * The website chat widget (`/widget/<key>`, A15) is opened by a shop's visitors, inside an iframe on the shop's
 * website. It must never ask who is signed in to Trik: the global route middleware loads the seller's session
 * (`GET /auth/me`, with cookies) before every page, public ones included, unless the session store says it was
 * loaded already. On a widget address this marks it loaded, with nobody signed in, before the first navigation, so
 * no request for the session, the workspace or their live updates is ever made from a shop's page.
 *
 * It only acts when the page was opened on a widget address; the rest of the app is untouched.
 */
export default defineNuxtPlugin({
  name: 'trik:webchat-widget',
  setup() {
    if (!/^\/widget\/[^/]+\/?$/.test(window.location.pathname)) return
    useSessionStore().loaded = true
  },
})
