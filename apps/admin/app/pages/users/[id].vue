<script setup lang="ts">
import type { components } from '~/types/api'

/** One account (H7): how it signs in, its workspaces, sessions and security changes, and what staff may do about it. */
type SecurityEvent = components['schemas']['AdminSecurityEvent']

const { t, te, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const { when, ago, day, num } = useWhen()
const user = ref<AdminUser | null>(null)
const failed = ref(false)
const loading = ref(false)
useHead({ title: () => `${user.value?.name ?? t('nav.users')} · Trik HQ` })
const desk = useDesk()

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
useLive('users', async () => { user.value = (await adminCall(() => useAdminApi().GET('/admin/users/{user}', { params: { path: { user: String(route.params.id) } } }), false, true)).data }, { gap: 5_000 })
const roleWord = (r: string) => (te(`workspace.roles.${r}`) ? t(`workspace.roles.${r}`) : r)

// Recent security changes (#515): the dates come with the user; the rows behind them are the audit log for those who
// may open it, or this user's own security rows inline (Support: platform.users.audit, not the whole log)
const permissions = computed(() => session.staff.value?.permissions)
const changes = computed(() => (user.value ? securityChanges(user.value) : []))
const mayHistory = computed(() => session.can('platform.users.audit'))
const auditLink = (action: string | null) => (user.value ? securityAuditLink(user.value.id, action, permissions.value) : null)
const { items: events, next: eventsNext, loading: eventsLoading, loadingMore: eventsMore, failed: eventsFailed, load: loadEvents, more: moreEvents, refresh: refreshEvents } = useCursorList<SecurityEvent>((cursor) =>
  adminCall(() => useAdminApi().GET('/admin/users/{user}/audit', { params: { path: { user: String(route.params.id) }, query: { per_page: 10, ...(cursor ? { cursor } : {}) } } })))
onMounted(() => { if (mayHistory.value) loadEvents() })
useLive('users', refreshEvents, { gap: 5_000, when: () => mayHistory.value })
const actionLabel = (action: string) => {
  const key = securityActionKey(action)
  return key ? t(key) : action
}
const checkLabel = (check: string) => {
  const key = checkLabelKey(check)
  return key ? t(key) : check
}
const { dialog, explain, allowed, act } = useUserActions((u) => {
  user.value = u
  if (mayHistory.value) loadEvents() // the action just wrote a security row
})
const actions = computed(() => (user.value ? allowed({ ...user.value, locked: user.value.sign_in.locked }) : []))
const devices = computed(() => [
  ...(user.value?.sessions ?? []).map((s, i) => ({ id: `s${i}`, name: s.device, kind: t('users.session'), admin: false, network: s.network ?? null, created: null as string | null, last: s.last_active_at as string | null })),
  ...(user.value?.tokens ?? []).map((k, i) => ({ id: `t${i}`, name: k.name, kind: t('users.token'), admin: k.admin, network: null, created: k.created_at ?? null, last: k.last_used_at ?? null })),
])
const deviceColumns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('users.device'), primary: true },
  { id: 'network', label: t('wa.network') },
  { id: 'created', label: t('users.created'), class: 'text-muted' },
  { id: 'last', label: t('users.lastUsedCol'), class: 'text-muted' },
])
const workspaceColumns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('workspaces.name'), primary: true },
  { id: 'role', label: t('states.staff.role') },
])
</script>

