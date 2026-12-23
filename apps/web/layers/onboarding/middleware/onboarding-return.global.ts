import { returnRedirect } from '../utils/onboarding'

/**
 * A WhatsApp provider or a store platform sends the browser back to Settings (the API's fixed return address).
 * When that connection was started from onboarding in this tab a short while ago, show the result there instead:
 * the query goes along unchanged, and the onboarding page checks it exactly as Settings does (the signup's one-time
 * state, kept in this browser). Nothing else is ever redirected.
 */
export default defineNuxtRouteMiddleware((to) => {
  if (import.meta.server) return
  const path = returnRedirect(to.path, to.query as Record<string, unknown>, window.sessionStorage, useSessionStore().workspaceId ?? '')
  if (path) return navigateTo({ path, query: to.query }, { replace: true })
})
