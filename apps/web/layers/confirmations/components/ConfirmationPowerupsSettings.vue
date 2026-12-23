<script setup lang="ts">
import type { ConfirmationForm } from '../utils/rules'
import { quietHours, quietParts, scoreValue, withCurrent } from '../utils/rules'

/**
 * S14, the power-ups of the confirmation rules (#188, #190, #193, #198): risk actions, duplicate and fake checks, the
 * add-on offer and the call queue. Edits the page's form in place; a section shows only where its feature is on (the
 * quiet hours sit with the reminders, `part="ladder"`). Money is entered in pounds and kept in piastres. What a deposit
 * asks for and how it is paid is in Payments (S18).
 */
const form = defineModel<ConfirmationForm>({ required: true })
withDefaults(defineProps<{ readOnly: boolean; errors: Record<string, string>; part?: 'ladder' | 'rest' }>(), { part: 'rest' })
const { t, locale } = useI18n()
const { optIn: on } = useFeatures()
const session = useSessionStore()

const { data: teams } = useAsyncData(
  () => `teams:${session.workspaceId}:${on('call_queue')}`,
  async () => {
    if (!on('call_queue')) return []
    try {
      return (await call(useApi().GET('/team/teams', { params: inWorkspace() }))).data ?? []
    } catch {
      return []
    }
  },
  { default: () => [], watch: [() => session.workspaceId] },
)

const quiet = reactive({ from: '', to: '' })
watch(() => form.value.ladder.quiet_hours, (v) => { if (v !== quietHours(quiet.from, quiet.to)) [quiet.from, quiet.to] = quietParts(v) }, { immediate: true })
watch(quiet, () => { form.value.ladder.quiet_hours = quietHours(quiet.from, quiet.to) })
const halfQuiet = computed(() => !quiet.from !== !quiet.to)

const minutes = (m: number) => (m < 60 || m % 60 ? t(`rules.minutes.${pluralForm(m, locale.value)}`, { n: m }) : t(`rules.hours.${pluralForm(m / 60, locale.value)}`, { n: m / 60 }))
const hourOptions = computed(() => withCurrent([1, 6, 12, 24, 48, 72], form.value.checks.duplicate_window_hours).map((h) => ({ value: String(h), label: t(`rules.hours.${pluralForm(h, locale.value)}`, { n: h }) })))
const retryOptions = computed(() => withCurrent([15, 30, 60, 120, 240], form.value.calls.retry_minutes).map((m) => ({ value: String(m), label: minutes(m) })))
const attemptOptions = computed(() => withCurrent([1, 2, 3, 4, 5], form.value.calls.max_attempts).map((n) => ({ value: String(n), label: String(n) })))
const teamOptions = computed(() => {
  const list = teams.value.map((tm) => ({ value: tm.id ?? '', label: tm.name ?? '' }))
  const current = form.value.calls.team_id
  if (current && !list.some((o) => o.value === current)) list.push({ value: current, label: t('rulesPage.deletedTeam') })
  return [{ value: '', label: t('powerups.settings.calls.anyone') }, ...list]
})
const actionOptions = computed(() => (['flag', 'call', 'hold'] as const).map((a) => ({ value: a, label: t(`powerups.settings.checks.actions.${a}`) })))
const setAction = (v: string) => { form.value.checks.duplicate_action = v === 'call' || v === 'hold' ? v : 'flag' }

const offers = computed(() => form.value.upsell.offers ?? [])
const setOffers = (list: typeof offers.value) => { form.value.upsell = { enabled: list.length ? form.value.upsell.enabled : false, offers: list } }
const { currency } = useWorkspaceSettings()
const setPrice = (i: number, v: string) => { const o = offers.value[i]; if (o) o.price = Math.max(0, Math.round((Number(v) || 0) * minorPerUnit(currency.value))) }
const RISK = [['deposit_at', 'depositAt'], ['call_at', 'callAt'], ['hold_at', 'holdAt']] as const
</script>

