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
const body = ref('')
const internal = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)
useHead({ title: () => `${ticket.value ? `#${ticket.value.number}` : t('nav.desk')} · Trik admin` })

async function load() {
  try {
    ticket.value = (await adminCall(() => api.GET('/admin/desk/tickets/{ticket}', { params: { path: { ticket: id.value } } }))).data
  } catch {
    failed.value = true
  }
}
onMounted(async () => {
  await load()
  if (session.can('platform.desk.assign')) agents.value = (await adminCall(() => api.GET('/admin/desk/agents'))).data
})
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && !body.value && load(), 30_000)))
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
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <NuxtLink to="/desk" class="text-sm text-indigo-strong hover:underline">← {{ t('nav.desk') }}</NuxtLink>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <UiSpinner v-if="!ticket && !failed" class="mt-8" />

    <div v-if="ticket" class="mt-3 grid gap-6 lg:grid-cols-[1fr_320px]">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="font-display text-2xl font-bold" dir="auto">#{{ ticket.number }} · {{ ticket.subject }}</h1>
          <UiBadge>{{ t(`desk.statuses.${ticket.status}`) }}</UiBadge>
        </div>
        <p class="mt-1 text-sm text-muted">{{ t(`desk.channels.${ticket.channel}`) }} · {{ ago(ticket.created_at) }}</p>

        <ol class="mt-5 flex flex-col gap-3">
          <li v-for="e in ticket.events" :key="e.id">
            <div
v-if="e.kind === 'message' || e.kind === 'note'" class="rounded-2xl px-4 py-3"
              :class="e.kind === 'note' ? 'border border-warning/30 bg-warning-bg' : e.author_type === 'seller' ? 'me-12 border border-line bg-white' : 'ms-12 bg-indigo-soft'">
              <p class="text-xs font-semibold text-muted">
                <template v-if="e.kind === 'note'">{{ t('desk.internal') }} · </template>{{ e.author ?? '–' }} · {{ ago(e.at) }}
              </p>
              <p class="mt-1 whitespace-pre-line text-[15px]" dir="auto">{{ e.body }}</p>
            </div>
            <p v-else class="text-center text-xs text-muted">{{ eventLine(e) }} · {{ ago(e.at) }}</p>
          </li>
        </ol>

        <form v-if="session.can('platform.desk.reply')" class="mt-5 rounded-2xl border border-line bg-white p-4" :class="internal ? 'border-warning/40 bg-warning-bg/40' : ''" @submit.prevent="post">
          <div class="flex gap-2 text-sm">
            <button type="button" class="rounded-lg px-3 py-1" :class="!internal ? 'bg-indigo-soft font-semibold' : 'text-muted'" @click="internal = false">{{ t('desk.reply') }}</button>
            <button type="button" class="rounded-lg px-3 py-1" :class="internal ? 'bg-warning-bg font-semibold' : 'text-muted'" @click="internal = true">{{ t('desk.note') }}</button>
          </div>
          <label class="sr-only" for="desk-body">{{ internal ? t('desk.note') : t('desk.reply') }}</label>
          <textarea