<template>
  <UiFrame>
    <template #topbar>
      <UiButton icon="arrowStart" :label="t('nav.users')" variant="ghost" size="sm" to="/users" class="max-md:-ms-1.5" />
      <UiAvatar v-if="user" :id="user.id" :name="user.name" class="max-md:hidden" />
      <div class="min-w-0 flex-1">
        <h1 class="flex flex-wrap items-center gap-x-2 gap-y-1 font-display text-h2 font-bold"><bdi class="min-w-0 break-words">{{ user?.name ?? t('nav.users') }}</bdi>
          <template v-if="user"><span v-if="user.staff_role" class="rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold text-white">{{ t('users.staff', { role: t(`roles.${user.staff_role}`) }) }}</span><UiChip v-if="user.suspended_at" tone="bad">{{ t('actions.suspended') }}</UiChip><UiChip v-else-if="user.sign_in.locked" tone="bad">{{ t('users.lockedShort') }}</UiChip></template>
        </h1>
        <p v-if="user" class="truncate text-caption text-muted"><bdi dir="ltr">{{ user.email }}</bdi> · {{ t('workspace.joined', { when: day(user.created_at) }) }}</p>
      </div>
      <template v-for="a in (['revoke-sessions', 'change-email', 'suspend', 'reactivate'] as const).filter((x) => actions.includes(x))" :key="a"><UiButton size="sm" class="max-md:hidden" :variant="a === 'suspend' ? 'danger-quiet' : 'secondary'" @click="act(a, user!)">{{ t(`actions.user.${a}`) }}</UiButton></template>
    </template>

    <UiErrorState v-if="failed && !user" :message="t('states.error.user')" :retrying="loading" @retry="load" />
    <div v-else-if="!user" class="px-gutter py-5"><HqDetailSkeleton /></div>
    <template v-else>
      <HqStrip v-if="user.suspended_at" tone="danger">{{ t('actions.suspendedSince', { when: when(user.suspended_at), reason: user.suspended_reason ?? '' }) }}</HqStrip>
      <HqStrip v-else-if="user.sign_in.locked" tone="danger" icon="lock">
        <strong class="font-semibold">{{ t('users.locked') }}</strong> · {{ t(`users.failedAttempts.${pluralForm(user.sign_in.failed_attempts, locale)}`, { n: num(user.sign_in.failed_attempts) }) }}<template v-if="user.sign_in.locked_until"> · {{ t('users.unlocksAt', { when: when(user.sign_in.locked_until) }) }}</template>
        <template v-if="actions.includes('unlock')" #action><UiButton size="sm" variant="secondary" @click="act('unlock', user)">{{ t('actions.user.unlock') }}</UiButton></template>
      </HqStrip>

      <div class="flex flex-col gap-4 px-gutter py-5">
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
          <UiKpi :label="t('users.email')" :value="user.email_verified_at ? t('users.verified') : t('users.unverified')" :tone="user.email_verified_at ? 'default' : 'warning'" :hint="user.email_verified_at ? when(user.email_verified_at) : undefined" />
          <UiKpi :label="t('users.twoFactor')" :value="user.two_factor ? t('workspace.on') : t('workspace.off')" :tone="user.two_factor ? 'default' : 'warning'" />
          <UiKpi :label="t('users.failedKpi')" :value="user.sign_in.failed_attempts" :tone="user.sign_in.locked ? 'danger' : 'default'" :hint="t('users.thisHour')" />
          <UiKpi :label="t('users.sessions')" :value="devices.length" :hint="user.last_active_at ? t('users.lastUsed', { when: ago(user.last_active_at) }) : undefined" />
        </div>
        <HqCard :title="t('nav.workspaces')" flush>
          <UiEmptyState v-if="!user.workspaces.length" compact :title="t('states.empty.userWorkspaces')" />
          <div v-else class="min-w-0"><HqTable :caption="t('nav.workspaces')" :columns="workspaceColumns" :rows="user.workspaces" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :to="session.can('platform.workspaces.view') ? `/workspaces/${row.id}` : undefined" :title="row.name"><template #lead><UiAvatar :id="row.id" :name="row.name" square size="sm" /></template><template #end><UiChip v-if="row.lab" tone="warn">{{ t('states.lab') }}</UiChip> <UiChip>{{ roleWord(row.role) }}</UiChip></template></HqRow></template>
            <template #cell-name="{ row }"><span class="inline-flex items-center gap-2.5"><UiAvatar :id="row.id" :name="row.name" square size="sm" /><NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${row.id}`" class="relative font-semibold text-indigo hit-44 hover:underline"><bdi>{{ row.name }}</bdi></NuxtLink><bdi v-else class="font-semibold">{{ row.name }}</bdi><UiChip v-if="row.lab" tone="warn">{{ t('states.lab') }}</UiChip></span></template>
            <template #cell-role="{ row }"><UiChip>{{ roleWord(row.role) }}</UiChip></template>
          </HqTable></div>
          <template v-if="user.organizations.length" #footer><span v-for="o in user.organizations" :key="o.id" class="block">{{ t('users.organization', { name: o.name, role: roleWord(o.role) }) }}</span></template>
        </HqCard>
        <HqCard :title="t('users.sessions')" :sub="t('users.privacy')" flush>
          <UiEmptyState v-if="!devices.length" compact icon="devices" :title="t('users.noSessions')" />
          <div v-else class="min-w-0"><HqTable :caption="t('users.sessions')" :columns="deviceColumns" :rows="devices" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :title="row.name" :lines="[[row.kind, row.network], row.created && `${t('users.created')}: ${when(row.created)}`, row.last ? `${t('users.lastUsedCol')}: ${when(row.last)}` : t('users.neverUsed')]"><template #end><UiChip v-if="row.admin" tone="bad">{{ t('states.adminToken') }}</UiChip></template></HqRow></template>
            <template #cell-name="{ row }"><span class="font-semibold"><bdi>{{ row.name }}</bdi></span> <UiChip v-if="row.admin" tone="bad">{{ t('states.adminToken') }}</UiChip><span class="block text-caption font-normal text-muted">{{ row.kind }}</span></template>
            <template #cell-network="{ row }"><bdi class="font-mono text-caption" dir="ltr">{{ row.network ?? '–' }}</bdi></template>
            <template #cell-created="{ row }">{{ row.created ? when(row.created) : '–' }}</template>
            <template #cell-last="{ row }">{{ row.last ? when(row.last) : t('users.neverUsed') }}</template>
          </HqTable></div>
        </HqCard>
        <HqCard :title="t('users.sec.history')">
          <template v-if="auditLink(null)" #end><NuxtLink :to="auditLink(null)!" class="text-caption font-medium text-indigo hover:underline">{{ t('users.sec.allInAudit') }}</NuxtLink></template>
          <p v-if="!mayHistory" class="text-muted">{{ t('users.sec.noPermission') }}</p>
          <UiErrorState v-else-if="eventsFailed" compact :message="t('users.sec.failed')" :retrying="eventsLoading" @retry="loadEvents()" />
          <UiSkeletonRows v-else-if="eventsLoading && !events.length" shape="lines" :rows="3" />
          <p v-else-if="!events.length" class="text-muted">{{ t('users.sec.noHistory') }}</p>
          <template v-else>
            <ul class="divide-y divide-line-soft">
              <li v-for="e in events" :key="e.id" class="py-2.5 first:pt-0 last:pb-0">
                <p class="font-medium">{{ actionLabel(e.action) }}</p>
                <ul v-if="summaryParts(e.data_summary).length" class="text-muted">
                  <li v-for="p in summaryParts(e.data_summary)" :key="p.kind">
                    <template v-if="p.kind === 'change'"><span class="sr-only">{{ t('audit.detail.change', { from: p.from, to: p.to }) }}</span><bdi aria-hidden="true" dir="ltr" class="break-words">{{ p.from }} → {{ p.to }}</bdi></template>
                    <template v-else-if="p.kind === 'checks'">{{ t('audit.detail.checks') }} {{ p.checks.map(checkLabel).join(t('audit.detail.sep')) }}</template>
                    <template v-else>{{ t(`audit.detail.${p.kind}`) }} <bdi dir="ltr" class="break-words">{{ p.value }}</bdi></template>
                  </li>
                </ul>
                <p v-if="e.reason" class="text-muted"><bdi>“{{ e.reason }}”</bdi></p>
                <p class="text-caption text-muted">{{ when(e.at) }} · <HqPerson :name="e.actor" plain /></p>
              </li>
            </ul>
            <UiButton v-if="eventsNext" class="mt-3" size="sm" variant="secondary" :loading="eventsMore" @click="moreEvents">{{ t('audit.more') }}</UiButton>
          </template>
        </HqCard>
        <div v-if="!desk" class="flex flex-col gap-4"><UserSide :user="user" :actions="actions" :changes="changes" :audit-link="auditLink" @act="(a) => act(a, user!)" /></div>
      </div>
    </template>
    <template v-if="desk && user" #aside><div class="flex flex-col gap-3 p-3.5"><UserSide :user="user" :actions="actions" :changes="changes" :audit-link="auditLink" @act="(a) => act(a, user!)" /></div></template>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