<template>
  <template v-if="part === 'ladder'">
    <template v-if="on('confirmation_ladder')">
      <SettingsRow :label="t('powerups.settings.ladder.stopOnReply')" :hint="t('powerups.settings.ladder.stopOnReplyHint')" inline>
        <UiSwitch v-model="form.ladder.stop_on_reply" :label="t('powerups.settings.ladder.stopOnReply')" hide-label :disabled="readOnly" />
      </SettingsRow>
      <SettingsRow :label="t('rulesPage.quiet')" :hint="t('rulesPage.quietHint')" auto>
        <div class="w-full md:w-auto">
          <div class="flex items-center gap-2">
            <input v-model="quiet.from" type="time" :disabled="readOnly" :aria-label="t('powerups.settings.ladder.quietFrom')" :aria-invalid="halfQuiet && !quiet.from" class="h-9 min-w-0 flex-1 rounded-control border border-line-strong bg-surface px-2.5 text-body tabular-nums outline-none focus:border-indigo focus:shadow-focus disabled:bg-surface-sunken disabled:text-muted max-md:h-11 max-md:text-base">
            <span class="text-muted">{{ t('rulesPage.to') }}</span>
            <input v-model="quiet.to" type="time" :disabled="readOnly" :aria-label="t('powerups.settings.ladder.quietTo')" :aria-invalid="halfQuiet && !quiet.to" class="h-9 min-w-0 flex-1 rounded-control border border-line-strong bg-surface px-2.5 text-body tabular-nums outline-none focus:border-indigo focus:shadow-focus disabled:bg-surface-sunken disabled:text-muted max-md:h-11 max-md:text-base">
          </div>
          <p v-if="halfQuiet || errors['ladder.quiet_hours']" class="mt-1 text-caption" :class="halfQuiet ? 'text-warning' : 'text-danger'" role="status">{{ halfQuiet ? t('rulesPage.quietHalf') : errors['ladder.quiet_hours'] }}</p>
        </div>
      </SettingsRow>
    </template>
  </template>

  <template v-else>
    <SettingsCard v-if="on('risk_actions') && on('risk')" id="risk" :title="t('powerups.settings.risk.title')" :description="t('rulesPage.riskSub')">
      <template #actions><UiHelp :title="t('powerups.settings.risk.title')" :text="t('powerups.settings.risk.help')" :href="helpUrl('refusal-risk', locale)" /></template>
      <SettingsRow v-for="[k, label] in RISK" :key="k" :label="t(`powerups.settings.risk.${label}`)" :hint="t(`rulesPage.riskHint.${k}`)" auto>
        <UiInput
          :model-value="form.risk_actions[k] == null ? '' : String(form.risk_actions[k])" class="w-full md:w-28" type="number" inputmode="numeric" min="1" max="100" dir="ltr" hide-label
          :label="t(`powerups.settings.risk.${label}`)" :suffix="t('rulesPage.score')" :placeholder="t('rulesPage.off')" :error="errors[`risk_actions.${k}`]" :disabled="readOnly" @update:model-value="form.risk_actions[k] = scoreValue($event)"
        />
      </SettingsRow>
      <template #footer>
        <i18n-t keypath="rulesPage.riskNote" tag="p" scope="global">
          <template #payments><NuxtLink v-if="on('deposits')" to="/settings/payments#deposits" class="text-indigo hover:underline">{{ t('settingsNav.payments') }}</NuxtLink><template v-else>{{ t('settingsNav.payments') }}</template></template>
          <template #risk><NuxtLink to="/settings/risk" class="text-indigo hover:underline">{{ t('settingsNav.risk') }}</NuxtLink></template>
        </i18n-t>
      </template>
    </SettingsCard>

    <SettingsCard v-if="on('order_checks')" id="checks" :title="t('powerups.settings.checks.title')">
      <SettingsRow :label="t('powerups.settings.checks.enabled')" :hint="t('powerups.settings.checks.sub')" inline>
        <UiSwitch v-model="form.checks.enabled" :label="t('powerups.settings.checks.enabled')" hide-label :disabled="readOnly" />
      </SettingsRow>
      <SettingsRow :label="t('rulesPage.within')">
        <UiSelect :model-value="String(form.checks.duplicate_window_hours)" class="w-full" :label="t('rulesPage.within')" hide-label :options="hourOptions" :disabled="readOnly || !form.checks.enabled" @update:model-value="form.checks.duplicate_window_hours = Number($event)" />
      </SettingsRow>
      <SettingsRow :label="t('powerups.settings.checks.action')">
        <UiSelect :model-value="form.checks.duplicate_action ?? 'flag'" class="w-full" :label="t('powerups.settings.checks.action')" hide-label :options="actionOptions" :disabled="readOnly || !form.checks.enabled" @update:model-value="setAction" />
      </SettingsRow>
      <SettingsRow :label="t('powerups.settings.checks.sms')" :hint="t('powerups.settings.checks.smsHint')" inline>
        <UiSwitch v-model="form.checks.sms_fallback" :label="t('powerups.settings.checks.sms')" hide-label :disabled="readOnly" />
      </SettingsRow>
    </SettingsCard>

    <SettingsCard v-if="on('upsell')" id="after" :title="t('powerups.settings.upsell.title')">
      <SettingsRow :label="t('powerups.settings.upsell.enabled')" :hint="t('powerups.settings.upsell.sub')" inline>
        <UiSwitch v-model="form.upsell.enabled" :label="t('powerups.settings.upsell.enabled')" hide-label :disabled="readOnly || !offers.length" />
      </SettingsRow>
      <div v-for="(o, i) in offers" :key="i" class="flex items-start gap-2 px-4 py-3 max-md:flex-wrap" data-offer>
        <UiInput v-model="o.title" class="min-w-0 flex-2 max-md:basis-full" :label="t('powerups.settings.upsell.offerTitle')" :hide-label="i > 0" maxlength="60" dir="auto" :error="errors[`upsell.offers.${i}.title`]" :disabled="readOnly" />
        <UiInput :model-value="o.sku ?? ''" class="min-w-0 flex-1" :label="t('powerups.settings.upsell.sku')" :hide-label="i > 0" maxlength="64" dir="ltr" :disabled="readOnly" @update:model-value="o.sku = $event.trim() || null" />
        <UiInput :model-value="String(minorToMajor(o.price, currency))" class="min-w-0 flex-1" type="number" inputmode="decimal" min="0" dir="ltr" :label="t('powerups.settings.upsell.price', { currency: currencyLabel(currency, locale) })" :hide-label="i > 0" :error="errors[`upsell.offers.${i}.price`]" :disabled="readOnly" @update:model-value="setPrice(i, $event)" />
        <UiButton v-if="!readOnly" icon="trash" variant="ghost" :label="`${t('powerups.settings.upsell.remove')} ${o.title}`" :class="i === 0 ? 'mt-6' : ''" @click="setOffers(offers.filter((_, n) => n !== i))" />
      </div>
      <p v-if="errors['upsell.offers']" class="px-4 py-2 text-caption text-danger">{{ errors['upsell.offers'] }}</p>
      <div v-if="!readOnly" class="flex items-center gap-3 px-4 py-2.5">
        <UiButton size="sm" variant="secondary" :disabled="offers.length >= 3" @click="setOffers([...offers, { title: '', sku: null, price: 0 }])"><UiIcon name="plus" :size="14" />{{ t('powerups.settings.upsell.add') }}</UiButton>
        <span class="text-caption text-muted">{{ t('rulesPage.ofThree', { n: offers.length, max: 3 }) }}</span>
      </div>
    </SettingsCard>

    <SettingsCard v-if="on('call_queue')" id="calls" :title="t('powerups.settings.calls.title')" :description="t('powerups.settings.calls.sub')">
      <template #actions><UiHelp :title="t('calls.title')" :text="t('calls.help')" :href="helpUrl('call-queue', locale)" /></template>
      <SettingsRow :label="t('rulesPage.retry')">
        <UiSelect :model-value="String(form.calls.retry_minutes)" class="w-full" :label="t('rulesPage.retry')" hide-label :options="retryOptions" :disabled="readOnly" @update:model-value="form.calls.retry_minutes = Number($event)" />
      </SettingsRow>
      <SettingsRow :label="t('powerups.settings.calls.attempts')">
        <UiSelect :model-value="String(form.calls.max_attempts)" class="w-full" :label="t('powerups.settings.calls.attempts')" hide-label :options="attemptOptions" :disabled="readOnly" @update:model-value="form.calls.max_attempts = Number($event)" />
      </SettingsRow>
      <SettingsRow :label="t('powerups.settings.calls.team')">
        <UiSelect :model-value="form.calls.team_id ?? ''" class="w-full" :label="t('powerups.settings.calls.team')" hide-label :options="teamOptions" :error="errors['calls.team_id']" :disabled="readOnly" @update:model-value="form.calls.team_id = $event || null" />
      </SettingsRow>
    </SettingsCard>
  </template>
</template>
