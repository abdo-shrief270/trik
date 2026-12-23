export type AuthPanel = 'signUp' | 'twoFactor' | 'invite'

/**
 * What the sign-in layout shows around a page: the words beside the form (`panel`, over the page's own `authPanel`
 * meta), and whether a phone shows the mark in the header instead of above the title (`topLogo`). For a state inside
 * a page (the code step, "check your email"); it goes back to normal when the page is left.
 */
export function useAuthPanel() {
  const state = useState<{ panel: AuthPanel | null; topLogo: boolean }>('auth-panel', () => ({ panel: null, topLogo: false }))
  function show(next: { panel?: AuthPanel | null; topLogo?: boolean }) {
    state.value = { panel: next.panel ?? null, topLogo: next.topLogo ?? false }
  }
  return { state: readonly(state), show }
}
