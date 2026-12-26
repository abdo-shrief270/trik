<script setup lang="ts">
import { riskLevel } from '../../../inbox/utils/inbox'
import type { components } from '~/types/api'
import { callReasons, isCallReason } from '../../utils/board'
import { useGovernorates } from '../../composables/useBoard'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'

/**
 * The call queue (W4, #193): the queue beside one call in hand (take it, dial with one tap, say how it went), and
 * the order behind it in the end panel. A call is held by one agent at a time (the API locks it); phones are masked
 * for people without `contacts.pii.view`, and the number is handed out only to dial, to the agent holding the call.
 * On a phone: the call in hand first, with "Call" pinned at the bottom, then the next calls.
 */
type Call = components['schemas']['Call']
type Outcome = 'no_answer' | 'wrong_number' | 'call_back' | 'confirmed' | 'cancelled' | 'refused'

const { t, te, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { optIn, pending: featuresPending } = useFeatures()
const governorates = useGovernorates()
const riskLine = useRiskBands()
useHead({ title: () => `${t('calls.title')} · ${t('brand.name')}` })

const scope = ref<'due' | 'all' | 'mine'>('due')
const allowed = computed(() => optIn('call_queue') && can('confirmation.calls.work'))
const blocked = ref<{ team: boolean; text: string } | null>(null)
const explain = (e: unknown) => t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')

// Why they need a call: a filter the API applies to the whole queue, with how many calls each reason has in it.
const reason = ref<string | null>(null)
/** The codes behind the chosen line (an unknown reason is one of "Needs a call"). */
const reasonCodes = ref('')
interface Queue { calls: Call[]; due: number; open: number; more: boolean; reasons: Record<string, number> }
const NOTHING = (): Queue => ({ calls: [], due: 0, open: 0, more: false, reasons: {} })

const { data, status, refresh } = useAsyncData(
  () => `calls:${session.workspaceId}:${scope.value}:${reasonCodes.value}`,
  async (): Promise<Queue> => {
    if (!allowed.value) return NOTHING()
    try {
      const res = await call(useApi().GET('/calls', { params: { ...inWorkspace(), query: { scope: scope.value, per_page: 50, ...(reasonCodes.value ? { reason: reasonCodes.value } : {}) } } }))
      blocked.value = null
      return { calls: res.data ?? [], due: res.meta?.due ?? 0, open: res.meta?.open ?? 0, more: !!res.meta?.next_cursor, reasons: res.meta?.reasons ?? {} }
    } catch (e) {
      const team = e instanceof ApiError && e.problem.code === 'not-in-call-team'
      blocked.value = { team, text: team ? t('calls.notInTeam') : explain(e) }
      return NOTHING()
    }
  },
  { watch: [scope, reasonCodes, allowed, () => session.workspaceId], default: NOTHING },
)
const waiting = useDelayedLoading(() => status.value === 'pending' && !data.value.calls.length)

const soon = settle(() => refresh())
onRealtime((e) => (e.type === 'call.updated' || e.type === 'resync') && soon())

// The call this agent holds (the API hands one out at a time)
const held = ref<Call | null>(null)
const current = computed(() => data.value.calls.find((c) => c.mine) ?? held.value)
// A filter by reason may leave the call in hand out of the answer: it stays in hand. The whole queue without it means it was let go elsewhere; an answer that failed says nothing.
let seenInList = false
watch(() => data.value, (d) => {
  if (blocked.value) return
  const mine = d.calls.find((c) => c.mine)
  if (mine) {
    held.value = mine
    seenInList = true
  } else if (seenInList && !reasonCodes.value && !d.more && scope.value !== 'mine' && status.value === 'success') {
    held.value = null
    seenInList = false
  }
})
watch(() => session.workspaceId, () => {
  held.value = null
  reasons.value = {}
  setReason(null)
})
const busy = ref<string | null>(null)

// (another reason or scope is another answer: the lines stay while it is on its way)
const reasons = ref<Record<string, number>>({})
watch(() => [data.value, status.value] as const, ([d, s]) => { if (s === 'success' && !blocked.value) reasons.value = d.reasons }, { immediate: true })
const reasonList = computed(() => callReasons(reasons.value))
function setReason(key: string | null) {
  const next = key === reason.value ? null : key
  reason.value = next
  reasonCodes.value = reasonList.value.find((r) => r.key === next)?.codes.join(',') ?? ''
}
const reasonItems = computed<SideItem[]>(() => reasonList.value.map((r) => ({
  key: r.key, label: r.key === 'other' ? t('board.stage.needs_call') : t(`board.callReason.${r.key}`), count: r.count, tone: r.key === 'risk_hold' ? 'danger' : 'default', active: reason.value === r.key,
})))
// the last call of that reason is done: back to the whole queue
watch(reasonList, (list) => { if (reason.value && status.value === 'success' && !list.some((r) => r.key === reason.value)) setReason(null) })
// The queue shows its first page: past that, "50+" rather than a number that is only a part.
const queueCount = computed(() => `${formatNumber(queue.value.length, locale.value)}${data.value.more ? '+' : ''}`)
const queue = computed(() => data.value.calls.filter((c) => c.id !== current.value?.id))
const scopeItems = computed<SideItem[]>(() => [
  { key: 'due', label: t('calls.scope.due'), icon: 'call', count: data.value.due, active: scope.value === 'due' },
  { key: 'all', label: t('calls.scope.all'), icon: 'menu', count: data.value.open, active: scope.value === 'all' },
  { key: 'mine', label: t('calls.scope.mine'), icon: 'user', active: scope.value === 'mine' },
])
const scopes = computed(() => [
  { value: 'due', label: t('calls.scope.due'), count: data.value.due },
  { value: 'all', label: t('calls.scope.all'), count: data.value.open },
  { value: 'mine', label: t('calls.scope.mine') },
])

async function run<T>(what: string, fn: () => Promise<T>): Promise<T | undefined> {
  busy.value = what
  try {
    return await fn()
  } catch (e) {
    toast.error(explain(e))
    if (e instanceof ApiError && e.problem.status === 409) void refresh()
    return undefined
  } finally {
    busy.value = null
  }
}
const p = (id: string) => ({ ...inWorkspace(), path: { call: id } })

async function next() {
  const res = await run('next', () => call(useApi().POST('/calls/next', { params: inWorkspace() })))
  held.value = res?.data ?? null
  if (res && !res.data) toast.info(t('calls.empty'))
  await refresh()
}
async function claim(c: Call) {
  const res = await run(`claim:${c.id}`, () => call(useApi().POST('/calls/{call}/claim', { params: p(c.id!) })))
  if (res?.data) held.value = res.data
  await refresh()
}
async function letGo(c: Call) {
  await run('release', () => call(useApi().POST('/calls/{call}/release', { params: p(c.id!) })))
  held.value = null
  await refresh()
}
// One tap: the API hands out the number for this call (logged; audited for masked members), then the phone dials it.
async function dial(c: Call) {
  const res = await run('dial', () => call(useApi().POST('/calls/{call}/dial', { params: p(c.id!) })))
  const tel = res?.data?.tel
  if (tel && /^tel:\+\d{8,15}$/.test(tel)) window.location.href = tel
}
async function copyNumber(c: Call) {
  try {
    await navigator.clipboard.writeText(c.order?.phone ?? '')
    toast.success(t('calls.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}

const { timeZone } = useWorkspaceSettings()
const callbackAt = ref('')
const note = ref('')
const askCallback = ref(false)
const callbackField = ref<HTMLInputElement | null>(null)
const panelKey = ref(0)
// What was typed belongs to that call: never to the next customer's.
let typedFor: string | undefined
watch(() => current.value?.id, (id) => {
  if (!id || id === typedFor) return // a refresh that failed for a moment keeps the words
  typedFor = id
  note.value = callbackAt.value = ''
  askCallback.value = false
}, { immediate: true })
async function outcome(c: Call, o: Outcome) {
  if (busy.value) return
  if (o === 'call_back' && !fromWall(callbackAt.value, timeZone.value)) {
    askCallback.value = true
    void nextTick(() => callbackField.value?.focus())
    return
  }
  const body: { outcome: Outcome; note?: string; callback_at?: string } = { outcome: o }
  if (note.value.trim()) body.note = note.value.trim()
  if (o === 'call_back') body.callback_at = fromWall(callbackAt.value, timeZone.value)!
  const res = await run(`outcome:${o}`, () => call(useApi().POST('/calls/{call}/outcome', { params: p(c.id!), body })))
  if (!res) return
  toast.success(t(`calls.done.${o}`))
  held.value = null
  note.value = ''
  callbackAt.value = ''
  askCallback.value = false
  panelKey.value++
  await refresh()
}

const OUTCOMES: Outcome[] = ['confirmed', 'no_answer', 'call_back', 'wrong_number', 'cancelled', 'refused']
// 1 to 6 pick how the call went, as the key caps on the buttons say. Not while typing, and not inside a dialog.
function onDigit(e: KeyboardEvent) {
  if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || e.repeat || e.defaultPrevented) return
  const n = /^(?:Digit|Numpad)([1-6])$/.exec(e.code)?.[1]
  if (!n || !current.value || isTypingTarget(e.target as HTMLElement | null) || document.querySelector('dialog[open]')) return
  e.preventDefault()
  void byKey(current.value, OUTCOMES[Number(n) - 1]!, n)
}
/** A slip of one key must not cancel someone's order (there is no undo): those two ask first. */
async function byKey(c: Call, o: Outcome, key: string) {
  if (busy.value) return
  if ((o === 'cancelled' || o === 'refused') && !(await confirm({ title: t('calls.cancelAsk.title', { name: isolate(name(c)) }), body: t('calls.cancelAsk.body', { key }), confirmLabel: t('calls.cancelAsk.yes'), cancelLabel: t('calls.cancelAsk.keep'), tone: 'danger' }))) return
  if (current.value?.id === c.id) await outcome(c, o)
}
onMounted(() => window.addEventListener('keydown', onDigit))
onBeforeUnmount(() => window.removeEventListener('keydown', onDigit))

const reasonText = (c: Call) => (isCallReason(c.reason) ? t(`board.callReason.${c.reason}`) : t('board.stage.needs_call'))
const reasonTone = (c: Call) => (c.reason === 'risk_hold' || c.reason === 'invalid_number' ? 'bad' : c.reason === 'duplicate' || c.reason === 'deposit_expired' || c.reason === 'out_of_stock' || c.reason === 'risk_call' ? 'warn' : c.reason === 'change_requested' ? 'info' : 'mute')
const money = (m?: { amount: number; currency: string }) => formatMoney(m, locale.value)
const name = (c: Call) => c.order?.customer_name || formatPhone(c.order?.phone)
// the time is typed on the shop's clock, like every time on the page
const minCallback = computed(() => toWall(new Date(Date.now() + 5 * 60_000).toISOString(), timeZone.value))

const sideOpen = ref(false)
const asideOpen = ref(false)
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="asideOpen" :title="t('calls.title')" :side-label="t('calls.queue')" :aside-label="t('calls.order')" flush>
    <template #side>
      <UiSideGroup :title="t('calls.title')" :items="scopeItems" @select="(k) => (scope = k as typeof scope)" />
      <UiSideGroup v-if="reasonItems.length" :title="t('calls.why')" :items="reasonItems" collapsible @select="setReason" />
      <UiSideGroup
        :title="t('nav.confirmations')"
        :items="[
          { key: 'board', label: t('calls.back'), icon: 'arrowStart', to: '/confirmations' },
          { key: 'rules', label: t('calls.rules'), icon: 'sliders', to: '/confirmations/settings' },
        ]"
      />
    </template>
    <template #topbar>
      <span class="text-caption text-muted max-md:hidden">{{ t('calls.sub') }}</span>
      <div class="ms-auto flex items-center gap-2">
        <UiButton to="/confirmations" variant="secondary" size="sm" class="desk:hidden"><UiIcon name="arrowStart" :size="14" />{{ t('nav.confirmations') }}</UiButton>
        <UiHelp :title="t('calls.title')" :text="t('calls.help')" :href="helpUrl('call-queue', locale)" />
      </div>
    </template>

    <div v-if="!permsLoaded || featuresPending" class="p-gutter"><UiSkeletonRows shape="list" :rows="5" /></div>
    <UiProblemState v-else-if="!allowed" :kind="optIn('call_queue') ? 'permission' : 'feature-off'" centered class="m-gutter" :title="t('calls.off.title')" :body="t('calls.off.body')">
      <UiButton to="/confirmations" variant="secondary" size="sm">{{ t('calls.back') }}</UiButton>
    </UiProblemState>
    <UiProblemState v-else-if="blocked?.team" kind="permission" centered class="m-gutter" :title="t('calls.off.title')" :body="blocked.text" />
    <UiErrorState v-else-if="blocked" class="m-gutter" :message="blocked.text" :retrying="status === 'pending'" support-to="/support" @retry="refresh()" />

    <div v-else class="relative flex min-h-0 flex-1 flex-col overflow-y-auto lg:grid lg:grid-cols-[18.75rem_minmax(0,1fr)] lg:overflow-hidden">
      <!-- The queue -->
      <section class="flex min-w-0 flex-col border-line max-lg:order-last max-lg:shrink-0 max-lg:border-t lg:min-h-0 lg:border-e" :aria-label="t('calls.queue')">
        <header class="flex min-h-11 shrink-0 items-center justify-between gap-3 border-b border-line px-4 py-2">
          <h2 class="font-semibold">{{ current ? t('calls.nextCalls') : t(`calls.scope.${scope}`) }} <span class="font-normal text-muted tabular-nums">{{ queueCount }}</span></h2>
          <span class="text-caption text-muted">{{ t('calls.order1') }}</span>
        </header>
        <div class="relative min-h-0 flex-1 lg:overflow-y-auto">
          <UiSkeletonRows v-if="waiting" shape="list" :rows="5" class="p-4" />
          <UiEmptyState v-else-if="!queue.length && status !== 'pending'" compact :art="!current && scope !== 'mine' ? 'mark' : undefined" :icon="current || scope === 'mine' ? 'call' : undefined" :variant="reason ? 'filtered' : 'done'" :title="reason ? t('calls.noneFor') : t('calls.listEmpty')" class="p-4">
            <UiButton v-if="reason" size="sm" variant="secondary" @click="setReason(null)">{{ t('ui.filters.clear') }}</UiButton>
          </UiEmptyState>
          <CallQueueList v-else :calls="queue" :can-take="!current" :busy="busy" :reason-text="reasonText" :reason-tone="reasonTone" @take="claim" />
        </div>
      </section>

      <!-- The call in hand -->
      <section class="flex min-w-0 flex-col max-lg:shrink-0 lg:min-h-0 lg:overflow-y-auto" :aria-label="t('calls.current')">
        <template v-if="current">
          <header class="flex flex-wrap items-center gap-2.5 border-b border-line px-gutter py-2.5">
            <UiAvatar :id="current.order?.contact_id" :name="current.order?.customer_name || '?'" size="md" />
            <div class="min-w-48 flex-1">
              <h2 class="truncate font-semibold"><bdi>{{ name(current) }}</bdi></h2>
              <p class="text-caption text-muted">{{ t('calls.yourCall') }} · {{ t('calls.attempts', { n: (current.attempts ?? 0) + 1 }) }}</p>
            </div>
            <UiButton v-if="current.order?.contact_id && can('contacts.contacts.view')" size="sm" variant="secondary" :to="`/contacts/${current.order.contact_id}`"><UiIcon name="user" :size="14" />{{ t('calls.customer') }}</UiButton>
            <UiButton size="sm" variant="secondary" :disabled="!!busy" :loading="busy === 'release'" @click="letGo(current)">{{ t('calls.release') }}</UiButton>
          </header>

          <div class="flex flex-col gap-4 px-gutter py-4">
            <div class="flex flex-wrap items-center gap-3 rounded-card border border-indigo-soft bg-surface-selected px-4 py-3">
              <div class="min-w-0 flex-1">
                <p class="font-display text-kpi font-bold" dir="ltr"><bdi>{{ formatPhone(current.order?.phone) }}</bdi></p>
                <p v-if="isMaskedPhone(current.order?.phone)" class="text-caption text-muted">{{ t('calls.masked') }}</p>
              </div>
              <UiButton v-if="!isMaskedPhone(current.order?.phone)" icon="copy" :label="t('calls.copy')" variant="secondary" @click="copyNumber(current)" />
              <UiButton class="max-md:hidden" :loading="busy === 'dial'" :disabled="!!busy" @click="dial(current)"><UiIcon name="call" :size="16" />{{ t('calls.dial') }}</UiButton>
            </div>

            <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
              <NuxtLink :to="`/orders/${current.order?.id}`" class="font-semibold text-indigo hover:underline" dir="ltr">#{{ orderNo(current.order?.number ?? '') }}</NuxtLink>
              <UiChip :tone="reasonTone(current)">{{ reasonText(current) }}</UiChip>
              <UiChip v-if="current.order?.risk_score != null" :tone="({ high: 'bad', medium: 'warn', low: 'mute' } as const)[riskLevel(current.order.risk_score, riskLine)]">{{ t('calls.risk', { n: current.order.risk_score }) }}</UiChip>
              <UiChip v-if="governorates.nameOf(current.order?.governorate)" tone="out">{{ governorates.nameOf(current.order?.governorate) }}</UiChip>
              <span class="ms-auto text-caption text-muted">{{ t('order.cod') }} <bdi class="font-semibold text-ink">{{ money(current.order?.cod_amount) }}</bdi></span>
            </p>
            <p v-if="current.last_outcome && te(`calls.last.${current.last_outcome}`)" class="text-caption text-muted">{{ t(`calls.last.${current.last_outcome}`) }}</p>

            <section class="@container" aria-labelledby="how">
              <h3 id="how" class="font-semibold">{{ t('calls.how') }} <span class="text-caption font-normal text-muted">{{ t('calls.howHint') }}</span></h3>
              <div class="mt-2 grid grid-cols-2 gap-2 @md:grid-cols-3">
                <button
                  v-for="(o, n) in OUTCOMES"
                  :key="o"
                  type="button"
                  class="ui-press flex min-h-11 items-center justify-between gap-1.5 rounded-control border bg-surface px-3 text-start font-medium @md:px-2.5 @md:whitespace-nowrap transition-colors duration-fast hover:bg-surface-hover disabled:opacity-55"
                  :class="o === 'confirmed' ? 'border-indigo text-indigo' : o === 'refused' || o === 'cancelled' ? 'border-outline text-danger' : 'border-outline text-ink'"
                  :disabled="!!busy"
                  :aria-busy="busy === `outcome:${o}` || undefined"
                  @click="outcome(current, o)"
                >
                  <span class="inline-flex items-center gap-1.5"><UiIcon v-if="o === 'confirmed'" name="check" :size="16" />{{ t(`calls.outcome.${o}`) }}</span>
                  <UiSpinner v-if="busy === `outcome:${o}`" :size="14" />
                  <UiKbd v-else class="max-lg:hidden">{{ n + 1 }}</UiKbd>
                </button>
              </div>
            </section>

            <div class="grid gap-3 md:grid-cols-[14rem_minmax(0,1fr)]">
              <div class="flex flex-col gap-1.5">
                <!-- the kit has no date-and-time field: a native one, with the kit's field look -->
                <label for="callback-at" class="font-medium">{{ t('calls.callbackAt') }}</label>
                <input id="callback-at" ref="callbackField" v-model="callbackAt" type="datetime-local" :min="minCallback" dir="ltr" class="h-9 rounded-control border bg-surface px-3 text-body text-ink outline-none focus:border-indigo" :class="askCallback && !callbackAt ? 'border-danger' : 'border-line-strong'" :aria-invalid="(askCallback && !callbackAt) || undefined" aria-describedby="callback-hint">
                <p id="callback-hint" class="text-caption" :class="askCallback && !callbackAt ? 'text-danger' : 'text-muted'" :role="askCallback && !callbackAt ? 'alert' : undefined">{{ askCallback && !callbackAt ? t('calls.callbackNeeded') : t('calls.callbackHint') }}</p>
              </div>
              <UiInput v-model="note" :label="t('calls.note')" :hint="t('calls.noteHint')" :placeholder="t('calls.notePlaceholder')" maxlength="500" />
            </div>
          </div>

          <UiBottomBar :label="t('calls.current')" phone-only>
            <UiButton size="lg" :loading="busy === 'dial'" :disabled="!!busy" @click="dial(current)"><UiIcon name="call" :size="18" />{{ t('calls.dialName', { name: isolate(name(current)) }) }}</UiButton>
          </UiBottomBar>
        </template>

        <div v-else class="m-auto flex max-w-sm flex-col items-center gap-3 px-gutter py-10 text-center">
          <UiSegmented v-model="scope" class="desk:hidden" :label="t('calls.queue')" :options="scopes" size="sm" />
          <p class="text-body text-muted">{{ data.due ? t('calls.waiting', { n: data.due }, data.due) : t('calls.none') }}</p>
          <UiButton size="lg" class="max-sm:w-full" :disabled="!data.due" :loading="busy === 'next'" @click="next"><UiIcon name="call" :size="18" />{{ t('calls.next') }}</UiButton>
        </div>
      </section>
    </div>

    <template v-if="current?.order?.id && allowed" #aside>
      <CallOrderPanel :order-id="current.order.id" :refresh-key="panelKey" :governorate="governorates.nameOf" @close="asideOpen = false" />
    </template>
  </UiFrame>
</template>
