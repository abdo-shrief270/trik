import { ref } from 'vue'

/** A group of a side panel, folded or open: kept by its title for this tab (UiSideGroup, UiFilterGroup). `on` false: always open. */
export function useFolded(title: () => string, on: boolean) {
  const key = () => `trik.side.${title()}`
  function stored(): boolean {
    try { return typeof window !== 'undefined' && sessionStorage.getItem(key()) === 'closed' } catch { return false }
  }
  const folded = ref(on && stored())
  function toggle() {
    folded.value = !folded.value
    try { sessionStorage.setItem(key(), folded.value ? 'closed' : 'open') } catch { /* not remembered */ }
  }
  return { folded, toggle }
}
