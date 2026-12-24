/**
 * Whether this device has a connection, kept in step with the browser (the `online` / `offline` events). The shell
 * shows a notice while it is false (AppBanners). The browser only knows about the device's own link: a reachable
 * network with the API down still reads as online, and the pages' own error states cover that.
 */
export function useOnline(): Readonly<Ref<boolean>> {
  const online = ref(import.meta.client ? navigator.onLine !== false : true)
  if (import.meta.client) {
    const set = () => (online.value = navigator.onLine !== false)
    window.addEventListener('online', set)
    window.addEventListener('offline', set)
    onScopeDispose(() => { window.removeEventListener('online', set); window.removeEventListener('offline', set) })
  }
  return online
}
