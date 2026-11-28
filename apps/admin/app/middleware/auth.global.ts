/** Every page needs a staff session except sign-in. The staff profile is loaded once per tab (GET /admin/me). */
export default defineNuxtRouteMiddleware(async (to) => {
  const session = useAdminSession()
  if (to.path === '/sign-in') return session.token.value && session.staff.value ? navigateTo('/') : undefined
  if (!session.token.value) return navigateTo('/sign-in')
  if (!session.staff.value) {
    try {
      const me = await adminCall(() => useAdminApi().GET('/admin/me'))
      session.staff.value = me.data
    } catch {
      session.clear()
      return navigateTo('/sign-in')
    }
  }
})
