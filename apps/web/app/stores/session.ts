import { defineStore } from 'pinia'
import type { components } from '~/types/api'
import type { ApiProblem } from '~/utils/problem'

type User = components['schemas']['User']
type Workspace = components['schemas']['WorkspaceWithBadges']
type Organization = components['schemas']['OrganizationWithBadges']

const WORKSPACE_KEY = 'trik.workspace'

/** Who is signed in, their workspaces (with badges) and the one they're working in. Loaded from /auth/me. */
export const useSessionStore = defineStore('session', {
  state: () => ({
    user: null as User | null,
    workspaces: [] as Workspace[],
    organizations: [] as Organization[],
    workspaceId: null as string | null,
    loaded: false,
    /** Trik suspended the current workspace (#423): the API answers 423 `workspace-suspended`. */
    suspended: false,
    /** /auth/me failed with something other than 401 (see load): who is signed in is unknown. */
    unavailable: null as ApiProblem | null,
    /** A language change is on its way to the account: a poll must not put the old one back meanwhile. */
    savingLocale: false,
    /** The last language change did not reach the account: the page keeps what was picked until a save works. */
    localeUnsaved: false,
  }),

  getters: {
    workspace: (s): Workspace | null => s.workspaces.find((w) => w.id === s.workspaceId) ?? null,
    /** Unread across every workspace except the current one (the switcher's dot). */
    unreadElsewhere: (s): number => s.workspaces.filter((w) => w.id !== s.workspaceId).reduce((n, w) => n + (w.badges?.unread ?? 0), 0),
  },

  actions: {
    /**
     * Only a 401 means "signed out". Anything else (rate limited, no network, the API down) is retried briefly, then
     * left in `unavailable` and thrown: app.vue shows a "can't reach Trik" panel instead of the sign-in page. Nothing is on
     * the screen while this waits, so a server that asks for more than 2 seconds gets the panel at once: it counts down
     * and comes back by itself when the server said.
     */
    async load(): Promise<void> {
      try {
        const me = await withRetry(() => call(useApi().GET('/auth/me'), { quiet401: true }), undefined, undefined, 2000)
        this.user = me.user ?? null
        if (import.meta.client && this.user?.id) clearTabDrafts(sessionStorage, this.user.id)
        this.workspaces = me.workspaces ?? []
        this.organizations = me.organizations ?? []
        this.unavailable = null
        this.pickWorkspace()
        await this.followLocale()
      } catch (e) {
        if (!(e instanceof ApiError) || e.status !== 401) {
          this.unavailable = e instanceof ApiError ? e.problem : toProblem(0, null)
          throw e
        }
        this.reset()
        this.unavailable = null
      } finally {
        this.loaded = true
      }
    },

    /**
     * The password step. With two-step sign-in on, nothing is signed in yet: returns the challenge to finish with a
     * code (completeTwoFactor).
     */
    async signIn(email: string, password: string): Promise<{ challenge: string } | null> {
      const res = await call(useApi().POST('/auth/login', { body: { email, password } }), { quiet401: true })
      if ('challenge' in res && res.challenge) return { challenge: res.challenge }
      await this.load()
      return null
    },

    /** The code step: a code from the authenticator app, or a recovery code. */
    async completeTwoFactor(challenge: string, code: string): Promise<void> {
      await call(useApi().POST('/auth/two-factor/challenge', { body: { challenge, code } }), { quiet401: true })
      await this.load()
    },

    /** With `invitation` (a team invitation link's token) the account joins that workspace instead of creating one. */
    async signUp(body: { name: string; email: string; password: string; password_confirmation: string; workspace_name?: string; invitation?: string; locale?: 'ar' | 'en'; 'cf-turnstile-response'?: string }): Promise<void> {
      const res = await call(useApi().POST('/auth/register', { body }), { quiet401: true })
      if (res.workspace?.id) this.selectWorkspace(res.workspace.id)
      await this.load()
    },

    /**
     * The app's language follows the account (#89, see resolveLocale): every device shows `user.locale`, unless the
     * person has just picked a language on a signed-out page, which is saved to the account instead.
     */
    async followLocale(): Promise<void> {
      if (!this.user || !shouldFollowAccountLocale({ saving: this.savingLocale, unsaved: this.localeUnsaved })) return
      try {
        const i18n = useNuxtApp().$i18n as { locale: { value: string }; setLocale: (code: 'ar' | 'en') => Promise<void> }
        const { show, save } = resolveLocale({ account: this.user.locale, ui: i18n.locale.value, picked: takePickedLocale() })
        if (show !== i18n.locale.value) await i18n.setLocale(show)
        if (save) await this.saveLocale(save)
      } catch {
        // The language is a comfort, never a reason to fail the session: the page keeps the one it shows.
      }
    },

    /** Saves the language to the account: the emails Trik sends this person, and the app on their other devices. */
    async saveLocale(code: 'ar' | 'en'): Promise<void> {
      if (!this.user) return
      this.savingLocale = true
      try {
        const res = await call(useApi().PATCH('/auth/me', { body: { locale: code } }))
        if (this.user) this.user.locale = res.user?.locale ?? code
        this.localeUnsaved = false
      } catch (e) {
        this.localeUnsaved = true
        throw e
      } finally {
        this.savingLocale = false
      }
    },

    async signOut(): Promise<void> {
      try {
        await call(useApi().POST('/auth/logout'), { quiet401: true })
      } finally {
        if (import.meta.client) clearTabDrafts(sessionStorage)
        this.reset()
        await navigateTo('/sign-in')
      }
    },

    async resendVerification(): Promise<void> {
      await call(useApi().POST('/auth/email/verification-notification'))
    },

    /** A live `badges.updated` (useRealtime): the counters for one workspace, without reloading /auth/me. */
    setBadges(workspaceId: string, badges: { unread: number; assigned_to_me: number }): void {
      const w = this.workspaces.find((x) => x.id === workspaceId)
      if (w) w.badges = { ...w.badges, ...badges }
    },

    /** The workspace changed (its name, suspended or active again): the live area `workspace`. */
    async recheck(): Promise<void> {
      const id = this.workspaceId
      if (!id) return
      const was = this.suspended
      const { response } = await useApi().GET('/workspace/permissions', { params: inWorkspace() }) // a 423 sets `suspended` (useApi)
      if (this.workspaceId !== id) return
      if (was && response.ok) {
        this.suspended = false
        void refreshNuxtData()
      }
      await this.load()
    },

    selectWorkspace(id: string): void {
      this.suspended = false // learnt again from the next response
      this.workspaceId = id
      localStorage.setItem(WORKSPACE_KEY, id)
    },

    /** The remembered workspace if it's still one of theirs, else the first. */
    pickWorkspace(): void {
      const remembered = this.workspaceId ?? localStorage.getItem(WORKSPACE_KEY)
      const id = this.workspaces.some((w) => w.id === remembered) ? remembered : (this.workspaces[0]?.id ?? null)
      if (id) this.selectWorkspace(id)
      else this.workspaceId = null
    },

    reset(): void {
      this.user = null
      this.workspaces = []
      this.organizations = []
      this.workspaceId = null
      this.localeUnsaved = false
      if (import.meta.client) clearCachedFeatures(sessionStorage)
    },
  },
})
