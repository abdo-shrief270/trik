import { onScopeDispose, ref, type Ref } from 'vue'

/**
 * Whether a media query matches, kept in step with the window. For the few places where the viewport changes *which
 * element* renders (UiFrame's panels: a column or a sheet); everything else is `md:` / `desk:` classes.
 * The apps render in the browser only, so the first value is already the real one. Without `matchMedia` (tests,
 * a server render) it answers `fallback`.
 */
export function useMediaQuery(query: string, fallback = true): Readonly<Ref<boolean>> {
  const list = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(query) : null
  const matches = ref(list?.matches ?? fallback)
  if (list) {
    const on = (e: MediaQueryListEvent) => (matches.value = e.matches)
    list.addEventListener('change', on)
    onScopeDispose(() => list.removeEventListener('change', on))
  }
  return matches
}
