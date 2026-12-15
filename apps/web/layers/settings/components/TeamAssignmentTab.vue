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
const props = defineProps<{ rules: Rules; canManage: boolean; save: (body: RulesUpdate) => Promise<boolean> }>()
const emit = defineEmits<{ panel: [] }>()
const { t } = useI18n()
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
const initial = ref('')
watch(() => props.rules, (r) => {
  apply(r)
  initial.value = JSON.stringify(body())
}, { immediate: true })
const dirty = computed(() => JSON.stringify(body()) !== initial.value)

const saving = ref(false)
async function submit() {
  if (!valid.value || saving.value) {
    await nextTick()
    focusFirstInvalid()
    return
  }
  saving.value = true
  try {
    await props.save(body())
  } finally {
    saving.value = false
  }
}
const units = computed(() => [{ value: 'minutes', label: t('teamHours.units.minutes') }, { value: 'hours', label: t('teamHours.units.hours') }])
</script>

<template>
  <form class="space-y-6" novalidate @submit.prevent="submit">
    <UiCard :title="t('teamHours.assignment.title')" :description="t('teamHours.assignment.sub')">
      <fieldset :disabled="!canManage" class="space-y-2">
        <legend class="sr-only">{{ t('teamHours.assignment.method') }}</legend>
        <label
          v-for="s in STRATEGIES"
          :key="s"
          class="flex cursor-pointer items-start gap-3 rounded-card border p-4 transition-colors duration-fast has-[:disabled]:cursor-not-allowed has-[:focus-visible]:shadow-focus"
          :class="strategy === s ? 'border-indigo bg-indigo-soft/50' : 'border-line hover:bg-paper'"
          :data-strategy="s"
        >
          <input v-model="strategy" type="radio" name="strategy" :value="s" class="mt-1 size-4 accent-indigo">
          <span class="min-w-0">
            <span class="block font-semibold">{{ t(`teamHours.assignment.${s}.label`) }}</span>
            <span class="mt-0.5 block text-caption text-muted">{{ t(`teamHours.assignment.${s}.hint`) }}</span>
          </span>
        </label>
      </fieldset>
      <div v-if="strategy !== 'off'" class="mt-5 space-y-4">
        <UiAlert tone="info">
          {{ t('teamHours.assignment.who') }}
          <template #action><UiButton variant="secondary" size="sm" @click="emit('panel')">{{ t('teamHours.assignment.openPanel') }}</UiButton></template>
        </UiAlert>
        <UiInput
          v-model="defaultCapacity"
          class="max-w-xs"
          inputmode="numeric"
          dir="ltr"
          data-default-capacity
          :label="t('teamHours.assignment.capacity.label')"
          :hint="t('teamHours.assignment.capacity.hint')"
          :placeholder="t('teamHours.panel.noLimit')"
          :disabled="!canManage"
          :error="issues.capacity ? t('teamHours.panel.capacityError') : undefined"
        />
        <UiSwitch v-model="reassignOffline" :label="t('teamHours.assignment.reassignOffline')" :description="t('teamHours.assignment.reassignOfflineHint')" :disabled="!canManage" />
        <UiSwitch v-if="reassignOffline" v-model="reassignManual" :label="t('teamHours.assignment.reassignManual')" :description="t('teamHours.assignment.reassignManualHint')" :disabled="!canManage" />
      </div>
    </UiCard>

    <UiCard :title="t('teamHours.away.title')" :description="t('teamHours.away.sub')">
      <UiSwitch v-model="autoAway" :label="t('teamHours.away.enable')" :description="t('teamHours.away.enableHint')" :disabled="!canManage" />
      <UiInput
        v-if="autoAway"
        v-model="awayMinutes"
        class="mt-4 max-w-xs"
        inputmode="numeric"
        dir="ltr"
        :label="t('teamHours.away.minutes')"
        :hint="t('teamHours.away.minutesHint')"
        :suffix="t('teamHours.units.minutes')"
        :disabled="!canManage"
        :error="issues.away ? t('teamHours.away.error') : undefined"
      />
    </UiCard>

    <UiCard :title="t('teamHours.targets.title')" :description="t('teamHours.targets.sub')">
      <template #help><UiHelp :title="t('help.responseTargets.title')" :text="t('help.responseTargets.body')" :href="helpUrl('response-targets', $i18n.locale)" /></template>
      <div class="space-y-5">
        <section v-for="x in [{ id: 'first' as const, model: first, issue: issues.first }, { id: 'next' as const, model: next, issue: issues.next }]" :key="x.id" :data-target="x.id">
          <UiSwitch v-model="x.model.on" :label="t(`teamHours.targets.${x.id}.label`)" :description="t(`teamHours.targets.${x.id}.hint`)" :disabled="!canManage" />
          <div v-if="x.model.on" class="mt-3 flex max-w-sm items-start gap-2">
            <UiInput v-model="x.model.value" class="min-w-0 flex-1" inputmode="numeric" dir="ltr" :label="t('teamHours.targets.within')" :disabled="!canManage" :error="x.issue ? t('teamHours.targets.error') : undefined" />
            <UiSelect v-model="x.model.unit" class="w-32 shrink-0" :label="t('teamHours.targets.unit')" :options="units" :disabled="!canManage" />
          </div>
        </section>
        <UiSwitch
          v-if="first.on || next.on"
          v-model="businessHours"
          :label="t('teamHours.targets.businessHours')"
          :description="t(rules.hours.enabled ? 'teamHours.targets.businessHoursHint' : 'teamHours.targets.businessHoursOff')"
          :disabled="!canManage"
        />
        <p class="text-caption text-muted">{{ t('teamHours.targets.note') }}</p>
      </div>
    </UiCard>

    <div v-if="canManage" class="flex items-center justify-end gap-3">
      <UiButton type="submit" :loading="saving" :disabled="!dirty" data-save="assignment">{{ t('teamHours.save') }}</UiButton>
    </div>
    <p v-else class="text-sm text-muted">{{ t('teamHours.readOnly') }}</p>
  </form>
</template>