id="desk-body" v-model="body" rows="4" maxlength="5000" dir="auto" :placeholder="internal ? t('desk.notePlaceholder') : t('desk.replyPlaceholder')"
            class="mt-2 w-full rounded-xl border border-line bg-white px-3 py-2 text-[15px] focus:outline-none focus:ring-2 focus:ring-indigo" />
          <p v-if="error" role="alert" class="text-sm text-danger">{{ error }}</p>
          <div class="mt-2 flex items-center justify-between gap-2">
            <span class="text-xs text-muted">{{ internal ? t('desk.noteHint') : t('desk.replyHint') }}</span>
            <UiButton type="submit" :loading="busy" :disabled="!body.trim()" :variant="internal ? 'secondary' : 'primary'">{{ internal ? t('desk.addNote') : t('desk.send') }}</UiButton>
          </div>
        </form>
      </div>

      <aside class="flex flex-col gap-4">
        <section class="rounded-2xl border border-line bg-white p-4 text-sm">
          <h2 class="font-semibold">{{ t('desk.triage') }}</h2>
          <div v-if="session.can('platform.desk.reply')" class="mt-3 grid gap-2">
            <label class="flex flex-col gap-1">{{ t('desk.status') }}
              <select :value="ticket.status" class="rounded-lg border border-line px-2 py-1" @change="update({ status: ($event.target as HTMLSelectElement).value as Detail['status'] })">
                <option v-for="s in (['new', 'open', 'waiting', 'solved', 'closed'] as const)" :key="s" :value="s">{{ t(`desk.statuses.${s}`) }}</option>
              </select>
            </label>
            <label class="flex flex-col gap-1">{{ t('desk.priority') }}
              <select :value="ticket.priority" class="rounded-lg border border-line px-2 py-1" @change="update({ priority: ($event.target as HTMLSelectElement).value as Detail['priority'] })">
                <option v-for="p in (['low', 'normal', 'high', 'urgent'] as const)" :key="p" :value="p">{{ t(`desk.priorities.${p}`) }}</option>
              </select>
            </label>
            <form class="flex items-end gap-2" @submit.prevent="update({ reason: reasonInput.trim() || null })">
              <div class="flex-1"><UiInput v-model="reasonInput" :label="t('desk.reason')" :hint="t('desk.reasonHint')" dir="ltr" /></div>
              <UiButton type="submit" size="sm" variant="ghost">✓</UiButton>
            </form>
            <label v-if="session.can('platform.desk.assign')" class="flex flex-col gap-1">{{ t('desk.assignee') }}
              <select :value="ticket.assignee?.id ?? ''" class="rounded-lg border border-line px-2 py-1" @change="update({ assignee_id: ($event.target as HTMLSelectElement).value || null })">
                <option value="">{{ t('desk.nobody') }}</option>
                <option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }}</option>
              </select>
            </label>
            <UiButton v-else-if="ticket.assignee?.id !== me" size="sm" variant="secondary" @click="update({ assignee_id: me ?? null })">{{ t('desk.take') }}</UiButton>
          </div>
        </section>

        <section class="rounded-2xl border border-line bg-white p-4 text-sm">
          <h2 class="font-semibold">{{ t('desk.sellerPanel') }}</h2>
          <template v-if="ticket.seller.user">
            <p class="mt-2 font-medium">{{ ticket.seller.user.name }}</p>
            <p class="text-muted" dir="ltr">{{ ticket.seller.user.email }}</p>
            <div class="mt-2 flex flex-wrap gap-1">
              <UiBadge :tone="ticket.seller.user.email_verified ? 'success' : 'warning'">{{ ticket.seller.user.email_verified ? t('users.verified') : t('users.unverified') }}</UiBadge>
              <UiBadge :tone="ticket.seller.user.two_factor ? 'success' : 'neutral'">{{ ticket.seller.user.two_factor ? '2FA' : t('users.no2fa') }}</UiBadge>
              <UiBadge v-if="ticket.seller.user.suspended" tone="danger">{{ t('actions.suspended') }}</UiBadge>
            </div>
            <NuxtLink v-if="session.can('platform.users.view')" :to="`/users/${ticket.seller.user.id}`" class="mt-2 block text-indigo-strong hover:underline">{{ t('desk.openUser') }}</NuxtLink>
          </template>
          <template v-if="ticket.seller.workspace">
            <hr class="my-3 border-line">
            <p class="font-medium">{{ ticket.seller.workspace.name }} <span class="text-muted">· {{ ticket.seller.workspace.role }}</span></p>
            <div class="mt-1 flex flex-wrap gap-1">
              <UiBadge v-if="ticket.seller.workspace.lab" tone="warning">LAB</UiBadge>
              <UiBadge v-if="ticket.seller.workspace.suspended" tone="danger">{{ t('actions.suspended') }}</UiBadge>
              <UiBadge :tone="ticket.seller.workspace.support_access ? 'warning' : 'neutral'">{{ ticket.seller.workspace.support_access ? t(`access.modes.${ticket.seller.workspace.support_access.mode}`) : t('access.none') }}</UiBadge>
            </div>
            <NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${ticket.seller.workspace.id}`" class="mt-2 block text-indigo-strong hover:underline">{{ t('desk.openWorkspace') }}</NuxtLink>
          </template>
          <p class="mt-3 text-xs text-muted">{{ t('desk.ticketsCount', { n: ticket.seller.tickets }) }}</p>
        </section>

        <section v-if="Object.keys(ticket.context).length" class="rounded-2xl border border-line bg-white p-4 text-sm">
          <h2 class="font-semibold">{{ t('desk.context') }}</h2>
          <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs">
            <template v-for="(v, k) in ticket.context" :key="k"><dt class="text-muted">{{ k }}</dt><dd class="break-all font-mono" dir="ltr">{{ v }}</dd></template>
          </dl>
        </section>
      </aside>
    </div>
  </div>
</template>
