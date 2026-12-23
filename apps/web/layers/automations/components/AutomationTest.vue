<script setup lang="ts">
import type { components } from '~/types/api'
import { formatUsd, formatLocalEstimate } from '../../analytics/utils/reports'
import type { ChipTone } from '../../ui/utils/kit'
import { automationError, codeKey } from '../utils/automations'
import { findStep, type Flow, type StepType, type TriggerType } from '../utils/flow'

/**
 * Test run (W42): what the automation would do for one real customer, as of now. Nothing is sent, written or called: the
 * API plans each step (the window, consent, templates, the budget) and prices it.
 */
type Result = components['schemas']['AutomationTestRun']
type Contact = { id: string; name?: string | null; phone?: string }
const props = defineProps<{ id: string; draft: Flow; published: Flow | null; version: number | null; trigger: TriggerType | null }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { stepTitle, conditionText, num } = useAutomationText()

// ---- who, and which order -------------------------------------------------------------------------------------------
const q = ref('')
const contact = ref<Contact | null>(null)
const found = ref<Contact[] | null>(null)
const searching = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let asked = 0
watch(q, (v) => {
  clearTimeout(timer)
  found.value = null
  const text = v.trim()
  if (contact.value || text.length < 2) return void (searching.value = false)
  searching.value = true
  const mine = ++asked
  timer = setTimeout(async () => {
    try {
      const rows = (await call(useApi().GET('/contacts', { params: { ...inWorkspace(), query: { q: toWesternDigits(text), per_page: 6 } } }))).data ?? []
      if (mine === asked) found.value = rows.map((c) => ({ id: c.id!, name: c.name, phone: c.phone }))
    } catch {
      if (mine === asked) found.value = []
    } finally {
      if (mine === asked) searching.value = false
    }
  }, 300)
})
onBeforeUnmount(() => clearTimeout(timer))
const nameOf = (c: Contact) => c.name || shownPhone(c.phone, formatPhone)
const orders = ref<{ value: string; label: string }[]>([])
const order = ref('')
async function choose(c: Contact) {
  contact.value = c
  found.value = null
  result.value = null
  orders.value = []
  order.value = ''
  if (!props.trigger?.startsWith('order_') || !can('orders.orders.view')) return
  try {
    const rows = (await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { contact_id: c.id, per_page: 10 } } }))).data ?? []
    if (contact.value?.id !== c.id) return
    orders.value = rows.map((o) => ({ value: o.id, label: `#${orderNo(o.number)} · ${formatMoney(o.total, locale.value)}` }))
    order.value = orders.value[0]?.value ?? ''
  } catch { /* the test runs without an order, and says what is missing */ }
}
function clear() {
  contact.value = null
  q.value = ''
  result.value = null
}
const keyword = ref('')

