import type { components } from '~/types/api'
import type { ActionRequest } from '~/components/ActionDialog.vue'

export type AdminUser = components['schemas']['AdminUser']
export type UserAction = 'suspend' | 'reactivate' | 'revoke-sessions' | 'resend-verification' | 'reset-two-factor' | 'change-email' | 'unlock'

/** What staff may do to an account (#423, H7), from the user's page and from the list's panel. Never on one's own account. */
export function useUserActions(onUser: (u: AdminUser) => void) {
  const { t } = useI18n()
  const session = useAdminSession()
  const api = useAdminApi()
  const dialog = ref<ActionRequest | null>(null)

  /** The actions that make sense for this account and that this role may take. */
  function allowed(u: Pick<AdminUser, 'id' | 'two_factor' | 'email_verified_at' | 'suspended_at'> & { locked: boolean }): UserAction[] {
    if (u.id === session.staff.value?.id) return []
    const manage = session.can('platform.accounts.manage')
    const suspend = session.can('platform.accounts.suspend')
    return [
      ...(manage && u.locked ? ['unlock' as const] : []),
      ...(manage ? ['revoke-sessions' as const] : []),
      ...(manage && !u.email_verified_at ? ['resend-verification' as const] : []),
      ...(manage ? ['change-email' as const] : []),
      ...(manage && u.two_factor ? ['reset-two-factor' as const] : []),
      ...(suspend ? [u.suspended_at ? 'reactivate' as const : 'suspend' as const] : []),
    ]
  }

  function act(action: UserAction, u: Pick<AdminUser, 'id' | 'email'>) {
    dialog.value = {
      title: t(`actions.user.${action}`),
      target: u.email,
      description: t(`actions.user.${action}Hint`, { email: u.email }),
      danger: ['suspend', 'reset-two-factor', 'change-email'].includes(action),
      fields: action === 'suspend' ? { confirmText: u.email } : action === 'change-email' ? { email: true } : action === 'reset-two-factor' ? { identityChecks: true } : undefined,
      run: async (input) => {
        const args = { params: { path: { user: u.id } }, body: { reason: input.reason } }
        const res = await adminCall(() => {
          switch (action) {
            case 'suspend': return api.POST('/admin/users/{user}/suspend', args)
            case 'reactivate': return api.POST('/admin/users/{user}/reactivate', args)
            case 'revoke-sessions': return api.POST('/admin/users/{user}/revoke-sessions', args)
            case 'resend-verification': return api.POST('/admin/users/{user}/resend-verification', args)
            case 'unlock': return api.POST('/admin/users/{user}/unlock', args)
            case 'reset-two-factor': return api.POST('/admin/users/{user}/reset-two-factor', { ...args, body: { reason: input.reason, identity_checks: input.identity_checks! } })
            default: return api.POST('/admin/users/{user}/change-email', { ...args, body: { reason: input.reason, email: input.email! } })
          }
        })
        onUser(res.data)
        useToast().success(t(`actions.user.${action}Done`))
      },
    }
  }
  /** Ours, in the staff member's language, for the refusals we know. */
  const explain = (p: ApiProblem) => { const key = userActionProblemKey(p); return key ? t(key, { n: RESEND_PER_HOUR }) : null }
  return { dialog, explain, allowed, act }
}
