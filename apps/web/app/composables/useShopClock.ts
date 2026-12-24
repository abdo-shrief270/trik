/**
 * Every time on the seller's screens is the shop's (Settings › Workspace), also for someone who works from another
 * country: the layouts of the signed-in app set it here, once, and a formatter that is given no zone uses it. Pages
 * without a shop (a shopper's page, the chat widget, sign-in) stay on the device's own clock.
 */
export function useShopClock() {
  const session = useSessionStore()
  const { timeZone } = useWorkspaceSettings()
  onScopeDispose(setClock(() => (session.workspaceId ? timeZone.value : undefined)))
}
