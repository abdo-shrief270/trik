<script setup lang="ts">
import type { components } from '~/types/api'
import { isCallReason } from '../../utils/board'

/**
 * The call queue (#193), phone first: one big "next call" card (take it, dial with one tap, say how it went), then the
 * rest of the queue. A call is held by one agent at a time (the API locks it); phones are masked for people without
 * `contacts.pii.view`, and the number is handed out only to dial, to the agent holding the call.
 */
type Call = components['schemas']['Call']
type Outcome = 'no_answer' | 'wrong_number' | 'call_back' | 'confirmed' | 'cancelled' | 'refused'

const { t, te, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { optIn, pending: featuresPending } = useFeatures()
useHead({ title: () => `${t('calls.title')} · ${t('brand.name')}` })

const scope = ref<'due' | 'all' | 'mine'>('due')
const allowed = computed(() => optIn('call_queue') && can('confirmation.calls.work'))
const blocked = ref<string | null>(null)
const explain = (e: unknown) => t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')

const { data, status, refresh } = useAsyncData(
  () => `calls:${session.workspaceId}:${scope.value}`,
  async () => {
    if (!allowed.value) return { calls: [] as Call[], due: 0, open: 0 }
    try {
      const res = await call(useApi().GET('/calls', { params: { ...inWorkspace(), query: { scope: scope.value, per_page: 50 } } }))
      blocked.value = null
      return { calls: res.data ?? [], due: res.meta?.due ?? 0, open: res.meta?.open ?? 0 }
    } catch (e) {
      blocked.value = e instanceof ApiError && e.problem.code === 'not-in-call-team' ? t('calls.notInTeam') : explain(e)
      return { calls: [] as Call[], due: 0, open: 0 }
    }
  },
  { watch: [scope, allowed, () => session.workspaceId], default: () => ({ calls: [] as Call[], due: 0, open: 0 }) },
)

const soon = settle(() => refresh())
onRealtime((e) => (e.type === 'call.updated' || e.type === 'resync') && soon())

// The call this agent holds (the API hands one out at a time)
const current = computed(() => data.value.calls.find((c) => c.mine) ?? held.value)
const held = ref<Call | null>(null)
const busy = ref<string | null>(null)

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

const callbackAt = ref('')
const note = ref('')
const askCallback = ref(false)
async function outcome(c: Call, o: Outcome) {
  if (o === 'call_back' && !callbackAt.value) {
    askCallback.value = true
    return
  }
  const body: { outcome: Outcome; note?: string; callback_at?: string } = { outcome: o }
  if (note.value.trim()) body.note = note.value.trim()
  if (o === 'call_back') body.callback_at = new Date(callbackAt.value).toISOString()
  const res = await run(`outcome:${o}`, () => call(useApi().POST('/calls/{call}/outcome', { params: p(c.id!), body })))
  if (!res) return
  toast.success(t(`calls.done.${o}`))
  held.value = null
  note.value = ''
  callbackAt.value = ''
  askCallback.value = false
  await refresh()
}

const OUTCOMES: { id: Outcome; tone: 'primary' | 'secondary' | 'danger' }[] = [
  { id: 'confirmed', tone: 'primary' },
  { id: 'no_answer', tone: 'secondary' },
  { id: 'call_back', tone: 'secondary' },
  { id: 'wrong_number', tone: 'secondary' },
  { id: 'cancelled', tone: 'secondary' },
  { id: 'refused', tone: 'danger' },
]
const scopes = computed(() => [
  { value: 'due', label: t('calls.scope.due'), count: data.value.due },
  { value: 'all', label: t('calls.scope.all'), count: data.value.open },
  { value: 'mine', label: t('calls.scope.mine') },
])
const reason = (c: Call) => (isCallReason(c.reason) ? t(`board.callReason.${c.reason}`) : t('board.stage.needs_call'))
const money = (m?: { amount: number; currency: string }) => formatMoney(m, locale.value)
// datetime-local works in local time: shift by the offset before cutting the ISO string
const minCallback = computed(() => new Date(Date.now() + 5 * 60_000 - new Date().getTimezoneOffset() * 60_000).toISOString().slice(0, 16))
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('calls.title')" :subtitle="t('calls.sub')" back-to="/confirmations">
      <template #actions>
        <UiHelp :title="t('calls.title')" :text="t('calls.help')" :href="helpUrl('call-queue', locale)" />
      </template>
    </UiPageHeader>

    <UiSkeleton v-if="!permsLoaded || featuresPending" class="mt-6 h-48 w-full !rounded-card" />
    <UiEmptyState v-else-if="!allowed" class="mt-6" icon="phone" :title="t('calls.off.title')" :body="t('calls.off.body')" />
    <p v-else-if="blocked" role="alert" class="mt-6 rounded-xl bg-danger-bg px-4 py-3 text-danger">{{ blocked }}</p>

    <template v-else>
      <!-- The call in hand -->
      <section class="mt-6 rounded-card border border-line bg-surface p-4 sm:p-6" :aria-label="t('calls.current')">
        <template v-if="current">
          <div class="flex flex-wrap items-start gap-3">
            <div class="min-w-0 flex-1">
              <p class="text-caption text-muted">{{ reason(current) }} · {{ t('calls.attempts', { n: current.attempts ?? 0 }) }}</p>
              <p class="mt-1 truncate text-xl font-bold"><bdi>{{ current.order?.customer_name || formatPhone(current.order?.phone) }}</bdi></p>
              <p class="text-body text-muted" dir="ltr">{{ formatPhone(current.order?.phone) }}</p>
              <p class="mt-2 text-body">
                <NuxtLink :to="`/orders/${current.order?.id}`" class="font-semibold text-indigo hover:underline" dir="ltr">#{{ orderNo(current.order?.number ?? '') }}</NuxtLink>
                · <bdi class="tabular-nums" dir="ltr">{{ money(current.order?.cod_amount) }}</bdi>
                <span v-if="current.order?.risk_score != null"> · {{ t('calls.risk', { n: current.order.risk_score }) }}</span>
              </p>
            </div>
            <UiButton size="lg" class="max-sm:w-full" :loading="busy === 'dial'" @click="dial(current)"><UiIcon name="phone" :size="20" />{{ t('calls.dial') }}</UiButton>
          </div>

          <div class="mt-5 grid grid-cols-2 gap-2 sm:grid-cols-3">
            <UiButton v-for="o in OUTCOMES" :key="o.id" :variant="o.tone" :loading="busy === `outcome:${o.id}`" :disabled="!!busy" @click="outcome(current, o.id)">{{ t(`calls.outcome.${o.id}`) }}</UiButton>
          </div>
          <div v-if="askCallback" class="mt-4 flex flex-col gap-1.5">
            <!-- the UI kit has no date-and-time field yet: a native one, styled like the kit's inputs -->
            <label for="callback-at" class="text-sm font-semibold">{{ t('calls.callbackAt') }}</label>
            <input id="callback-at" v-model="callbackAt" type="datetime-local" :min="minCallback" required dir="ltr" class="h-11 rounded-lg border border-line bg-white px-3.5 text-[15px] outline-none focus:border-indigo">
          </div>
          <div class="mt-4"><UiInput v-model="note" :label="t('calls.note')" :hint="t('calls.noteHint')" /></div>
          <div class="mt-3 flex justify-end"><UiButton variant="ghost" size="sm" :disabled="!!busy" @click="letGo(current)">{{ t('calls.release') }}</UiButton></div>
        </template>
        <div v-else class="flex flex-col items-center gap-3 py-4 text-center">
          <p class="text-body text-muted">{{ data.due ? t('calls.waiting', { n: data.due }) : t('calls.none') }}</p>
          <UiButton size="lg" class="max-sm:w-full" :disabled="!data.due" :loading="busy === 'next'" @click="next"><UiIcon name="phone" :size="20" />{{ t('calls.next') }}</UiButton>
        </div>
      </section>

      <!-- The queue -->
      <section class="mt-6" :aria-label="t('calls.queue')">
        <UiSegmented v-model="scope" :label="t('calls.queue')" :options="scopes" size="sm" />
        <UiSkeleton v-if="status === 'pending' && !data.calls.length" class="mt-4 h-32 w-full !rounded-card" />
        <p v-else-if="!data.calls.length" class="mt-4 text-body text-muted">{{ t('calls.listEmpty') }}</p>
        <ul v-else class="mt-4 divide-y divide-line rounded-card border border-line bg-surface">
          <li v-for="c in data.calls" :key="c.id" class="flex flex-wrap items-center gap-3 px-4 py-3">
            <div class="min-w-0 flex-1">
              <p class="truncate font-medium"><bdi>{{ c.order?.customer_name || formatPhone(c.order?.phone) }}</bdi> <span class="text-caption text-muted" dir="ltr">#{{ orderNo(c.order?.number ?? '') }}</span></p>
              <p class="text-caption text-muted">{{ reason(c) }} · <bdi dir="ltr">{{ money(c.order?.cod_amount) }}</bdi><template v-if="c.last_outcome && te(`calls.last.${c.last_outcome}`)"> · {{ t(`calls.last.${c.last_outcome}`) }}</template></p>
            </div>
            <UiBadge v-if="c.status === 'claimed'" :tone="c.mine ? 'indigo' : 'neutral'">{{ c.mine ? t('calls.yours') : t('calls.taken') }}</UiBadge>
            <UiButton v-else-if="!current" size="sm" variant="secondary" :loading="busy === `claim:${c.id}`" @click="claim(c)">{{ t('calls.take') }}</UiButton>
          </li>
        </ul>
      </section>
    </template>
  </UiPage>
</template>
