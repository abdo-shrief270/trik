import type { Feature, FeatureChange, FeatureFlag, FeatureState } from '~/utils/features'

/** Features, rules and rollouts in words, in the staff member's language: one place, so every screen says the same thing. */
export function useFeatureWords() {
  const { t, te, locale } = useI18n()
  const { day, when, num, count } = useWhen()
  const plans = useState<{ key: string; name: string; name_ar: string; workspaces: number }[]>('hq-plan-names', () => [])
  const sep = computed(() => t('states.listSep'))

  const name = (key: string) => (te(`ff.names.${key}`) ? t(`ff.names.${key}`) : featureWords(key))
  const plan = (key: string) => {
    const p = plans.value.find((x) => x.key === key)
    if (p) return locale.value === 'ar' ? p.name_ar : p.name
    return key === 'trial' ? t('ff.trial') : featureWords(key)
  }
  const planList = (keys?: readonly string[] | null) => (keys ?? []).map(plan).join(sep.value)
  const stage = (s?: string | null) => (s ? t(`ff.stages.${s}`) : t('ff.stages.none'))
  const view = (v: string) => t(`ff.views.${v}`)
  const where = (f: Pick<Feature, 'state' | 'config' | 'emergency_at'>) => t(`ff.where.${whereKey(f)}`)
  const percent = (n: number) => `${num(n)}%`
  /** The lines under "where it stands": the plans, and the step when it isn't everybody yet. */
  const whereSub = (f: Feature) => [
    ...(f.state === 'plans' && f.plans?.length ? [planList(f.plans)] : []),
    ...(hasPercent(f.state) && f.percent < 100 ? [t('ff.atPercent', { p: percent(f.percent) })] : []),
    ...(f.paused_at && !f.emergency_at ? [t('ff.paused')] : []),
  ]
  /** What a change does: "100%", "By plan: Growth", "Off". */
  const change = (c: { state?: FeatureState | null; plans?: string[] | null; percent?: number | null }) => {
    const who = c.state === 'plans' || (!c.state && c.plans?.length) ? (c.plans?.length ? t('ff.byPlans', { plans: planList(c.plans) }) : t('ff.where.plans')) : c.state ? t(c.state === 'default' ? 'ff.where.default' : `ff.where.${c.state}`) : ''
    const p = typeof c.percent === 'number' && (!who || c.percent < 100) ? percent(c.percent) : ''
    return [who, p].filter(Boolean).join(' · ') || '–'
  }
  /** Why one workspace has a feature or not, from the rule the API says decided it. */
  const why = (f: FeatureFlag) => {
    const rule = f.rule ?? f.source
    const detail = f.detail ?? ''
    if (rule === 'override') return t(f.enabled ? 'ff.why.overrideOn' : 'ff.why.overrideOff')
    if (rule === 'needs') return t('ff.why.needs', { feature: name(detail) })
    if (rule === 'plan' || rule === 'not_in_plan') return t(`ff.why.${rule}`, { plan: detail ? plan(detail) : t('ff.why.noPlan') })
    if (rule === 'rollout_waiting') return t('ff.why.rollout_waiting', { p: detail ? `${detail.replace('%', '')}%` : '' })
    if (rule === 'default') return t(f.default ? 'ff.why.defaultOn' : 'ff.why.defaultOff')
    return te(`ff.why.${rule}`) ? t(`ff.why.${rule}`) : rule
  }
  const rule = (r: string) => (te(`ff.rules.${r}`) ? t(`ff.rules.${r}`) : r)
  /** One line of a feature's history. */
  const action = (a: string) => (te(`ff.actions.${a.replace('features.', '')}`) ? t(`ff.actions.${a.replace('features.', '')}`) : a)
  const nextChange = (f: Feature, changes?: FeatureChange[] | null) => {
    if (!f.next_change?.at) return ''
    const c = changes?.find((x) => x.id === f.next_change?.id)
    return c ? `${day(f.next_change.at, 'short')} · ${change(c)}` : day(f.next_change.at, 'short')
  }
  /** Where a feature stands, on one line: "By plan · Growth · at 25%". */
  const standing = (f: Feature) => [where(f), ...whereSub(f)].join(' · ')
  const explain = (p: ApiProblem) => {
    // someone changed it since: what it is now, and the same button asks again
    const now = featureNow(p)
    if (now) return t('ff.changedNow', { feature: name(now.feature), now: standing(now) })
    const key = featureErrorKey(p)
    return key ? t(key) : null
  }

  /** The plans' names and how many workspaces are on each (read once; the matrix page refreshes it). */
  async function loadPlans() {
    if (plans.value.length) return
    try {
      setPlans((await adminCall(() => useAdminApi().GET('/admin/features/plans'))).data.plans)
    } catch { /* the plans' keys are shown instead of their names */ }
  }
  function setPlans(rows: { key?: string; name?: string; name_ar?: string; workspaces?: number }[]) {
    plans.value = rows.map((p) => ({ key: p.key ?? '', name: p.name ?? p.key ?? '', name_ar: p.name_ar ?? p.name ?? p.key ?? '', workspaces: p.workspaces ?? 0 }))
  }
  return { name, plan, planList, plans, loadPlans, setPlans, stage, view, where, whereSub, standing, percent, change, why, rule, action, nextChange, explain, when, day, num, count, workspaces: (n?: number | null) => count('workspaces', n) }
}
