/**
 * Whether the viewport is at least as wide as a Tailwind breakpoint, kept in step with the window. For the few
 * places where a phone and a desktop need different *elements* (a filter column or a sheet, which heading is the
 * page's `h1`), not just different classes: prefer `md:` / `lg:` classes whenever they can do the job.
 *
 * The app renders in the browser only, so the first value is already the real one.
 */
const MIN = { md: '48rem', lg: '64rem', xl: '80rem', '2xl': '96rem' } as const
export type Breakpoint = keyof typeof MIN

export function useBreakpoint(name: Breakpoint): Readonly<Ref<boolean>> {
  const query = import.meta.client && typeof window.matchMedia === 'function' ? window.matchMedia(`(min-width: ${MIN[name]})`) : null
  const matches = ref(query?.matches ?? true)
  if (query) {
    const on = (e: MediaQueryListEvent) => (matches.value = e.matches)
    query.addEventListener('change', on)
    onScopeDispose(() => query.removeEventListener('change', on))
  }
  return matches
}
