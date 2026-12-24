<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * A ticket (D1, D2; H8, H9): the queue beside it, the conversation and internal notes, the reply box, and at the end
 * triage, the seller (account details only) and support access.
 */
type Detail = components['schemas']['DeskTicketDetail']
type Reply = components['schemas']['DeskSavedReply']

// one page for every ticket: the queue beside it stays as it is when another ticket is opened
definePageMeta({ key: 'desk-ticket' })

const { t, te, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const api = useAdminApi()
const desk = useDesk()
const { when, num } = useWhen()
const id = computed(() => String(route.params.id ?? ''))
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
const triageError = ref<string | null>(null)
useHead({ title: () => `${ticket.value ? `#${ticket.value.number}` : t('nav.desk')} · Trik HQ` })
const queue = useTemplateRef<{ refresh: () => void }>('queue')

let written = 0 // a change saved while a refresh is on its way is newer than what the refresh brings
async function load(background = false) {
  if (!background) loading.value = true
  const asked = id.value
  const at = written
  try {
    const res = (await adminCall(() => api.GET('/admin/desk/tickets/{ticket}', { params: { path: { ticket: asked } } }))).data
    if (asked !== id.value) return // another ticket was opened meanwhile
    if (at === written) ticket.value = res
    failed.value = false
    stale.value = false
  } catch {
    if (asked !== id.value) return
    if (ticket.value) stale.value = true
    else failed.value = true
  } finally {
    if (asked === id.value) loading.value = false
  }
}
watch(() => route.params.id, (next) => {
  if (!next) return // leaving the page
  ticket.value = null
  body.value = ''
  mode.value = 'reply'
  error.value = triageError.value = null
  failed.value = stale.value = false
  load()
})
const saved = ref<Reply[]>([])
onMounted(async () => {
  await load()
  if (session.can('platform.desk.reply')) adminCall(() => api.GET('/admin/desk/saved-replies')).then((r) => (saved.value = r.data)).catch(() => {})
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
/** Is this ticket still the one on screen? */
const shown = (asked: string) => id.value === asked
function put(res: Detail) {
  written++
  ticket.value = res
}
async function post() {
  if (!body.value.trim() || busy.value) return
  busy.value = true
  error.value = null
  // one page serves every ticket: the answer belongs to the ticket it was written on, whichever is open when it arrives
  const asked = id.value
  const typed = body.value
  const number = ticket.value?.number
  const args = { params: { path: { ticket: asked } }, body: { body: typed.trim(), internal: internal.value } }
  try {
    const res = (await adminCall(() => api.POST('/admin/desk/tickets/{ticket}/messages', args))).data
    if (shown(asked)) {
      put(res)
      if (body.value === typed) body.value = ''
    }
    queue.value?.refresh()
  } catch (e) {
    if (shown(asked)) error.value = e instanceof ApiError && (e.status === 0 || e.status >= 500) ? t('actions.unsure') : problem(e)
    else useToast().error(t('desk.notSent', { n: String(number ?? '') }))
  } finally {
    busy.value = false
  }
}
type Change = { status?: Detail['status']; priority?: Detail['priority']; reason?: string | null; assignee_id?: string | null }
async function update(change: Change) {
  triageError.value = null
  const asked = id.value
  const number = ticket.value?.number
  try {
    const res = (await adminCall(() => api.PATCH('/admin/desk/tickets/{ticket}', { params: { path: { ticket: asked } }, body: change }))).data
    if (shown(asked)) put(res)
    queue.value?.refresh()
  } catch (e) {
    if (shown(asked)) triageError.value = problem(e)
    else useToast().error(t('desk.notChanged', { n: String(number ?? '') }))
  }
}
const me = computed(() => session.staff.value?.id)
const wordOf = (group: string, v: unknown) => (typeof v === 'string' && te(`desk.${group}.${v}`) ? t(`desk.${group}.${v}`) : String(v ?? '–'))
const eventLine = (e: Detail['events'][number]) => {
  const d = e.data as { field?: string; to?: unknown; mode?: string; duration?: string }
  const by = e.author ?? t('users.sec.system')
  if (e.kind === 'assignment') return t('desk.event.assignment', { by })
  if (e.kind === 'access') return t('desk.event.access', { by, mode: d.mode && te(`access.modes.${d.mode}`) ? t(`access.modes.${d.mode}`) : '', duration: d.duration && te(`access.durations.${d.duration}`) ? t(`access.durations.${d.duration}`) : '' })
  if (e.kind === 'status') return t('desk.event.status', { by, to: wordOf('statuses', d.to) })
  if (e.kind === 'priority') return t('desk.event.priority', { by, to: wordOf('priorities', d.to) })
  return t('desk.event.change', { by, field: d.field ?? e.kind, to: String(d.to ?? '–') })
}
const firstReply = computed(() => { const r = replyTime(ticket.value?.first_reply_seconds); return r ? t(`desk.firstReply.${r.unit}`, { n: num(r.n) }, r.n) : null })
const closable = computed(() => !!ticket.value && !['solved', 'closed'].includes(ticket.value.status) && session.can('platform.desk.reply'))
const modes = computed(() => [{ id: 'reply', label: t('desk.reply') }, { id: 'note', label: t('desk.note') }])
const panel = ref(false)
const managing = ref(false)
const savedShown = computed(() => [...saved.value].sort((a, b) => Number(b.language === locale.value) - Number(a.language === locale.value)))
function insert(r: Reply) {
  body.value = body.value.trim() ? `${body.value.trimEnd()}\n\n${r.body}` : r.body
}
</script>

<template>
  <UiFrame v-model:aside-open="panel" flush :aside-label="t('desk.details')">
    <template #topbar>
      <UiButton icon="arrowStart" :label="t('nav.desk')" variant="ghost" size="sm" to="/desk" class="max-md:-ms-1.5" />
      <div class="min-w-0 flex-1 max-md:basis-3/4">
        <h1 class="md:truncate font-display text-title font-semibold"><bdi>{{ ticket?.subject ?? t('nav.desk') }}</bdi></h1>
        <p v-if="ticket" class="truncate text-caption text-muted"><bdi>#{{ ticket.number }}</bdi> · {{ t('desk.opened', { when: when(ticket.created_at) }) }} · {{ t(`desk.channels.${ticket.channel}`) }}<template v-if="firstReply"> · {{ firstReply }}</template></p>
      </div>
      <template v-if="ticket"><UiChip :tone="chipOf(deskStatusTone[ticket.status])">{{ t(`desk.statuses.${ticket.status}`) }}</UiChip><UiChip v-if="ticket.priority === 'high' || ticket.priority === 'urgent'" :tone="chipOf(deskPriorityTone[ticket.priority])">{{ t(`desk.priorities.${ticket.priority}`) }}</UiChip>
        <UiButton v-if="closable" size="sm" variant="secondary" @click="update({ status: 'solved' })">{{ t('desk.solve') }}</UiButton></template>
    </template>

    <div class="flex min-h-0 flex-1">
      <!-- the queue stays beside the ticket when there is room for both -->
      <div v-if="desk" class="flex w-80 shrink-0 flex-col border-e border-line"><DeskQueue ref="queue" :current="id" /></div>
      <div class="flex min-h-0 min-w-0 flex-1 flex-col">
        <UiErrorState v-if="failed && !ticket" :message="t('states.error.ticket')" :retrying="loading" @retry="load()" />
        <div v-else-if="!ticket" class="p-5"><HqDetailSkeleton /></div>
        <template v-else>
          <UiAlert v-if="stale" tone="warning" class="m-3">{{ t('states.stale') }}<template #action><UiButton size="sm" variant="secondary" @click="load()">{{ t('ui.error.retry') }}</UiButton></template></UiAlert>
          <div class="relative min-h-0 flex-1 overflow-y-auto px-gutter py-4" tabindex="0" role="region" :aria-label="t('states.desk.conversation')">
            <h2 class="sr-only">{{ t('states.desk.conversation') }}</h2>
            <ol class="mx-auto flex max-w-3xl flex-col gap-4">
              <li v-for="(e, i) in ticket.events" :key="e.id">
                <div v-if="e.kind === 'message' || e.kind === 'note'" class="flex gap-2.5">
                  <UiAvatar :id="e.author_email ?? e.author ?? undefined" :name="e.author ?? '–'" size="sm" />
                  <div class="min-w-0 flex-1">
                    <p class="text-caption text-muted"><bdi class="font-semibold text-ink">{{ e.author ?? '–' }}</bdi><template v-if="e.kind === 'note'"> · {{ t('desk.internal') }}</template><template v-else-if="e.author_type === 'staff'"> · {{ t('desk.fromTrik') }}</template> · {{ when(e.at) }}</p>
                    <div class="mt-1 rounded-card border px-3.5 py-2.5" :class="e.kind === 'note' ? 'border-warning/30 bg-warning-bg text-warning' : e.author_type === 'staff' ? 'border-indigo-soft bg-surface-selected' : 'border-line bg-surface'">
                      <p class="break-words whitespace-pre-line" dir="auto">{{ e.body }}</p>
                      <dl v-if="i === 0 && Object.keys(ticket.context).length" class="mt-2 flex flex-wrap gap-x-3 gap-y-1 border-t border-line-soft pt-2 text-caption text-muted"><div v-for="(v, k) in ticket.context" :key="k" class="flex min-w-0 items-baseline gap-1"><dt>{{ te(`desk.contextKeys.${k}`) ? t(`desk.contextKeys.${k}`) : k }}</dt><dd class="min-w-0"><HqCode :value="String(v)" /></dd></div></dl>
                    </div>
                  </div>
                </div>
                <p v-else class="text-center text-caption text-muted">{{ eventLine(e) }} · {{ when(e.at) }}</p>
              </li>
            </ol>
          </div>
          <form v-if="session.can('platform.desk.reply') && ticket.status !== 'closed'" class="shrink-0 border-t border-line px-gutter pt-2 pb-3" @submit.prevent="post">
            <div class="mx-auto max-w-3xl">
              <div class="flex items-center gap-3"><UiTabs id="desk-reply" v-model="mode" class="min-w-0 flex-1 !border-0" :label="t('states.desk.replyKind')" :tabs="modes" /><p class="text-caption text-muted max-md:hidden">{{ internal ? t('desk.noteHint') : t('desk.replyHint') }}</p></div>
              <div :id="tabPanelId('desk-reply', mode)" role="tabpanel" :aria-labelledby="tabDomId('desk-reply', mode)" class="mt-2 rounded-card" :class="internal ? 'bg-warning-bg p-2' : ''">
                <UiTextarea v-model="body" :label="internal ? t('desk.note') : t('desk.reply')" hide-label :rows="3" :maxlength="5000" dir="auto" :placeholder="internal ? t('desk.notePlaceholder') : t('desk.replyPlaceholder')" @keydown.ctrl.enter.prevent="post" @keydown.meta.enter.prevent="post" />
              </div>
              <UiAlert v-if="error" class="mt-2" tone="danger" live="assertive">{{ error }}</UiAlert>
              <div class="mt-2 flex items-center gap-2">
                <UiMenu :label="t('desk.saved')" placement="up-start" width="w-80 max-w-[85vw]">
                  <template #trigger="{ toggle, attrs }"><UiButton size="sm" variant="ghost" v-bind="attrs" @click="toggle"><UiIcon name="book" :size="14" />{{ t('desk.saved') }}</UiButton></template>
                  <template #default="{ close }">
                    <div class="max-h-72 overflow-y-auto">
                      <p v-if="!saved.length" class="px-2.5 py-2 text-caption text-muted">{{ t('desk.noSaved') }}</p>
                      <UiMenuItem v-for="r in savedShown" :key="r.id" @click="close(); insert(r)"><span class="block font-medium"><bdi>{{ r.title }}</bdi></span><span class="line-clamp-1 text-caption text-muted"><bdi>{{ r.body }}</bdi></span></UiMenuItem>
                    </div>
                    <UiMenuDivider />
                    <UiMenuItem icon="edit" @click="close(); managing = true">{{ t('desk.manageSaved') }}</UiMenuItem>
                  </template>
                </UiMenu>
                <UiButton class="ms-auto" size="sm" type="submit" :loading="busy" :disabled="!body.trim()">{{ internal ? t('desk.addNote') : t('desk.send') }}</UiButton>
              </div>
            </div>
          </form>
          <p v-else-if="ticket.status === 'closed'" class="shrink-0 border-t border-line px-gutter py-3 text-caption text-muted">{{ t('desk.closedNote') }}</p>
        </template>
      </div>
    </div>

    <template v-if="ticket" #aside><TicketSide :key="ticket.id" :ticket="ticket" :agents="agents" :me="me" :error="triageError" @update="update" @ticket="(x) => x.id === ticket?.id && put(x)" /></template>
    <SavedReplies v-if="managing" v-model:replies="saved" @close="managing = false" />
  </UiFrame>
</template>
