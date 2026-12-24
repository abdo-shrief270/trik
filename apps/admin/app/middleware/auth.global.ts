/**
 * Every page needs a staff session except sign-in. The staff profile is loaded once per tab (GET /admin/me). When that
 * gets no answer about the session (a 429, no network, a deploy) the person stays signed in: app.vue shows a "try again".
 */
export default defineNuxtRouteMiddleware(async (to) => {
  const session = useAdminSession()
  if (to.path === '/sign-in') return session.token.value && session.staff.value ? navigateTo('/') : undefined
  if (session.token.value && !session.staff.value) await session.load()
  if (!session.token.value) return navigateTo('/sign-in')
})
