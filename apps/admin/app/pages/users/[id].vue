<script setup lang="ts">
import type { components } from '~/types/api'

type User = components['schemas']['AdminUser']
type SecurityEvent = components['schemas']['AdminSecurityEvent']

const { t, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const user = ref<User | null>(null)
const failed = ref(false)
useHead({ title: () => `${user.value?.name ?? t('nav.users')} · Trik admin` })

onMounted(async () => {
  try {
    user.value = (await adminCall(() => useAdminApi().GET('/admin/users/{user}', { params: { path: { user: String(route.params.id) } } }))).data
  } catch {
    failed.value = true
  }
})
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const at = (iso?: string | null) => dateTime(iso, locale.value)

// Recent security changes (#515): the dates come with the user; the rows behind them are the audit log for those who
// may open it, or this user's own security rows inline (Support: platform.users.audit, not the whole log)
const permissions = computed(() => session.staff.value?.permissions)
const changes = computed(() => (user.value ? securityChanges(user.value) : []))
const historyMode = computed(() => securityHistoryMode(permissions.value))
const auditLink = (action: string | null) => (user.value ? securityAuditLink(user.value.id, action, permissions.value) : null)
const events = ref<SecurityEvent[]>([])
const eventsNext = ref<string | null>(null)
const eventsLoading = ref(false)
const eventsFailed = ref(false)
const eventsLoaded = ref(false)

let eventsRun = 0
async function loadEvents(cursor?: string) {
  if (historyMode.value !== 'inline') return
  const mine = ++eventsRun
  eventsLoading.value = true
  eventsFailed.value = false
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/users/{user}/audit', {
      params: { path: { user: String(route.params.id) }, query: { per_page: 10, ...(cursor ? { cursor } : {}) } },
    }))
    if (mine !== eventsRun) return // a newer load answered first
    events.value = cursor ? [...events.value, ...res.data] : res.data
    eventsNext.value = res.meta?.next_cursor ?? null
    eventsLoaded.value = true
  } catch {
    if (mine !== eventsRun) return
    eventsFailed.value = true
  } finally {
    if (mine === eventsRun) eventsLoading.value = false
  }
}
onMounted(() => loadEvents())
const actionLabel = (action: string) => {
  const key = securityActionKey(action)
  return key ? t(key) : action
}
const checkLabel = (check: string) => {
  const key = checkLabelKey(check)
  return key ? t(key) : check
}
type Dialog = { title: string; description: string; danger?: boolean; fields?: { confirmText?: string; email?: boolean; identityChecks?: boolean }; run: (input: { reason: string; email?: string; identity_checks?: { email_code: boolean; whatsapp_code: boolean } }) => Promise<void> }
const dialog = ref<Dialog | null>(null)
const api = useAdminApi()
const notice = ref<string | null>(null)
type Action = 'suspend' | 'reactivate' | 'revoke-sessions' | 'resend-verification' | 'reset-two-factor' | 'change-email'
const isSelf = computed(() => user.value?.id === session.staff.value?.id)

function act(action: Action) {
  const u = user.value!
  dialog.value = {
    title: t(`actions.user.${action}`),
    description: t(`actions.user.${action}Hint`, { email: u.email }),
    danger: ['suspend', 'reset-two-factor', 'change-email'].includes(action),
    fields: action === 'suspend' ? { confirmText: u.email } : action === 'change-email' ? { email: true } : action === 'reset-two-factor' ? { identityChecks: true } : undefined,
    run: async (input) => {
      const args = { params: { path: { user: u.id } }, body: input }
      const res = await adminCall(() => {
        switch (action) {
          case 'suspend': return api.POST('/admin/users/{user}/suspend', args)
          case 'reactivate': return api.POST('/admin/users/{user}/reactivate', args)
          case 'revoke-sessions': return api.POST('/admin/users/{user}/revoke-sessions', args)
          case 'resend-verification': return api.POST('/admin/users/{user}/resend-verification', args)
          case 'reset-two-factor': return api.POST('/admin/users/{user}/reset-two-factor', { ...args, body: { reason: input.reason, identity_checks: input.identity_checks! } })
          default: return api.POST('/admin/users/{user}/change-email', { ...args, body: { reason: input.reason, email: input.email! } })
        }
      }).catch((e: unknown) => {
        // the dialog shows the problem's detail: ours, in the staff member's language, for the ones we know
        const key = userActionProblemKey(e)
        throw key && e instanceof ApiError ? new ApiError({ ...e.problem, detail: t(key, { n: RESEND_PER_HOUR }), errors: undefined }) : e
      })
      user.value = res.data
      loadEvents() // the action just wrote a security row
      notice.value = t(`actions.user.${action}Done`)
    },
  }
}
</script>

