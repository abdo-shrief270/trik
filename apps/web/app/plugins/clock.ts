/** Times are written on the workspace's own clock (`useWhen()` in the kit). Read when a component asks, not at start-up. */
export default defineNuxtPlugin((nuxtApp) => {
  nuxtApp.vueApp.provide(UI_TIME_ZONE, () => useWorkspaceSettings().timeZone)
})
