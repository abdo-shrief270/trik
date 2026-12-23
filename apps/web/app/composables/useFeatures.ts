import type { ShellFeature } from '~/utils/shell'
import type { FeatureDetail, FeatureView } from '~/utils/features'

interface FeaturesAnswer { features: Record<string, boolean>; details: Record<string, FeatureDetail> }

/**
 * Which features are on in the current workspace (GET /workspace/features, #32), loaded next to the permissions
 * when a workspace is entered. The one place the app asks: navigation, settings sections and pages all use it.
 *
 *   const { enabled, view, mark, loaded } = useFeatures()
 *   enabled('campaigns')     // is it on (the API's routes answer)?
 *   view('campaigns')        // how it shows: 'on' | 'locked' | 'coming_soon' | 'hidden' (M9)
 *   mark('campaigns')        // the one mark for a menu item: 'new' | 'locked' | 'soon' | undefined
 *
 * Every menu entry, page, panel and button of a flagged feature goes through it, so a feature appears the moment
 * Trik HQ turns it on, without a release. It is a courtesy, never the guard: the API refuses too.
 * A feature that is off and that the API does not describe is `hidden`. `detail()` has the rest: the plan's name, new
 * since, seen, the Beta or Pilot badge, "on until", "tell me", asked to upgrade, hidden from the team.
 *
 * Until the list arrives only the core features count as on, so nothing appears and then fails. When it cannot be
 * read, it is asked again (a few quick tries, then with a growing pause) and the last list read for this workspace
 * (sessionStorage) stays in use, so Stores, Risk and Campaigns do not disappear until a reload. The pages still
 * handle the API's 404 for a feature that was turned off a moment ago.
 */
export function useFeatures() {
  const session = useSessionStore()
  const store = () => (import.meta.client ? sessionStorage : null)
  let failures = 0
  let timer: ReturnType<typeof setTimeout> | undefined
  const { data, status, refresh } = useAsyncData(
    () => `features:${session.workspaceId}`,
    async (): Promise<FeaturesAnswer | null> => {
      const id = session.workspaceId
      if (!id) return null
      clearTimeout(timer)
      try {
        const answer = (await withRetry(async () => (await call(useApi().GET('/workspace/features', { params: inWorkspace() }))).data, [1500, 4000, 8000]))
        failures = 0
        cacheFeatures(store(), id, answer.features)
        return { features: answer.features, details: parseFeatureDetails(answer) }
      } catch {
        if (import.meta.client) timer = setTimeout(() => void refresh(), featuresRetryDelay(failures++) * 1000)
        const cached = readCachedFeatures(store(), id)
        return cached ? { features: cached, details: {} } : null
      }
    },
    // defer: every menu, page and button that asks shares one request instead of cancelling the last one's
    { watch: [() => session.workspaceId], default: () => null, dedupe: 'defer' },
  )
  onScopeDispose(() => clearTimeout(timer))

  /** Hidden from the team by an owner: for everyone else it is as if it were off (Settings › Features). */
  const away = (feature: string) => hiddenFromMe(data.value?.details[feature], session.workspace?.role)
  const enabled = (feature: ShellFeature) => !away(feature) && featureEnabled(data.value?.features, feature)
  /** An opt-in feature (`whatsapp_onboarding`): on only when the list says so. */
  const optIn = (feature: string) => !away(feature) && optInEnabled(data.value?.features, feature)
  /** How the feature shows for this seller: `on`, `locked` (in a bigger plan), `coming_soon` or `hidden`. */
  const view = (feature: string): FeatureView => away(feature) ? 'hidden' : featureView(data.value?.features, data.value?.details ?? {}, feature, CORE_FEATURES)
  /** What the API said beyond on/off (the plan that includes it, since when it is new), or undefined on today's contract. */
  const detail = (feature: string): FeatureDetail | undefined => data.value?.details[feature]
  /** Turned on in the last 14 days and not opened by this person yet. */
  const isNew = (feature: string) => featureIsNew(detail(feature))
  /** The one mark a menu item, a title or a button shows for the feature's state. */
  const mark = (feature: string) => featureMark(view(feature), isNew(feature))
  /** The first answer has not arrived yet (opt-in screens wait for it instead of showing the old one first). */
  const pending = computed(() => (status.value === 'pending' || status.value === 'idle') && data.value === null)
  /** Every feature the API describes for this seller (Settings › Features). */
  const details = computed(() => data.value?.details ?? {})
  return { enabled, optIn, view, detail, details, isNew, mark, pending, loaded: computed(() => status.value === 'success' && data.value !== null), refresh }
}
