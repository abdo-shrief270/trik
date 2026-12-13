/**
 * Every page needs a signed-in user unless it says otherwise:
 *   definePageMeta({ auth: 'guest' })   sign-in, sign-up…: signed-in users go home
 *   definePageMeta({ auth: 'public' })  anyone (e.g. /verified, opened from an email)
 */
export default defineNuxtRouteMiddleware(async (to) => {
  const session = useSessionStore()
  if (!session.loaded) {
    try {
      await session.load()
    } catch {
      // The API is unreachable or rate limited (session.unavailable): app.vue shows that instead of the page.
    }
  }

  const mode = to.meta.auth ?? 'required'
  if (mode === 'public') return
  // Who is signed in is unknown: never send a signed-in user to sign-in because of a 429 or a network blip.
  if (session.unavailable) return
  if (mode === 'guest') return session.user ? navigateTo(safeNext(to.query.next)) : undefined
  if (!session.user) return navigateTo({ path: '/sign-in', query: to.fullPath === '/' ? {} : { next: to.fullPath } })
})