// ---- the test ------------------------------------------------------------------------------------------------------
const source = ref<'draft' | 'published'>(props.published ? 'published' : 'draft')
const result = ref<Result | null>(null)
const tested = ref<Flow | null>(null)
const busy = ref(false)
const failure = ref<string | null>(null)
watch(() => props.id, () => { clear(); failure.value = null; source.value = props.published ? 'published' : 'draft' })
watch([source, order], () => (result.value = null))
async function run() {
  if (!contact.value) return void (failure.value = t('automations.test.pickFirst'))
  if (busy.value) return
  busy.value = true
  failure.value = null
  try {
    const flow = source.value === 'published' ? props.published : props.draft
    result.value = (await call(useApi().POST('/automations/{automation}/test', {
      params: { ...inWorkspace(), path: { automation: props.id } },
      body: { contact_id: contact.value.id, source: source.value, ...(order.value ? { order_id: order.value } : {}), ...(props.trigger === 'keyword' && keyword.value.trim() ? { keyword: keyword.value.trim() } : {}) },
    }))).data
    tested.value = flow
  } catch (e) {
    result.value = null
    failure.value = t(e instanceof ApiError ? automationError(e.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}
const TONE: Record<string, ChipTone> = { send: 'ok', wait: 'mute', branch: 'info', skipped: 'warn', failed: 'bad', stop: 'mute' }
const WOULD = ['send', 'wait', 'branch', 'tag', 'untag', 'assign', 'handoff', 'set_field', 'note', 'webhook', 'stop', 'skipped', 'failed']
function line(s: Result['steps'][number]) {
  const own = findStep(tested.value ?? { steps: [] }, s.step_id)
  const yes = s.would === 'branch' ? !!s.detail?.result : null
  const cost = s.cost_micros ? formatUsd(s.cost_micros, locale.value) : s.would === 'send' ? t('automations.test.free') : ''
  const body = typeof s.detail?.text === 'string' ? s.detail.text : ''
  return {
    title: own ? stepTitle(own) : t(`automations.steps.${s.type as StepType}.title`),
    chip: yes === null ? t(`automations.test.would.${WOULD.includes(s.would) ? s.would : 'other'}`) : t(yes ? 'automations.yes' : 'automations.no'),
    tone: TONE[s.would] ?? 'mute', note: [s.code ? t(codeKey(s.code)) : '', body, cost].filter(Boolean).join(' · '),
  }
}
</script>

<template>
  <section id="test" class="rounded-card border border-line bg-surface p-4" aria-labelledby="automation-test">
    <header class="flex items-center justify-between gap-3">
      <h2 id="automation-test" tabindex="-1" class="text-title font-semibold outline-none">{{ t('automations.test.title') }}</h2>
      <UiChip>{{ t('automations.test.nothing') }}</UiChip>
    </header>
    <p v-if="!can('contacts.contacts.view')" class="mt-2 text-muted">{{ t('automations.test.noCustomers') }}</p>
    <form v-else class="mt-3 flex flex-col gap-3" novalidate @submit.prevent="run">
      <div class="grid gap-3 md:grid-cols-2">
        <div>
          <div v-if="contact">
            <p class="mb-1.5 font-medium">{{ t('automations.test.customer') }}</p>
            <p class="flex min-h-9 items-center justify-between gap-2 rounded-control border border-line-strong ps-3 pe-1"><bdi class="min-w-0 truncate">{{ nameOf(contact) }}</bdi><UiButton icon="x" :label="t('automations.test.other')" variant="ghost" size="sm" @click="clear" /></p>
          </div>
          <UiInput v-else v-model="q" :label="t('automations.test.customer')" :placeholder="t('automations.test.search')" dir="auto" autocomplete="off" />
          <p v-if="searching" class="mt-1 text-caption text-muted" role="status">{{ t('ui.loading') }}</p>
          <ul v-else-if="found && !contact" class="mt-1 rounded-card border border-line p-1" :aria-label="t('automations.test.customer')">
            <li v-for="c in found" :key="c.id"><button type="button" class="flex w-full items-center justify-between gap-2 rounded-control px-2 py-1.5 text-start hover:bg-surface-hover" @click="choose(c)"><bdi class="min-w-0 truncate">{{ nameOf(c) }}</bdi><span class="shrink-0 text-caption text-muted" dir="ltr">{{ shownPhone(c.phone, formatPhone) }}</span></button></li>
            <li v-if="!found.length" class="px-2 py-1.5 text-muted">{{ t('automations.test.none') }}</li>
          </ul>
        </div>
        <UiSelect v-if="orders.length" v-model="order" :label="t('automations.test.order')" :options="orders" />
        <UiInput v-if="trigger === 'keyword'" v-model="keyword" :label="t('automations.test.keyword')" :maxlength="100" dir="auto" autocomplete="off" />
      </div>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <UiSegmented v-if="published" v-model="source" size="sm" :label="t('automations.test.which')" :options="[{ value: 'draft', label: t('automations.status.draft') }, { value: 'published', label: t('automations.test.published', { v: `v${version}` }) }]" />
        <UiButton type="submit" variant="secondary" size="sm" class="ms-auto" :loading="busy" :disabled="session.suspended"><UiIcon name="flask" :size="14" />{{ t('automations.test.run') }}</UiButton>
      </div>
    </form>
    <UiAlert v-if="failure" tone="danger" class="mt-3" live="assertive">{{ failure }}</UiAlert>

    <div v-if="result" class="mt-3" role="status">
      <UiAlert :tone="result.entered ? 'success' : 'warning'">{{ t(result.blocked ? 'automations.test.blocked' : result.entered ? 'automations.test.enters' : 'automations.test.not', { name: contact ? nameOf(contact) : '' }) }}</UiAlert>
      <ul v-if="result.conditions.length" class="mt-2 flex flex-col gap-1 text-caption">
        <li v-for="(c, i) in result.conditions" :key="i" class="flex items-start gap-2"><UiIcon :name="c.holds ? 'check' : 'x'" :size="14" class="mt-0.5" :class="c.holds ? 'text-success' : 'text-danger'" :label="t(c.holds ? 'automations.yes' : 'automations.no')" /><span class="block first-letter:uppercase">{{ conditionText(c.condition) }}</span></li>
      </ul>
      <ol class="mt-1">
        <li v-for="(s, i) in result.steps" :key="s.step_id" class="flex items-start gap-3 border-b border-line-soft py-2.5 last:border-b-0">
          <span class="w-4 shrink-0 text-end text-caption text-muted">{{ num(i + 1) }}</span>
          <span class="min-w-0 flex-1"><span class="block font-medium break-words">{{ line(s).title }}</span><span v-if="line(s).note" class="block text-caption break-words text-muted" dir="auto">{{ line(s).note }}</span></span>
          <UiChip :tone="line(s).tone">{{ line(s).chip }}</UiChip>
        </li>
      </ol>
      <p v-if="result.steps.length" class="mt-1 flex items-baseline justify-between gap-3 border-t border-line pt-2.5"><span class="text-muted">{{ t('campaigns.cost.title') }}</span><span><strong class="font-semibold"><bdi>{{ formatUsd(result.cost_micros, locale) }}</bdi></strong> <span v-if="result.cost_egp.amount_minor" class="text-caption text-muted">· {{ t('campaigns.results.about', { amount: formatLocalEstimate(result.cost_egp as never, locale) }) }}</span></span></p>
    </div>
  </section>
</template>
