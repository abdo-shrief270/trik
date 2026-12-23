/**
 * The buttons of the features page (S30), where every row has its own: be told when a coming one is ready, ask the owner
 * for one in a bigger plan, and hide one from the team. `busy` is the row at work. A page about one feature uses
 * `useFeatureRequests(feature)`.
 */
export function useFeatureList() {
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
