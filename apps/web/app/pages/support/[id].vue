<script setup lang="ts">
import type { components } from '~/types/api'

/** One request to Trik support (A10): the conversation, a reply, and the facts beside it. Read again every 30 seconds while visible. */
type Access = components['schemas']['SupportAccess']

const { t, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
const id = computed(() => String(route.params.id))
const ticket = shallowRef<TicketDetail | null>(null)
const problem = ref<ApiProblem | null>(null)
const loading = ref(false)
const { counts, refresh: refreshList } = useTickets()
useHead({ title: () => `${ticket.value ? `#${ticket.value.number}` : t('support.title')} · ${t('brand.name')}` })
const waiting = useDelayedLoading(() => !ticket.value && !problem.value)

// Each read and each write takes a number: an answer older than the newest one on screen is dropped (a poll that
// left before a reply was sent would take the reply off the page).
let asked = 0
let shown = 0
function show(n: number, detail: TicketDetail) {
  if (n < shown) return
  shown = n
  const grew = detail.events.length > (ticket.value?.events.length ?? 0)
  ticket.value = detail
  if (grew) void toEnd()
}
async function load() {
  const n = ++asked
  loading.value = true
  try {
    show(n, (await call(useApi().GET('/support/tickets/{ticket}', { params: { path: { ticket: id.value } } }))).data)
    problem.value = null
  } catch (e) {
    problem.value = apiProblem(e)
  } finally {
    loading.value = false
  }
}
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  void load()
  timer = setInterval(() => document.visibilityState === 'visible' && void load(), 30_000)
})
onBeforeUnmount(() => clearInterval(timer))

const scroller = ref<HTMLElement | null>(null)
async function toEnd() {
  await nextTick()
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
}

// The reply: kept per request while the tab is open, for this person only (someone else may sign in on the same tab).
const drafts = useState<Record<string, string>>(`support-replies:${session.user?.id}`, () => ({}))
const reply = computed({ get: () => drafts.value[id.value] ?? '', set: (v: string) => { drafts.value = { ...drafts.value, [id.value]: v } } })
const failure = ref('')
const busy = ref(false)
let key: { of: string; id: string } | null = null
async function send() {
  const body = reply.value.trim()
  if (!body || busy.value) return
  failure.value = ''
  busy.value = true
  if (key?.of !== body) key = { of: body, id: crypto.randomUUID() }
  try {
    const { data } = await call(useApi().POST('/support/tickets/{ticket}/messages', { params: { path: { ticket: id.value }, header: { 'Idempotency-Key': key.id } }, body: { body } }))
    key = null
    reply.value = ''
    show(++asked, data)
    void refreshList()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'ticket-closed') void load()
    failure.value = t(e instanceof ApiError && e.code === 'ticket-closed' ? 'support.closed' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !e.isComposing) { e.preventDefault(); void send() }
}

const facts = computed(() => (ticket.value ? ticketFacts(ticket.value) : null))
const workspaceName = computed(() => session.workspaces.find((w) => w.id === ticket.value?.workspace_id)?.name ?? null)
const when = (iso: string) => formatDateTime(iso, locale.value)
const origin = window.location.origin
const messages = computed(() => (ticket.value?.events ?? []).filter((e) => e.kind === 'message').map((e) => ({ ...e, mine: e.author_type === 'seller', access: e.author_type === 'staff' ? accessRequestIn(e.body, origin) : null })))

// Whether support may see the request's workspace now. Only for who manages its team: a 403 leaves the card out.
const access = ref<Access | null>(null)
async function loadAccess() {
  const workspace = ticket.value?.workspace_id
  if (!workspace || !session.workspaces.some((w) => w.id === workspace)) { access.value = null; return }
  try {
    access.value = (await call(useApi().GET('/workspace/support-access', { params: { header: { 'X-Workspace-Id': workspace } } }))).data
  } catch {
    access.value = null
  }
}
watch(() => ticket.value?.workspace_id, () => void loadAccess())
const fact = 'flex items-center justify-between gap-3 py-2 first:pt-0 last:pb-0'
</script>

<template>
  <UiFrame flush :side-label="t('support.requests')" :aside-label="t('support.facts.title')">
    <template #side><SupportSide :view="null" :counts="counts" /></template>
    <template #topbar>
      <UiButton to="/support" icon="arrowStart" :label="t('support.back')" variant="ghost" size="sm" />
      <template v-if="ticket">
        <div class="min-w-0 flex-1">
          <h1 class="truncate font-semibold"><bdi>{{ ticket.subject }}</bdi></h1>
          <p class="truncate text-caption text-muted"><bdi dir="ltr">#{{ ticket.number }}</bdi> · {{ t('support.openedAt', { when: when(ticket.created_at) }) }}</p>
        </div>
        <UiChip :tone="TICKET_TONE[ticket.status]">{{ t(`support.status.${ticket.status}`) }}</UiChip>
      </template>
      <h1 v-else class="font-semibold">{{ t('support.title') }}</h1>
    </template>

    <template v-if="ticket">
      <div ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto px-gutter py-4">
        <ol class="flex max-w-3xl flex-col gap-4" :aria-label="t('support.thread')">
          <li v-for="e in messages" :key="e.id" class="flex items-start gap-2.5">
            <UiAvatar v-if="e.mine" :id="session.user?.id" :name="session.user?.name ?? '?'" size="sm" />
            <span v-else class="grid size-8 shrink-0 place-items-center rounded-pill bg-night"><BrandMark tone="ink" :size="18" /></span>
            <div class="min-w-0 flex-1">
              <p class="mb-1 text-caption"><strong class="font-semibold">{{ e.mine ? t('support.you') : e.author ? t('support.fromTrik', { name: e.author }) : t('support.title') }}</strong> <span class="text-muted">· <bdi>{{ when(e.at) }}</bdi></span></p>
              <p class="w-fit max-w-full rounded-card border px-3 py-2 break-words whitespace-pre-line" :class="e.mine ? 'border-line bg-surface' : 'border-indigo/25 bg-surface-selected'" dir="auto">{{ e.access ? (e.body ?? '').replace(e.access.url, '').trim() : e.body }}</p>
              <SupportAccessCard v-if="e.access" :key="e.access.token" :workspace="e.access.workspace" :token="e.access.token" @changed="loadAccess" />
            </div>
          </li>
        </ol>
      </div>
      <div class="shrink-0 border-t border-line px-gutter py-3">
        <form v-if="ticket.status !== 'closed'" class="max-w-3xl" @submit.prevent="send">
          <UiAlert v-if="failure" tone="danger" live="assertive" class="mb-2">{{ failure }}</UiAlert>
          <UiTextarea v-model="reply" :label="t('support.reply')" hide-label :placeholder="t('support.reply')" :rows="2" :maxlength="5000" dir="auto" @keydown="onKey" />
          <div class="mt-2 flex items-center justify-between gap-3">
            <p class="text-caption text-muted">{{ t('support.replyHint') }}</p>
            <UiButton type="submit" :loading="busy" :disabled="!reply.trim()">{{ t('support.send') }}</UiButton>
          </div>
        </form>
        <div v-else class="flex flex-wrap items-center gap-3">
          <p class="text-muted">{{ t('support.closed') }}</p>
          <UiButton to="/support?new=1" size="sm" variant="secondary">{{ t('support.newTitle') }}</UiButton>
        </div>
      </div>
    </template>
    <UiProblemState v-else-if="problem?.status === 404" kind="not-found" :title="t('support.notFound')" :body="t('support.notFoundBody')"><UiButton to="/support" variant="secondary">{{ t('support.back') }}</UiButton></UiProblemState>
    <UiErrorState v-else-if="problem" :message="t(problemMessageKey(problem))" :request-id="problem.requestId" :retrying="loading" @retry="load" />
    <UiSkeletonRows v-else :class="waiting ? '' : 'invisible'" shape="chat" aria-busy="true" />

    <template v-if="ticket && facts" #aside>
      <UiEndPanel :title="t('support.facts.title')" :closable="false">
        <UiEndPanelSection :title="t('support.number', { number: ticket.number })">
          <dl class="divide-y divide-line-soft">
            <div :class="fact"><dt class="text-muted">{{ t('support.facts.status') }}</dt><dd><UiChip :tone="TICKET_TONE[ticket.status]">{{ t(`support.status.${ticket.status}`) }}</UiChip></dd></div>
            <div :class="fact"><dt class="text-muted">{{ t('support.facts.opened') }}</dt><dd class="font-medium"><bdi>{{ when(ticket.created_at) }}</bdi></dd></div>
            <div :class="fact"><dt class="text-muted">{{ t('support.facts.first') }}</dt><dd class="font-medium">{{ facts.firstAnswerMinutes === null ? t('support.facts.waiting') : formatDuration(facts.firstAnswerMinutes, locale, { h: t('support.facts.h'), min: t('support.facts.min') }) }}</dd></div>
            <div v-if="facts.answeredBy" :class="fact"><dt class="text-muted">{{ t('support.facts.by') }}</dt><dd class="font-medium">{{ facts.answeredBy }}</dd></div>
            <div v-if="workspaceName" :class="fact"><dt class="text-muted">{{ t('support.facts.workspace') }}</dt><dd class="min-w-0 truncate font-medium">{{ workspaceName }}</dd></div>
          </dl>
        </UiEndPanelSection>
        <UiEndPanelSection v-if="access" :title="t('support.access.title')">
          <p class="text-caption text-muted">{{ t('support.access.body') }}</p>
          <dl class="mt-2 divide-y divide-line-soft">
            <div :class="fact"><dt class="text-muted">{{ t('support.access.now') }}</dt><dd><UiChip :tone="access.active ? 'warn' : 'mute'">{{ access.active ? t(`supportAccess.modes.${access.active.mode}`) : t('supportAccess.off') }}</UiChip></dd></div>
            <div v-if="access.active" :class="fact"><dt class="text-muted">{{ t('support.access.until') }}</dt><dd class="font-medium"><bdi>{{ when(access.active.expires_at) }}</bdi></dd></div>
          </dl>
          <NuxtLink :to="{ path: '/settings/privacy', query: { workspace: ticket.workspace_id }, hash: '#support' }" class="relative mt-2 inline-block text-caption text-indigo hit-44 hover:underline">{{ t('support.access.history') }}</NuxtLink>
        </UiEndPanelSection>
      </UiEndPanel>
    </template>
  </UiFrame>
</template>
