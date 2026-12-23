<script setup lang="ts">
import type { components } from '~/types/api'
import { joinMinutes, splitMinutes, wholeNumber } from '../utils/teamHours'

type Rules = components['schemas']['InboxRules']
type RulesUpdate = components['schemas']['InboxRulesUpdate']
type Strategy = 'off' | 'round_robin' | 'least_busy'

/**
 * Settings › Team & hours › Assignment and targets: who gets a new conversation (#58), when an idle agent is marked
 * away (#86), and how fast a customer should hear from a person (#231).
 */
const props = defineProps<{ rules: Rules; canManage: boolean }>()
const { t, locale } = useI18n()
const STRATEGIES: readonly Strategy[] = ['off', 'round_robin', 'least_busy']

const strategy = ref<Strategy>('off')
const reassignOffline = ref(false)
const reassignManual = ref(false)
/** The most open conversations for an agent without a capacity of their own (#553); empty: no limit. */
const defaultCapacity = ref('')
const autoAway = ref(true)
const awayMinutes = ref('10')
const first = reactive<{ on: boolean; value: string; unit: 'minutes' | 'hours' }>({ on: false, value: '', unit: 'minutes' })
const next = reactive<{ on: boolean; value: string; unit: 'minutes' | 'hours' }>({ on: false, value: '', unit: 'minutes' })
const businessHours = ref(true)

function apply(r: Rules) {
  strategy.value = (r.assignment.strategy ?? 'off') as Strategy
  reassignOffline.value = !!r.assignment.reassign_offline
  reassignManual.value = !!r.assignment.reassign_manual
  defaultCapacity.value = r.assignment.default_capacity ? String(r.assignment.default_capacity) : ''
  autoAway.value = r.auto_away_minutes !== null
  awayMinutes.value = String(r.auto_away_minutes ?? 10)
  Object.assign(first, { on: !!r.response_targets.first_response_minutes, ...splitMinutes(r.response_targets.first_response_minutes) })
  Object.assign(next, { on: !!r.response_targets.next_response_minutes, ...splitMinutes(r.response_targets.next_response_minutes) })
  businessHours.value = r.response_targets.business_hours !== false
}
const capacityValue = computed(() => wholeNumber(defaultCapacity.value, 1, 1000))
const awayValue = computed(() => (autoAway.value ? wholeNumber(awayMinutes.value, 1, 240) : null))
const firstValue = computed(() => (first.on ? joinMinutes(first.value, first.unit) : null))
const nextValue = computed(() => (next.on ? joinMinutes(next.value, next.unit) : null))
const bad = (v: number | null | 'invalid', on: boolean) => on && (v === null || v === 'invalid')
const issues = computed(() => ({ capacity: capacityValue.value === 'invalid', away: bad(awayValue.value, autoAway.value), first: bad(firstValue.value, first.on), next: bad(nextValue.value, next.on) }))
const valid = computed(() => !issues.value.capacity && !issues.value.away && !issues.value.first && !issues.value.next)
const num = (v: number | null | 'invalid') => (typeof v === 'number' ? v : null)
const body = (): RulesUpdate => ({
  assignment: { strategy: strategy.value, reassign_offline: reassignOffline.value, reassign_manual: reassignOffline.value && reassignManual.value, default_capacity: num(capacityValue.value) },
  auto_away_minutes: num(awayValue.value),
  response_targets: { first_response_minutes: num(firstValue.value), next_response_minutes: num(nextValue.value), business_hours: businessHours.value },
})
const initial = ref<RulesUpdate>({})
function reset() {
  apply(props.rules)
  initial.value = body()
}
watch(() => props.rules, reset, { immediate: true })
// a field that is not a number yet counts as a change: it must not disappear with the save bar
const changes = computed(() => countNested(initial.value, body()) || (valid.value ? 0 : 1))
const strategies = computed(() => STRATEGIES.map((s) => ({ value: s, label: t(`teamHours.assignment.${s}.label`), hint: t(`teamHours.assignment.${s}.hint`) })))
/** Only the parts that were changed here (hours, messages, assignment…): somebody else may have changed another one. */
const patch = (): RulesUpdate => onlyChanges(initial.value as Record<string, unknown>, body() as Record<string, unknown>)
defineExpose({ changes, valid, patch, reset })
const units = computed(() => [{ value: 'minutes', label: t('teamHours.units.minutes') }, { value: 'hours', label: t('teamHours.units.hours') }])
</script>

