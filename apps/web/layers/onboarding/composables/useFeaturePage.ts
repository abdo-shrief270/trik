import { featurePage, findPlan, planLimits, type PlanLike } from '../utils/featurePages'

/**
 * What the shared feature pages (W60, W61, M9) say about one feature: its name, whose words to use, the plan that
 * includes it and what that plan gives, and who may change the plan. Everything about the plan comes from the API
 * (the feature list names the plan; `GET /billing/offer` and the subscription price and describe it), and only for
 * someone who may see billing: for everyone else the page names the plan and says who to ask.
 */
export function useFeaturePage(feature: MaybeRefOrGetter<string>) {
  const { t, te, locale } = useI18n()
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled, detail } = useFeatures()
  const { sub, mayView } = useBilling()

  const info = computed(() => featurePage(toValue(feature)))
  const name = computed(() => {
    const key = `featurePage.names.${toValue(feature)}`
    return info.value.name ? t(info.value.name) : te(key) ? t(key) : t('featurePage.names.general')
  })
  /** The plan the API names for a locked feature (a key or a name), or null on today's contract. */
  const planRef = computed(() => detail(toValue(feature))?.plan ?? null)
  const planNames = computed(() => detail(toValue(feature))?.planNames ?? null)
  const canUpgrade = computed(() => enabled('billing') && can('billing.subscription.manage'))

  const { data: offer } = useAsyncData(
    () => `feature-offer:${session.workspaceId}`,
    async (): Promise<PlanLike[] | null> => {
      if (!session.workspaceId || !mayView.value) return null
      try {
        return (await call(useApi().GET('/billing/offer', { params: inWorkspace() }))).data
      } catch {
        return null // the page then names the plan without its price: never an error for a courtesy
      }
    },
    { watch: [() => session.workspaceId, mayView], default: () => null },
  )

  const plan = computed(() => findPlan(offer.value, planRef.value))
  const current = computed<PlanLike | null>(() => sub.value?.plan ?? null)
  /** The plan's name as the seller reads it: from the offer when it is listed, else what the feature list said. */
  const planName = computed(() => (plan.value ? planLabel(plan.value, locale.value) : planRef.value ? planLabel({ name: planNames.value?.en ?? planNames.value?.ar ?? planRef.value, names: planNames.value }, locale.value) : null))
  const limits = computed(() => (plan.value ? planLimits(plan.value, current.value?.key === plan.value.key ? null : current.value) : []))

  // "Ask Laila to upgrade" (M9: name the owner). Only for a member who may see the team; otherwise "the owner".
  const { data: owner } = useAsyncData(
    () => `feature-owner:${session.workspaceId}`,
    async (): Promise<string | null> => {
      if (!session.workspaceId || canUpgrade.value || !can('workspace.members.view')) return null
      try {
        const members = (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []
        return members.find((m) => m.role === 'owner' && m.user_id !== session.user?.id)?.name ?? null
      } catch {
        return null
      }
    },
    { watch: [() => session.workspaceId, canUpgrade], default: () => null },
  )

  return { info, name, plan, planName, current, limits, canUpgrade, owner }
}
