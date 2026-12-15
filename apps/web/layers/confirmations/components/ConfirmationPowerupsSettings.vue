<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * Settings › Confirmation, the power-ups (#188, #190–#194, #198): the ladder's quiet hours and stop-on-reply, risk
 * actions, deposits, duplicate and fake checks, upsell offers and the call queue. Edits the page's form in place; each
 * section shows only where Trik turned its feature on. Money is entered in pounds and kept in piastres.
 */
type Settings = components['schemas']['ConfirmationSettings']

const form = defineModel<Settings>({ required: true })
defineProps<{ readOnly: boolean; errors: Record<string, string> }>()
const { t, locale } = useI18n()
const { optIn } = useFeatures()
const session = useSessionStore()

const on = (f: string) => optIn(f)
const { data: teams } = useAsyncData(
  () => `teams:${session.workspaceId}`,
  async () => {
    if (!on('call_queue')) return []
    try {
      return (await call(useApi().GET('/team/teams', { params: inWorkspace() }))).data ?? []
    } catch {
      return []
    }
  },
  { default: () => [] },
)

// The sections the API always returns (its defaults); filled here too so the form never reads undefined.
function ensure(f: Settings) {
  f.ladder ??= { quiet_hours: null, stop_on_reply: true }
  f.risk_actions ??= { deposit_at: null, call_at: null, hold_at: null }
  f.deposits ??= { mode: 'percent', value: 20, methods: ['manual'], instructions: null, expiry_hours: 24 }
  f.checks ??= { enabled: false, duplicate_window_hours: 24, duplicate_action: 'flag', sms_fallback: false }
  f.upsell ??= { enabled: false, offers: [] }
  f.upsell.offers ??= []
  f.calls ??= { retry_minutes: 30, max_attempts: 3, team_id: null }
}
watch(form, (f) => ensure(f), { immediate: true })
const ladder = computed(() => form.value.ladder!)
const risk = computed(() => form.value.risk_actions!)
const deposits = computed(() => form.value.deposits!)
const checks = computed(() => form.value.checks!)
const upsell = computed(() => form.value.upsell!)
const calls = computed(() => form.value.calls!)

// "22:00-09:00" ⇄ two time fields; empty means no quiet hours
const quietFrom = computed({ get: () => ladder.value.quiet_hours?.split('-')[0] ?? '', set: (v: string) => setQuiet(v, quietTo.value) })
const quietTo = computed({ get: () => ladder.value.quiet_hours?.split('-')[1] ?? '', set: (v: string) => setQuiet(quietFrom.value, v) })
function setQuiet(from: string, to: string) {
  ladder.value.quiet_hours = from && to ? `${from}-${to}` : null
}

// A threshold field: empty is off
const threshold = (k: 'deposit_at' | 'call_at' | 'hold_at') => computed({
  get: () => (risk.value[k] == null ? '' : String(risk.value[k])),
  set: (v: string) => (risk.value[k] = v.trim() === '' ? null : Math.max(1, Math.min(100, Math.round(Number(v)) || 1))),
})
const depositAt = threshold('deposit_at')
const callAt = threshold('call_at')
const holdAt = threshold('hold_at')

const depositMode = computed({ get: () => deposits.value.mode, set: (v: string) => (deposits.value.mode = v === 'fixed' ? 'fixed' : 'percent') })
// percent as typed; a fixed amount in pounds (piastres in the API)
const depositValue = computed({
  get: () => String(deposits.value.mode === 'fixed' ? deposits.value.value / 100 : deposits.value.value),
  set: (v: string) => (deposits.value.value = Math.max(1, Math.round((Number(v) || 0) * (deposits.value.mode === 'fixed' ? 100 : 1)))),
})
const linkMethod = computed({
  get: () => deposits.value.methods.includes('link'),
  set: (v: boolean) => (deposits.value.methods = v ? ['manual', 'link'] : ['manual']),
})
const instructions = computed({ get: () => deposits.value.instructions ?? '', set: (v: string) => (deposits.value.instructions = v.trim() ? v : null) })
const expiry = computed({ get: () => String(deposits.value.expiry_hours), set: (v: string) => (deposits.value.expiry_hours = Number(v)) })

const windowHours = computed({ get: () => String(checks.value.duplicate_window_hours), set: (v: string) => (checks.value.duplicate_window_hours = Number(v)) })
const dupAction = computed({ get: () => checks.value.duplicate_action, set: (v: string) => (checks.value.duplicate_action = (['flag', 'call', 'hold'].includes(v) ? v : 'flag') as 'flag' | 'call' | 'hold') })

const offers = computed(() => upsell.value.offers!)
function addOffer() {
  if (offers.value.length < 3) offers.value.push({ title: '', sku: null, price: 0 })
}
const pounds = (price: number) => String(price / 100)
function setPrice(i: number, v: string) {
  const offer = offers.value[i]
  if (offer) offer.price = Math.max(0, Math.round((Number(v) || 0) * 100))
}

const retry = computed({ get: () => String(calls.value.retry_minutes), set: (v: string) => (calls.value.retry_minutes = Number(v)) })
const attempts = computed({ get: () => String(calls.value.max_attempts), set: (v: string) => (calls.value.max_attempts = Number(v)) })
const team = computed({ get: () => calls.value.team_id ?? '', set: (v: string) => (calls.value.team_id = v || null) })
const teamOptions = computed(() => [{ value: '', label: t('powerups.settings.calls.anyone') }, ...teams.value.map((tm) => ({ value: tm.id ?? '', label: tm.name ?? '' }))])
const hourOptions = [1, 6, 12, 24, 48, 72].map((h) => ({ value: String(h), label: String(h) }))
const sectionClass = 'space-y-5 rounded-2xl border border-line bg-white p-6'
const inputClass = 'h-11 rounded-lg border border-line bg-white px-3.5 text-[15px] outline-none focus:border-indigo'
</script>

<template>
  <div class="space-y-6">
    <!-- The ladder (#194) -->
    <section v-if="on('confirmation_ladder')" :class="sectionClass">
      <div>
        <h2 class="flex items-center gap-1 text-lg font-bold">{{ t('powerups.settings.ladder.title') }}<UiHelp :title="t('powerups.settings.ladder.title')" :text="t('powerups.settings.ladder.help')" :href="helpUrl('confirmation-rules', locale)" /></h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('powerups.settings.ladder.sub') }}</p>
      </div>
      <UiSwitch v-model="ladder.stop_on_reply" :label="t('powerups.settings.ladder.stopOnReply')" :description="t('powerups.settings.ladder.stopOnReplyHint')" :disabled="readOnly" />
      <div class="grid gap-5 sm:grid-cols-2">
        <div class="flex flex-col gap-1.5"><label for="quiet-from" class="text-sm font-semibold">{{ t('powerups.settings.ladder.quietFrom') }}</label><input id="quiet-from" v-model="quietFrom" type="time" dir="ltr" :class="inputClass"></div>
        <div class="flex flex-col gap-1.5"><label for="quiet-to" class="text-sm font-semibold">{{ t('powerups.settings.ladder.quietTo') }}</label><input id="quiet-to" v-model="quietTo" type="time" dir="ltr" :class="inputClass"></div>
      </div>
      <p v-if="errors['ladder.quiet_hours']" class="text-[13px] text-danger">{{ errors['ladder.quiet_hours'] }}</p>
    </section>

    <!-- Risk actions (#190) -->
    <section v-if="on('risk_actions') && on('risk')" :class="sectionClass">
      <div>
        <h2 class="flex items-center gap-1 text-lg font-bold">{{ t('powerups.settings.risk.title') }}<UiHelp :title="t('powerups.settings.risk.title')" :text="t('powerups.settings.risk.help')" :href="helpUrl('refusal-risk', locale)" /></h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('powerups.settings.risk.sub') }}</p>
      </div>
      <div class="grid gap-5 sm:grid-cols-3">
        <UiInput v-model="depositAt" type="number" :label="t('powerups.settings.risk.depositAt')" :hint="t('powerups.settings.risk.blankOff')" :error="errors['risk_actions.deposit_at']" />
        <UiInput v-model="callAt" type="number" :label="t('powerups.settings.risk.callAt')" :hint="t('powerups.settings.risk.blankOff')" :error="errors['risk_actions.call_at']" />
        <UiInput v-model="holdAt" type="number" :label="t('powerups.settings.risk.holdAt')" :hint="t('powerups.settings.risk.blankOff')" :error="errors['risk_actions.hold_at']" />
      </div>
    </section>

    <!-- Deposits (#191, #192) -->
    <section v-if="on('deposits')" :class="sectionClass">
      <div>
        <h2 class="flex items-center gap-1 text-lg font-bold">{{ t('powerups.settings.deposits.title') }}<UiHelp :title="t('powerups.settings.deposits.title')" :text="t('powerups.deposit.help')" :href="helpUrl('confirmation-rules', locale)" /></h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('powerups.settings.deposits.sub') }}</p>
      </div>
      <div class="grid gap-5 sm:grid-cols-3">
        <UiSelect v-model="depositMode" :label="t('powerups.settings.deposits.mode')" :options="[{ value: 'percent', label: t('powerups.settings.deposits.percent') }, { value: 'fixed', label: t('powerups.settings.deposits.fixed') }]" />
        <UiInput v-model="depositValue" type="number" :label="deposits.mode === 'fixed' ? t('powerups.settings.deposits.amount') : t('powerups.settings.deposits.share')" :error="errors['deposits.value']" />
        <UiSelect v-model="expiry" :label="t('powerups.settings.deposits.expiry')" :options="hourOptions" />
      </div>
      <UiTextarea v-model="instructions" :label="t('powerups.settings.deposits.instructions')" :hint="t('powerups.settings.deposits.instructionsHint')" />
      <UiSwitch v-if="on('deposit_links')" v-model="linkMethod" :label="t('powerups.settings.deposits.links')" :description="t('powerups.settings.deposits.linksHint')" :disabled="readOnly" />
    </section>

    <!-- Duplicate and fake checks (#198) -->
    <section v-if="on('order_checks')" :class="sectionClass">
      <div>
        <h2 class="text-lg font-bold">{{ t('powerups.settings.checks.title') }}</h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('powerups.settings.checks.sub') }}</p>
      </div>
      <UiSwitch v-model="checks.enabled" :label="t('powerups.settings.checks.enabled')" :disabled="readOnly" />
      <div class="grid gap-5 sm:grid-cols-2">
        <UiSelect v-model="windowHours" :label="t('powerups.settings.checks.window')" :options="hourOptions" />
        <UiSelect v-model="dupAction" :label="t('powerups.settings.checks.action')" :options="(['flag', 'call', 'hold'] as const).map((a) => ({ value: a, label: t(`powerups.settings.checks.actions.${a}`) }))" />
      </div>
      <UiSwitch v-model="checks.sms_fallback" :label="t('powerups.settings.checks.sms')" :description="t('powerups.settings.checks.smsHint')" :disabled="readOnly" />
    </section>

    <!-- Upsell (#188) -->
    <section v-if="on('upsell')" :class="sectionClass">
      <div>
        <h2 class="text-lg font-bold">{{ t('powerups.settings.upsell.title') }}</h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('powerups.settings.upsell.sub') }}</p>
      </div>
      <UiSwitch v-model="upsell.enabled" :label="t('powerups.settings.upsell.enabled')" :disabled="readOnly || !offers.length" />
      <div v-for="(o, i) in offers" :key="i" class="grid gap-3 rounded-xl border border-line p-4 sm:grid-cols-[2fr_1fr_1fr_auto] sm:items-end">
        <UiInput v-model="o.title" :label="t('powerups.settings.upsell.offerTitle')" :error="errors[`upsell.offers.${i}.title`]" />
        <UiInput :model-value="o.sku ?? ''" :label="t('powerups.settings.upsell.sku')" @update:model-value="(v: string) => (o.sku = v.trim() || null)" />
        <UiInput :model-value="pounds(o.price)" type="number" :label="t('powerups.settings.upsell.price')" @update:model-value="(v: string) => setPrice(i, v)" />
        <UiButton icon="trash" :label="t('powerups.settings.upsell.remove')" variant="ghost" size="sm" @click="offers.splice(i, 1)" />
      </div>
      <p v-if="errors['upsell.offers']" class="text-[13px] text-danger">{{ errors['upsell.offers'] }}</p>
      <UiButton v-if="offers.length < 3" variant="secondary" size="sm" @click="addOffer"><UiIcon name="plus" :size="15" />{{ t('powerups.settings.upsell.add') }}</UiButton>
    </section>

    <!-- The call queue (#193) -->
    <section v-if="on('call_queue')" :class="sectionClass">
      <div>
        <h2 class="flex items-center gap-1 text-lg font-bold">{{ t('powerups.settings.calls.title') }}<UiHelp :title="t('calls.title')" :text="t('calls.help')" :href="helpUrl('call-queue', locale)" /></h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('powerups.settings.calls.sub') }}</p>
      </div>
      <div class="grid gap-5 sm:grid-cols-3">
        <UiSelect v-model="retry" :label="t('powerups.settings.calls.retry')" :options="[15, 30, 60, 120, 240].map((m) => ({ value: String(m), label: String(m) }))" />
        <UiSelect v-model="attempts" :label="t('powerups.settings.calls.attempts')" :options="[1, 2, 3, 4, 5].map((n) => ({ value: String(n), label: String(n) }))" />
        <UiSelect v-model="team" :label="t('powerups.settings.calls.team')" :options="teamOptions" :error="errors['calls.team_id']" />
      </div>
    </section>
  </div>
</template>