<template>
  <div class="flex flex-col gap-4">
    <SettingsCard id="assignment" :title="t('teamHours.assignment.title')" :description="t('teamHours.assignment.sub')">
      <div class="p-4" data-strategies><SettingsChoice v-model="strategy" :label="t('teamHours.assignment.method')" :options="strategies" columns :disabled="!canManage" /></div>
      <template v-if="strategy !== 'off'">
        <p class="px-4 py-2.5 text-caption text-muted">{{ t('teamHours.assignment.who') }}</p>
        <SettingsRow :label="t('teamHours.assignment.capacity.label')" :hint="t('teamHours.assignment.capacity.hint')" auto>
          <UiInput v-model="defaultCapacity" class="md:w-36" inputmode="numeric" dir="ltr" data-default-capacity :label="t('teamHours.assignment.capacity.label')" hide-label :placeholder="t('teamHours.panel.noLimit')" :disabled="!canManage" :error="issues.capacity ? t('teamHours.panel.capacityError') : undefined" />
        </SettingsRow>
        <SettingsRow :label="t('teamHours.assignment.reassignOffline')" :hint="t('teamHours.assignment.reassignOfflineHint')" inline><UiSwitch v-model="reassignOffline" :label="t('teamHours.assignment.reassignOffline')" hide-label :disabled="!canManage" /></SettingsRow>
        <SettingsRow v-if="reassignOffline" class="bg-surface-page ps-8" :label="t('teamHours.assignment.reassignManual')" :hint="t('teamHours.assignment.reassignManualHint')" inline><UiSwitch v-model="reassignManual" :label="t('teamHours.assignment.reassignManual')" hide-label :disabled="!canManage" /></SettingsRow>
      </template>
      <SettingsRow :label="t('teamHours.away.enable')" :hint="t('teamHours.away.enableHint')" inline><UiSwitch v-model="autoAway" :label="t('teamHours.away.enable')" hide-label :disabled="!canManage" /></SettingsRow>
      <SettingsRow v-if="autoAway" :label="t('teamHours.away.minutes')" :hint="t('teamHours.away.minutesHint')" auto>
        <UiInput v-model="awayMinutes" class="md:w-36" inputmode="numeric" dir="ltr" :label="t('teamHours.away.minutes')" hide-label :suffix="t('teamHours.units.minutes')" :disabled="!canManage" :error="issues.away ? t('teamHours.away.error') : undefined" />
      </SettingsRow>
    </SettingsCard>

    <SettingsCard id="targets" :title="t('teamHours.targets.title')" :description="t('teamHours.targets.sub')">
      <template #actions><UiHelp :title="t('help.responseTargets.title')" :text="t('help.responseTargets.body')" :href="helpUrl('response-targets', locale)" /></template>
      <SettingsRow v-for="x in [{ id: 'first' as const, model: first, issue: issues.first }, { id: 'next' as const, model: next, issue: issues.next }]" :key="x.id" :label="t(`teamHours.targets.${x.id}.label`)" :hint="t(`teamHours.targets.${x.id}.hint`)" auto :data-target="x.id">
        <div class="flex items-start gap-2">
          <UiSwitch v-model="x.model.on" class="mt-1.5 max-md:mt-2.5" :label="t(`teamHours.targets.${x.id}.label`)" hide-label :disabled="!canManage" />
          <template v-if="x.model.on">
            <UiInput v-model="x.model.value" class="min-w-0 flex-1 md:w-24 md:flex-none" inputmode="numeric" dir="ltr" :label="`${t(`teamHours.targets.${x.id}.label`)}: ${t('teamHours.targets.within')}`" hide-label :disabled="!canManage" :error="x.issue ? t('teamHours.targets.error') : undefined" />
            <UiSelect v-model="x.model.unit" class="w-28 shrink-0" :label="t('teamHours.targets.unit')" hide-label :options="units" :disabled="!canManage" />
          </template>
        </div>
      </SettingsRow>
      <SettingsRow v-if="first.on || next.on" :label="t('teamHours.targets.businessHours')" :hint="t(rules.hours.enabled ? 'teamHours.targets.businessHoursHint' : 'teamHours.targets.businessHoursOff')" inline>
        <UiSwitch v-model="businessHours" :label="t('teamHours.targets.businessHours')" hide-label :disabled="!canManage" />
      </SettingsRow>
      <template #footer>{{ t('teamHours.targets.note') }}</template>
    </SettingsCard>
  </div>
</template>
