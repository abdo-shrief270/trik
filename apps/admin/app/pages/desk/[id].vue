<script setup lang="ts">
import type { components } from '~/types/api'

/** A ticket (D1, D2): the conversation and internal notes, triage, and the seller panel (account metadata only). */
type Detail = components['schemas']['DeskTicketDetail']

const { t, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const api = useAdminApi()
const id = computed(() => String(route.params.id))
const ticket = ref<Detail | null>(null)
const agents = ref<{ id: string; name: string | null }[]>([])
const failed = ref(false)
const loading = ref(false)
/** a background refresh failed: the ticket on screen stays, with a quiet note (a poll, so never a live region) */
const stale = ref(false)
const body = ref('')
const mode = ref('reply')
const internal = computed(() => mode.value === 'note')
const busy = ref(false)
const error = ref<string | null>(null)
useHead({ title: () => `${ticket.value ? `#${ticket.value.number}` : t('nav.desk')} · Trik admin` })

async function load(background = false) {
  if (!background) loading.value = true
  try {
    ticket.value = (await adminCall(() => api.GET('/admin/desk/tickets/{ticket}', { params: { path: { ticket: id.value } } }))).data
    failed.value = false
    stale.value = false
  } catch {
    if (ticket.value) stale.value = true
    else failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(async () => {
  await load()
  if (!session.can('platform.desk.assign')) return
  try {
    agents.value = (await adminCall(() => api.GET('/admin/desk/agents'))).data
  } catch {
    // the assignee list stays empty: the ticket itself is readable
  }
})
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && !body.value && load(true), 30_000)))
onBeforeUnmount(() => clearInterval(timer))

const problem = (e: unknown) => (e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic'))
async function post() {
  if (!body.value.trim()) return
  busy.value = true
  error.value = null
  try {
    ticket.value = (await adminCall(() => api.POST('/admin/desk/tickets/{ticket}/messages', { params: { path: { ticket: id.value } }, body: { body: body.value.trim(), internal: internal.value } }))).data
    body.value = ''
  } catch (e) {
    error.value = problem(e)
  } finally {
    busy.value = false
  }
}
async function update(change: { status?: Detail['status']; priority?: Detail['priority']; reason?: string | null; assignee_id?: string | null }) {
  error.value = null
  try {
    ticket.value = (await adminCall(() => api.PATCH('/admin/desk/tickets/{ticket}', { params: { path: { ticket: id.value } }, body: change }))).data
  } catch (e) {
    error.value = problem(e)
  }
}
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const me = computed(() => session.staff.value?.id)
const reasonInput = ref('')
watch(ticket, (v) => (reasonInput.value = v?.reason ?? ''), { immediate: true })
const eventLine = (e: Detail['events'][number]) => {
  const d = e.data as { field?: string; from?: unknown; to?: unknown }
  if (e.kind === 'assignment') return t('desk.event.assignment', { by: e.author ?? '' })
  return t('desk.event.change', { by: e.author ?? '', field: d.field ?? e.kind, to: String(d.to ?? '–') })
}
const statusTone = { new: 'indigo', open: 'info', waiting: 'warning', solved: 'success', closed: 'neutral' } as const
const statuses = computed(() => (['new', 'open', 'waiting', 'solved', 'closed'] as const).map((s) => ({ value: s, label: t(`desk.statuses.${s}`) })))
const priorities = computed(() => (['low', 'normal', 'high', 'urgent'] as const).map((p) => ({ value: p, label: t(`desk.priorities.${p}`) })))
const assignees = computed(() => [{ value: '', label: t('desk.nobody') }, ...agents.value.map((a) => ({ value: a.id, label: a.name ?? a.id }))])
const modes = computed(() => [{ value: 'reply', label: t('desk.reply') }, { value: 'note', label: t('desk.note') }])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="ticket ? `#${ticket.number} · ${ticket.subject}` : t('nav.desk')" back-to="/desk" :back-label="t('nav.desk')" :subtitle="ticket ? `${t(`desk.channels.${ticket.channel}`)} · ${ago(ticket.created_at)}` : undefined">
      <template v-if="ticket" #badge><UiBadge :tone="statusTone[ticket.status]">{{ t(`desk.statuses.${ticket.status}`) }}</UiBadge></template>
    </UiPageHeader>

    <UiCard v-if="failed && !ticket"><UiErrorState :message="t('states.error.ticket')" :retrying="loading" @retry="load()" /></UiCard>
    <HqDetailSkeleton v-else-if="!ticket" />

    <div v-else class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
      <div class="min-w-0">
        <UiAlert v-if="stale" tone="warning" class="mb-4">
          {{ t('states.stale') }}
          <template #action><UiButton size="sm" variant="secondary" @click="load()">{{ t('ui.error.retry') }}</UiButton></template>
        </UiAlert>
        <h2 class="sr-only">{{ t('states.desk.conversation') }}</h2>
        <ol class="flex flex-col gap-3">
          <li v-for="e in ticket.events" :key="e.id">
            <div
              v-if="e.kind === 'message' || e.kind === 'note'" class="rounded-card px-4 py-3"
              :class="e.kind === 'note' ? 'border border-warning/30 bg-warning-bg' : e.author_type === 'seller' ? 'me-6 border border-line bg-surface sm:me-12' : 'ms-6 bg-indigo-soft sm:ms-12'"
            >
              <p class="text-caption font-semibold text-muted">
                <template v-if="e.kind === 'note'">{{ t('desk.internal') }} · </template>{{ e.author ?? '–' }} · {{ ago(e.at) }}
              </p>
              <p class="mt-1 text-body break-words whitespace-pre-line" dir="auto">{{ e.body }}</p>
            </div>
            <p v-else class="text-center text-caption text-muted">{{ eventLine(e) }} · {{ ago(e.at) }}</p>
          </li>
        </ol>

        <form v-if="session.can('platform.desk.reply')" class="mt-5 rounded-card border p-4" :class="internal ? 'border-warning/40 bg-warning-bg/40' : 'border-line bg-surface'" @submit.prevent="post">
          <UiSegmented v-model="mode" :label="t('states.desk.replyKind')" :options="modes" size="sm" />
          <div class="mt-3">
            <UiTextarea
              v-model="body" :label="internal ? t('desk.note') : t('desk.reply')" hide-label :rows="4" :maxlength="5000" dir="auto"
              :placeholder="internal ? t('desk.notePlaceholder') : t('desk.replyPlaceholder')" :hint="internal ? t('desk.noteHint') : t('desk.replyHint')"
            />
          </div>
          <UiAlert v-if="error" class="mt-2" tone="danger" live="assertive">{{ error }}</UiAlert>
          <div class="mt-3 flex justify-end">
            <UiButton type="submit" :loading="busy" :disabled="!body.trim()" :variant="internal ? 'secondary' : 'primary'">{{ internal ? t('desk.addNote') : t('desk.send') }}</UiButton>
          </div>
        </form>
      </div>

      <aside class="flex min-w-0 flex-col gap-4" :aria-label="t('states.desk.side')">
        <UiCard :title="t('desk.triage')">
          <div v-if="session.can('platform.desk.reply')" class="grid gap-3">
            <UiSelect :model-value="ticket.status" :label="t('desk.status')" :options="statuses" @update:model-value="(v) => update({ status: v as Detail['status'] })" />
            <UiSelect :model-value="ticket.priority" :label="t('desk.priority')" :options="priorities" @update:model-value="(v) => update({ priority: v as Detail['priority'] })" />
            <form class="flex items-end gap-2" @submit.prevent="update({ reason: reasonInput.trim() || null })">
              <div class="min-w-0 flex-1"><UiInput v-model="reasonInput" :label="t('desk.reason')" :hint="t('desk.reasonHint')" dir="ltr" /></div>
            </form>
            <UiButton size="sm" variant="secondary" :disabled="(reasonInput.trim() || null) === (ticket.reason ?? null)" @click="update({ reason: reasonInput.trim() || null })">{{ t('states.desk.saveReason') }}</UiButton>
            <UiSelect v-if="session.can('platform.desk.assign')" :model-value="ticket.assignee?.id ?? ''" :label="t('desk.assignee')" :options="assignees" @update:model-value="(v) => update({ assignee_id: v || null })" />
            <UiButton v-else-if="ticket.assignee?.id !== me" size="sm" variant="secondary" @click="update({ assignee_id: me ?? null })">{{ t('desk.take') }}</UiButton>
          </div>
          <dl v-else class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-sm">
            <dt class="text-muted">{{ t('desk.priority') }}</dt><dd>{{ t(`desk.priorities.${ticket.priority}`) }}</dd>
            <dt class="text-muted">{{ t('desk.assignee') }}</dt><dd>{{ ticket.assignee?.name ?? t('desk.nobody') }}</dd>
          </dl>
        </UiCard>

        <UiCard :title="t('desk.sellerPanel')">
          <div class="text-sm">
            <template v-if="ticket.seller.user">
              <p class="font-semibold">{{ ticket.seller.user.name }}</p>
              <p class="text-muted"><bdi class="break-all" dir="ltr">{{ ticket.seller.user.email }}</bdi></p>
              <div class="mt-2 flex flex-wrap gap-1">
                <UiBadge :tone="ticket.seller.user.email_verified ? 'success' : 'warning'">{{ ticket.seller.user.email_verified ? t('users.verified') : t('users.unverified') }}</UiBadge>
                <UiBadge :tone="ticket.seller.user.two_factor ? 'success' : 'neutral'">{{ ticket.seller.user.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiBadge>
                <UiBadge v-if="ticket.seller.user.suspended" tone="danger">{{ t('actions.suspended') }}</UiBadge>
              </div>
              <NuxtLink v-if="session.can('platform.users.view')" :to="`/users/${ticket.seller.user.id}`" class="relative mt-2 inline-block font-semibold text-indigo hit-44 hover:underline">{{ t('desk.openUser') }}</NuxtLink>
            </template>
            <template v-if="ticket.seller.workspace">
              <hr class="my-3 border-line">
              <p class="font-semibold">{{ ticket.seller.workspace.name }} <span class="font-normal text-muted">· {{ ticket.seller.workspace.role }}</span></p>
              <div class="mt-1 flex flex-wrap gap-1">
                <UiBadge v-if="ticket.seller.workspace.lab" tone="warning">{{ t('states.lab') }}</UiBadge>
                <UiBadge v-if="ticket.seller.workspace.suspended" tone="danger">{{ t('actions.suspended') }}</UiBadge>
                <UiBadge :tone="ticket.seller.workspace.support_access ? 'warning' : 'neutral'">{{ ticket.seller.workspace.support_access ? t(`access.modes.${ticket.seller.workspace.support_access.mode}`) : t('access.none') }}</UiBadge>
              </div>
              <NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${ticket.seller.workspace.id}`" class="relative mt-2 inline-block font-semibold text-indigo hit-44 hover:underline">{{ t('desk.openWorkspace') }}</NuxtLink>
            </template>
            <p class="mt-3 text-caption text-muted">{{ t('desk.ticketsCount', { n: formatNumber(ticket.seller.tickets, locale) }) }}</p>
          </div>
        </UiCard>

        <UiCard v-if="Object.keys(ticket.context).length" :title="t('desk.context')">
          <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-xs">
            <template v-for="(v, k) in ticket.context" :key="k"><dt class="text-muted">{{ k }}</dt><dd class="font-mono break-all" dir="ltr">{{ v }}</dd></template>
          </dl>
        </UiCard>
      </aside>
    </div>
  </UiPage>
</template>
