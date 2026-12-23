/**
 * What a member may do about a feature (feature flags v2): be told when a coming one is ready, ask the owner for one in
 * a bigger plan, and, for who manages the workspace, hide one from the team. Each refreshes useFeatures().
 */
export function useFeatureRequests() {
  const { t } = useI18n()
  const { refresh } = useFeatures()
  const { busy, run } = useSettingsAction()
  const path = (feature: string) => ({ ...inWorkspace(), path: { feature } })
  return {
    busy,
    tellMe: (feature: string) => run(`tell:${feature}`, async () => { await call(useApi().POST('/workspace/features/{feature}/notify', { params: path(feature) })); await refresh() }, t('featuresPage.tellDone')),
    askOwner: (feature: string) => run(`ask:${feature}`, async () => {
      const once = inWorkspaceOnce()
      await call(useApi().POST('/workspace/features/{feature}/upgrade-request', { params: { ...once, path: { feature } } }))
      await refresh()
    }, t('featuresPage.askDone')),
    hide: (feature: string, hidden: boolean) => run(`hide:${feature}`, async () => {
      await call(useApi().PUT('/workspace/features/{feature}/team-visibility', { params: path(feature), body: { hidden } }))
      await refresh()
    }, t(hidden ? 'featuresPage.hiddenDone' : 'featuresPage.shownDone')),
  }
}
