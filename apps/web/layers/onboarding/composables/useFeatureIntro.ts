import { dismissTip, NAMED_FEATURES, tipDismissed, whatsNew } from '../utils/featurePages'
import type { FeatureDetail } from '../../../app/utils/features'

/**
 * A feature that was just turned on (W61), for its own page:
 *
 *   const intro = useFeatureIntro('automations')
 *   <FeatureNewTip v-if="intro.tip.value" feature="automations" @done="intro.gotIt()" />
 *   <template v-if="intro.panel.value" #aside><FeatureWhatsNew feature="automations" @close="intro.closePanel()" /></template>
 *
 * `isNew` is the API's word (turned on in the last 14 days and not opened by this person: useFeatures). The tip is
 * the only one this feature ever shows; "Got it" is remembered on this device, and the panel closes for this visit.
 */
export function useFeatureIntro(feature: string) {
  const session = useSessionStore()
  const { isNew, detail, refresh } = useFeatures()
  const store = () => (import.meta.client ? localStorage : null)
  const dismissed = ref(tipDismissed(store(), session.user?.id, feature))
  const closed = ref(false)
  watch(() => session.user?.id, (id) => { dismissed.value = tipDismissed(store(), id, feature) })

  // New when the page opened stays new until it is left, though opening it is what makes it seen: the API is told at once
  // (the dot goes for this person on every device), and the list is read again on the way out.
  const fresh = ref(false)
  watch(() => [session.workspaceId, isNew(feature)] as const, ([ws, now], before) => {
    if (before && before[0] !== ws) fresh.value = false
    if (!now || fresh.value) return
    fresh.value = true
    void call(useApi().POST('/workspace/features/{feature}/seen', { params: { ...inWorkspace(), path: { feature } } })).catch(() => {})
  }, { immediate: true })
  onBeforeUnmount(() => { if (fresh.value) void refresh() })
  const tip = computed(() => fresh.value && !dismissed.value)
  const panel = computed(() => fresh.value && !closed.value)
  // what the API dates as turned on, of the features the app can name
  const items = computed(() => whatsNew(Object.fromEntries(NAMED_FEATURES.flatMap((f): [string, FeatureDetail][] => { const d = detail(f); return d ? [[f, d]] : [] }))))

  function gotIt() {
    dismissTip(store(), session.user?.id, feature)
    dismissed.value = true
  }
  return { fresh, tip, panel, items, gotIt, closePanel: () => { closed.value = true } }
}

