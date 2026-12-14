<script setup lang="ts">
import type { components } from '~/types/api'

type User = components['schemas']['AdminUser']
type SecurityEvent = components['schemas']['AdminSecurityEvent']

const { t, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const user = ref<User | null>(null)
const failed = ref(false)
const loading = ref(false)
const toast = useToast()
useHead({ title: () => `${user.value?.name ?? t('nav.users')} · Trik admin` })

async function load() {
  loading.value = true
  failed.value = false
  try {
    user.value = (await adminCall(() => useAdminApi().GET('/admin/users/{user}', { params: { path: { user: String(route.params.id) } } }))).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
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
      toast.success(t(`actions.user.${action}Done`))
    },
  }
}
</script>

<template>
  <UiPage>
    <UiPageHeader :title="user?.name ?? t('nav.users')" back-to="/users" :back-label="t('nav.users')">
      <template v-if="user" #badge>
        <UiBadge v-if="user.staff_role" tone="danger">{{ t('users.staff', { role: t(`roles.${user.staff_role}`) }) }}</UiBadge>
        <UiBadge v-if="user.suspended_at" tone="danger">{{ t('actions.suspended') }}</UiBadge>
      </template>
      <template v-if="user && !isSelf && (session.can('platform.accounts.suspend') || session.can('platform.accounts.manage'))" #actions>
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
      </template>
      <p v-if="user" class="text-caption text-muted"><bdi class="break-all" dir="ltr">{{ user.email }} · <span class="font-mono">{{ user.id }}</span></bdi></p>
    </UiPageHeader>

    <UiCard v-if="failed && !user"><UiErrorState :message="t('states.error.user')" :retrying="loading" @retry="load" /></UiCard>
    <HqDetailSkeleton v-else-if="!user" />

    <div v-else class="flex flex-col gap-4">
      <UiAlert v-if="user.suspended_at" tone="danger">{{ t('actions.suspendedSince', { when: ago(user.suspended_at), reason: user.suspended_reason ?? '' }) }}</UiAlert>

      <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-card border border-line bg-surface p-4"><dt class="text-caption text-muted">{{ t('users.email') }}</dt><dd class="mt-1 font-semibold">{{ user.email_verified_at ? t('users.verifiedAt', { when: ago(user.email_verified_at) }) : t('users.unverified') }}</dd></div>
        <div class="rounded-card border border-line bg-surface p-4"><dt class="text-caption text-muted">{{ t('users.twoFactor') }}</dt><dd class="mt-1 font-semibold">{{ user.two_factor ? t('workspace.on') : t('workspace.off') }}</dd></div>
        <div class="rounded-card border border-line bg-surface p-4"><dt class="text-caption text-muted">{{ t('users.signIn') }}</dt><dd class="mt-1 font-semibold" :class="user.sign_in.locked ? 'text-danger' : ''">{{ user.sign_in.locked ? t('users.locked') : t(`users.failedAttempts.${pluralForm(user.sign_in.failed_attempts, locale)}`, { n: formatNumber(user.sign_in.failed_attempts, locale) }) }}</dd></div>
        <div class="rounded-card border border-line bg-surface p-4"><dt class="text-caption text-muted">{{ t('users.joined') }}</dt><dd class="mt-1 font-semibold">{{ ago(user.created_at) }}</dd></div>
      </dl>

      <div class="grid gap-4 lg:grid-cols-2">
        <UiCard :title="t('nav.workspaces')">
          <p v-if="!user.workspaces.length" class="text-sm text-muted">{{ t('states.empty.userWorkspaces') }}</p>
          <ul v-else class="divide-y divide-line text-sm">
            <li v-for="w in user.workspaces" :key="w.id" class="flex flex-wrap items-center gap-2 py-2.5">
              <NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${w.id}`" class="font-semibold text-indigo hover:underline">{{ w.name }}</NuxtLink>
              <span v-else class="font-semibold">{{ w.name }}</span>
              <UiBadge>{{ w.role }}</UiBadge><UiBadge v-if="w.lab" tone="warning">{{ t('states.lab') }}</UiBadge>
            </li>
          </ul>
          <p v-for="o in user.organizations" :key="o.id" class="mt-2 text-caption text-muted">{{ t('users.organization', { name: o.name, role: o.role }) }}</p>
        </UiCard>
        <UiCard :title="t('users.sessions')">
          <ul class="divide-y divide-line text-sm">
            <li v-for="(s, i) in user.sessions" :key="i" class="flex flex-wrap justify-between gap-x-3 gap-y-0.5 py-2.5"><span>{{ s.device }} <bdi class="font-mono text-xs text-muted" dir="ltr">{{ s.network }}</bdi></span><span class="text-muted">{{ ago(s.last_active_at) }}</span></li>
            <li v-for="(tk, i) in user.tokens" :key="`t${i}`" class="flex flex-wrap justify-between gap-x-3 gap-y-0.5 py-2.5">
              <span>{{ tk.name }} <UiBadge v-if="tk.admin" tone="danger">{{ t('states.adminToken') }}</UiBadge></span>
              <span class="text-muted">
                <template v-if="tk.created_at"><span :title="ago(tk.created_at)">{{ t('users.tokenCreated', { when: at(tk.created_at) }) }}</span> · </template>{{ tk.last_used_at ? t('users.lastUsed', { when: ago(tk.last_used_at) }) : t('users.neverUsed') }}
              </span>
            </li>
            <li v-if="!user.sessions.length && !user.tokens.length" class="py-2 text-muted">{{ t('users.noSessions') }}</li>
          </ul>
          <p class="mt-2 text-caption text-muted">{{ t('users.privacy') }}</p>
        </UiCard>
      </div>

      <UiCard :title="t('users.sec.title')">
        <template v-if="auditLink(null)" #actions>
          <NuxtLink :to="auditLink(null)!" class="text-sm font-semibold text-indigo hover:underline">{{ t('users.sec.allInAudit') }}</NuxtLink>
        </template>
        <dl class="grid gap-3 sm:grid-cols-3">
          <div v-for="c in changes" :key="c.key" class="rounded-control border border-line p-3">
            <dt class="text-caption text-muted">{{ t(`users.sec.${c.key}`) }}</dt>
            <dd class="mt-1 text-sm font-medium">
              <template v-if="c.at">
                <NuxtLink v-if="auditLink(c.action)" :to="auditLink(c.action)!" class="text-indigo hover:underline" :aria-label="t('users.sec.openAudit', { what: t(`users.sec.${c.key}`), when: at(c.at) })">{{ at(c.at) }}</NuxtLink>
                <span v-else>{{ at(c.at) }}</span>
                <span class="block text-xs font-normal text-muted">{{ ago(c.at) }}</span>
              </template>
              <span v-else class="font-normal text-muted">{{ t('users.sec.none') }}</span>
            </dd>
          </div>
        </dl>

        <div v-if="historyMode === 'inline'" class="mt-5" :aria-busy="eventsLoading">
          <h3 class="text-body font-bold">{{ t('users.sec.history') }}</h3>
          <UiErrorState v-if="eventsFailed" compact :message="t('users.sec.failed')" :retrying="eventsLoading" @retry="loadEvents(events.length ? eventsNext ?? undefined : undefined)" />
          <div v-if="eventsLoading && !events.length" class="mt-3 space-y-2"><UiSkeleton class="h-4 w-full" /><UiSkeleton class="h-4 w-2/3" /></div>
          <p v-else-if="eventsLoaded && !events.length" class="mt-2 text-sm text-muted">{{ t('users.sec.noHistory') }}</p>
          <ul v-if="events.length" class="mt-2 divide-y divide-line text-sm">
            <li v-for="e in events" :key="e.id" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 py-2.5">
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
      </UiCard>
      <NotesPanel subject-type="user" :subject-id="user.id" />
    </div>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </UiPage>
</template>
