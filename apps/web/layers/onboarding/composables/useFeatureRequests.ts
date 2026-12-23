/**
 * What a person can ask about a feature that is not on for them (M9, W60): "Tell me" when a coming one is ready (one
 * email, once), and "Ask the owner to upgrade" for one in a bigger plan (at most once a week). The list is read again
 * after, so every place that shows the feature agrees.
 */
export function useFeatureRequests(feature: MaybeRefOrGetter<string>) {
  const { t } = useI18n()
  const toast = useToast()
  const session = useSessionStore()
  const { detail, refresh } = useFeatures()
  const busy = ref(false)
  const done = ref(false)
  watch(() => [toValue(feature), session.workspaceId], () => (done.value = false))
  const told = computed(() => done.value || !!detail(toValue(feature))?.notify)
  const asked = computed(() => done.value || !!detail(toValue(feature))?.upgradeRequested)
  const at = () => ({ params: { ...inWorkspaceOnce(), path: { feature: toValue(feature) } } })

  async function run(send: () => Promise<unknown>) {
    if (busy.value) return
    busy.value = true
    try {
      await send()
      done.value = true
      void refresh()
    } catch (e) {
      // 409: it changed meanwhile (it is on now, or no longer coming): the list has the answer
      if (e instanceof ApiError && e.status === 409) void refresh()
      toast.error(t(e instanceof ApiError ? (e.status === 409 ? 'featurePage.requests.changed' : problemMessageKey(e.problem)) : 'errors.generic'))
    } finally {
      busy.value = false
    }
  }
  const tellMe = () => run(() => call(useApi().POST('/workspace/features/{feature}/notify', at())))
  const askOwner = () => run(() => call(useApi().POST('/workspace/features/{feature}/upgrade-request', at())))
  return { busy, told, asked, tellMe, askOwner }
}