<template>
  <div class="mx-auto max-w-5xl px-4 py-10 sm:px-8">
    <NuxtLink to="/users" class="text-sm text-indigo-strong hover:underline">← {{ t('nav.users') }}</NuxtLink>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <UiSpinner v-if="!user && !failed" class="mt-8" />

    <template v-if="user">
      <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="font-display text-3xl font-bold">{{ user.name }}</h1>
        <UiBadge v-if="user.staff_role" tone="danger">{{ t('users.staff', { role: t(`roles.${user.staff_role}`) }) }}</UiBadge>
        <UiBadge v-if="user.suspended_at" tone="danger">{{ t('actions.suspended') }}</UiBadge>
      </div>
      <p v-if="user.suspended_at" role="status" class="mt-3 rounded-xl bg-danger-bg px-4 py-2 text-sm text-danger">{{ t('actions.suspendedSince', { when: ago(user.suspended_at), reason: user.suspended_reason ?? '' }) }}</p>
      <div v-if="!isSelf && (session.can('platform.accounts.suspend') || session.can('platform.accounts.manage'))" class="mt-4 flex flex-wrap gap-2">
        <template v-if="session.can('platform.accounts.manage')">
          <UiButton size="sm" variant="secondary" @click="act('revoke-sessions')">{{ t('actions.user.revoke-sessions') }}</UiButton>
          <UiButton v-if="!user.email_verified_at" size="sm" variant="secondary" @click="act('resend-verification')">{{ t('actions.user.resend-verification') }}</UiButton>
          <UiButton v-if="user.two_factor" size="sm" variant="secondary" @click="act('reset-two-factor')">{{ t('actions.user.reset-two-factor') }}</UiButton>
          <UiButton size="sm" variant="secondary" @click="act('change-email')">{{ t('actions.user.change-email') }}</UiButton>
        </template>
        <template v-if="session.can('platform.accounts.suspend')">
          <UiButton v-if="!user.suspended_at" size="sm" variant="danger" @click="act('suspend')">{{ t('actions.user.suspend') }}</UiButton>
          <UiButton v-else size="sm" variant="secondary" @click="act('reactivate')">{{ t('actions.user.reactivate') }}</UiButton>
        </template>
      </div>
      <p v-if="notice" role="status" class="mt-2 text-sm text-success">{{ notice }}</p>
      <p class="mt-1 text-sm text-muted" dir="ltr">{{ user.email }} · {{ user.id }}</p>

      <dl class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.email') }}</dt><dd class="mt-1 font-medium">{{ user.email_verified_at ? t('users.verifiedAt', { when: ago(user.email_verified_at) }) : t('users.unverified') }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.twoFactor') }}</dt><dd class="mt-1 font-medium">{{ user.two_factor ? t('workspace.on') : t('workspace.off') }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.signIn') }}</dt><dd class="mt-1 font-medium" :class="user.sign_in.locked ? 'text-danger' : ''">{{ user.sign_in.locked ? t('users.locked') : t('users.failedAttempts', { n: user.sign_in.failed_attempts }) }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.joined') }}</dt><dd class="mt-1 font-medium">{{ ago(user.created_at) }}</dd></div>
      </dl>

      <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('nav.workspaces') }}</h2>
          <ul class="mt-3 divide-y divide-line text-sm">
            <li v-for="w in user.workspaces" :key="w.id" class="flex items-center gap-2 py-2">
              <NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${w.id}`" class="font-medium text-indigo-strong hover:underline">{{ w.name }}</NuxtLink>
              <span v-else>{{ w.name }}</span>
              <UiBadge>{{ w.role }}</UiBadge><UiBadge v-if="w.lab" tone="warning">LAB</UiBadge>
            </li>
          </ul>
          <p v-for="o in user.organizations" :key="o.id" class="mt-2 text-xs text-muted">{{ t('users.organization', { name: o.name, role: o.role }) }}</p>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('users.sessions') }}</h2>
          <ul class="mt-3 divide-y divide-line text-sm">
            <li v-for="(s, i) in user.sessions" :key="i" class="flex justify-between py-2"><span>{{ s.device }} <span class="font-mono text-xs text-muted" dir="ltr">{{ s.network }}</span></span><span class="text-muted">{{ ago(s.last_active_at) }}</span></li>
            <li v-for="(tk, i) in user.tokens" :key="`t${i}`" class="flex flex-wrap justify-between gap-x-3 py-2">
              <span>{{ tk.name }} <UiBadge v-if="tk.admin" tone="danger">admin</UiBadge></span>
              <span class="text-muted">
                <template v-if="tk.created_at"><span :title="ago(tk.created_at)">{{ t('users.tokenCreated', { when: at(tk.created_at) }) }}</span> · </template>{{ tk.last_used_at ? t('users.lastUsed', { when: ago(tk.last_used_at) }) : t('users.neverUsed') }}
              </span>
            </li>
            <li v-if="!user.sessions.length && !user.tokens.length" class="py-2 text-muted">{{ t('users.noSessions') }}</li>
          </ul>
          <p class="mt-2 text-xs text-muted">{{ t('users.privacy') }}</p>
        </section>
      </div>

      <section class="mt-4 rounded-2xl border border-line bg-white p-5" aria-labelledby="security-changes">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
          <h2 id="security-changes" class="font-display text-lg font-bold">{{ t('users.sec.title') }}</h2>
          <NuxtLink v-if="auditLink(null)" :to="auditLink(null)!" class="text-sm text-indigo-strong hover:underline">{{ t('users.sec.allInAudit') }}</NuxtLink>
        </div>
        <dl class="mt-3 grid gap-3 sm:grid-cols-3">
          <div v-for="c in changes" :key="c.key" class="rounded-xl border border-line p-3">
            <dt class="text-xs text-muted">{{ t(`users.sec.${c.key}`) }}</dt>
            <dd class="mt-1 text-sm font-medium">
              <template v-if="c.at">
                <NuxtLink v-if="auditLink(c.action)" :to="auditLink(c.action)!" class="text-indigo-strong hover:underline" :aria-label="t('users.sec.openAudit', { what: t(`users.sec.${c.key}`), when: at(c.at) })">{{ at(c.at) }}</NuxtLink>
                <span v-else>{{ at(c.at) }}</span>
                <span class="block text-xs font-normal text-muted">{{ ago(c.at) }}</span>
              </template>
              <span v-else class="font-normal text-muted">{{ t('users.sec.none') }}</span>
            </dd>
          </div>
        </dl>

        <div v-if="historyMode === 'inline'" class="mt-4" :aria-busy="eventsLoading">
          <h3 class="text-sm font-semibold">{{ t('users.sec.history') }}</h3>
          <p v-if="eventsFailed" role="alert" class="mt-2 text-sm text-danger">
            {{ t('users.sec.failed') }}
            <button type="button" class="font-medium underline" @click="loadEvents(events.length ? eventsNext ?? undefined : undefined)">{{ t('users.sec.retry') }}</button>
          </p>
          <UiSpinner v-if="eventsLoading && !events.length" class="mt-3" />
          <p v-else-if="eventsLoaded && !events.length" class="mt-2 text-sm text-muted">{{ t('users.sec.noHistory') }}</p>
          <ul v-if="events.length" class="mt-2 divide-y divide-line text-sm">
            <li v-for="e in events" :key="e.id" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 py-2">
              <div class="min-w-0">
                <p class="font-medium">{{ actionLabel(e.action) }}</p>
                <ul v-if="summaryParts(e.data_summary).length" class="text-muted">
                  <li v-for="p in summaryParts(e.data_summary)" :key="p.kind">
                    <template v-if="p.kind === 'change'">
                      <span class="sr-only">{{ t('audit.detail.change', { from: p.from, to: p.to }) }}</span>
                      <bdi aria-hidden="true" dir="ltr" class="break-words">{{ p.from }} → {{ p.to }}</bdi>
                    </template>
                    <template v-else-if="p.kind === 'checks'">{{ t('audit.detail.checks') }} {{ p.checks.map(checkLabel).join(t('audit.detail.sep')) }}</template>
                    <template v-else>{{ t(`audit.detail.${p.kind}`) }} <bdi dir="ltr" class="break-words">{{ p.value }}</bdi></template>
                  </li>
                </ul>
                <p v-if="e.reason" class="text-muted" dir="auto">“{{ e.reason }}”</p>
              </div>
              <p class="text-xs text-muted">{{ e.actor === 'system' ? t('users.sec.system') : '' }}<bdi v-if="e.actor !== 'system'" dir="ltr">{{ e.actor }}</bdi> · {{ at(e.at) }}</p>
            </li>
          </ul>
          <div v-if="eventsNext" class="mt-3 flex justify-center">
            <UiButton size="sm" variant="secondary" :loading="eventsLoading" @click="loadEvents(eventsNext)">{{ t('audit.more') }}</UiButton>
          </div>
        </div>
      </section>
      <div class="mt-4"><NotesPanel subject-type="user" :subject-id="user.id" /></div>
    </template>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
