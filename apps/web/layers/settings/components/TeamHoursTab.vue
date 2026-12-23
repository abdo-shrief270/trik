<script setup lang="ts">
import type { components } from '~/types/api'
import { MAX_CLOSURES, cleanClosures, cleanWeek, closureErrors, closurePast, messageError, openNow, toWeek, weekEmpty, weekValid, wholeNumber, zoneNow, type Closure, type WeekHours } from '../utils/teamHours'

type Rules = components['schemas']['InboxRules']
type RulesUpdate = components['schemas']['InboxRulesUpdate']

/**
 * Settings › Team & hours › Hours and messages: the weekly working hours (#59), closures (holidays), and the
 * welcome and away messages (#132). Everything is off until someone turns it on: no hours means always open. The page
 * saves it together with the assignment (S5: one save bar), through what `defineExpose` gives.
 */
const props = defineProps<{ rules: Rules; canManage: boolean }>()
const emit = defineEmits<{ open: [boolean] }>()
const { t, locale } = useI18n()

const enabled = ref(false)
const week = ref<WeekHours>(toWeek(null))
const closures = ref<(Closure & { to: string; name: string })[]>([])
const welcome = reactive({ enabled: false, ar: '', en: '' })
const away = reactive({ enabled: false, ar: '', en: '' })
const cooldown = ref('12')
function apply(r: Rules) {
  enabled.value = !!r.hours.enabled
  week.value = toWeek(r.hours.days)
  closures.value = (r.hours.closures ?? []).map((c) => ({ from: c.from, to: c.to && c.to !== c.from ? c.to : '', name: c.name ?? '' }))
  Object.assign(welcome, { enabled: !!r.messages.welcome?.enabled, ar: r.messages.welcome?.text?.ar ?? '', en: r.messages.welcome?.text?.en ?? '' })
  Object.assign(away, { enabled: !!r.messages.away?.enabled, ar: r.messages.away?.text?.ar ?? '', en: r.messages.away?.text?.en ?? '' })
  cooldown.value = String(r.messages.cooldown_hours ?? 12)
}
const body = (): RulesUpdate => ({
  hours: { enabled: enabled.value, days: cleanWeek(week.value), closures: cleanClosures(closures.value.filter((c) => c.from)) },
  messages: {
    welcome: { enabled: welcome.enabled, text: { ar: welcome.ar.trim() || null, en: welcome.en.trim() || null } },
    away: { enabled: away.enabled, text: { ar: away.ar.trim() || null, en: away.en.trim() || null } },
    ...(typeof cooldownValue.value === 'number' ? { cooldown_hours: cooldownValue.value } : {}),
  },
})
const cooldownValue = computed(() => wholeNumber(cooldown.value, 1, 168))
const initial = ref<RulesUpdate>({})
function reset() {
  apply(props.rules)
  initial.value = body()
  tried.value = false
}
const tried = ref(false)
watch(() => props.rules, reset, { immediate: true })
const changes = computed(() => countNested(initial.value, body()))
const dirty = computed(() => changes.value > 0)

// The chip follows what is on screen, so the effect of an edit shows before saving; once saved, the API's answer.
const clock = useMinuteClock()
const openPreview = computed(() => (dirty.value ? openNow(enabled.value, week.value, closures.value.filter((c) => c.from), props.rules.timezone, new Date(clock.value)) : props.rules.open_now))
watch(openPreview, (v) => emit('open', v), { immediate: true })

const today = computed(() => zoneNow(props.rules.timezone, new Date(clock.value)).date)
const closureIssues = computed(() => closureErrors(closures.value))
const welcomeIssue = computed(() => messageError(welcome.enabled, welcome))
const awayIssue = computed(() => messageError(away.enabled, away))
const cooldownIssue = computed(() => cooldownValue.value === null || cooldownValue.value === 'invalid')
const valid = computed(() => (!enabled.value || (weekValid(week.value) && !weekEmpty(week.value))) && closureIssues.value.every((e) => !e) && !welcomeIssue.value && !awayIssue.value && !cooldownIssue.value)

function addClosure() {
  if (closures.value.length < MAX_CLOSURES) closures.value = [...closures.value, { from: today.value, to: '', name: '' }]
}
const removeClosure = (i: number) => (closures.value = closures.value.filter((_, j) => j !== i))

/** Only the parts that were changed here (hours, messages, assignment…): somebody else may have changed another one. */
const patch = (): RulesUpdate => onlyChanges(initial.value as Record<string, unknown>, body() as Record<string, unknown>)
defineExpose({ changes, valid, patch, reset, away, touch: () => { tried.value = true } })
const zone = computed(() => `${props.rules.timezone.replace(/_/g, ' ')} (${zoneOffsetLabel(props.rules.timezone)})`)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SettingsCard id="hours" :title="t('teamHours.hours.title')" :description="t('teamHours.hours.sub')">
      <SettingsRow :label="t('teamHours.hours.enable')" :hint="t('teamHours.hours.enableHint')" inline>
        <UiSwitch v-model="enabled" :label="t('teamHours.hours.enable')" hide-label :disabled="!canManage" data-hours-switch />
      </SettingsRow>
      <div v-if="!enabled" class="flex items-start gap-2.5 px-4 py-3 text-caption" data-always-open>
        <UiIcon name="clock" :size="16" class="mt-0.5 shrink-0 text-muted" />
        <div><p class="font-medium">{{ t('teamHours.hours.alwaysOpen') }}</p><p class="mt-0.5 text-muted">{{ t('teamHours.hours.alwaysOpenBody') }}</p></div>
      </div>
      <template v-else>
        <p class="px-4 py-2.5 text-caption text-muted">
          {{ t('teamHours.hours.zone') }} <bdi dir="ltr" class="font-medium text-ink">{{ zone }}</bdi>
          <span aria-hidden="true"> · </span>
          <NuxtLink to="/settings/workspace" class="text-indigo hover:underline">{{ t('teamHours.hours.zoneChange') }}</NuxtLink>
        </p>
        <HoursEditor v-model="week" plain :disabled="!canManage" />
        <UiAlert v-if="weekEmpty(week)" :tone="tried ? 'danger' : 'warning'" class="m-4" data-no-days>{{ t('teamHours.hours.noDays') }}</UiAlert>
      </template>
    </SettingsCard>

    <SettingsCard :title="t('teamHours.closures.title')" :description="t(!enabled && closures.length ? 'teamHours.closures.ignored' : 'teamHours.closures.sub')">
      <p v-if="!closures.length" class="px-4 py-3 text-caption text-muted">{{ t('teamHours.closures.empty') }}</p>
      <ul v-else class="divide-y divide-line-soft">
        <li v-for="(c, i) in closures" :key="i" class="grid items-start gap-3 px-4 py-3 md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_auto]" :class="closurePast(c, today) ? 'opacity-60' : ''" data-closure>
          <UiInput v-model="c.name" :label="t('teamHours.closures.name')" :placeholder="t('teamHours.closures.namePlaceholder')" :maxlength="80" dir="auto" :disabled="!canManage" :error="closureIssues[i] === 'name' ? t('teamHours.closures.errors.name') : undefined" />
          <UiDateField v-model="c.from" :label="t('teamHours.closures.from')" :disabled="!canManage" required :error="tried && closureIssues[i] === 'from' ? t('teamHours.closures.errors.from') : undefined" />
          <UiDateField v-model="c.to" :label="t('teamHours.closures.to')" :min="c.from || undefined" :disabled="!canManage" :hint="closureIssues[i] === 'order' ? undefined : t('teamHours.closures.toHint')" :error="closureIssues[i] === 'order' ? t('teamHours.closures.errors.order') : undefined" />
          <UiButton v-if="canManage" icon="trash" variant="ghost" class="md:mt-6" :label="t('teamHours.closures.remove', { name: c.name || c.from })" @click="removeClosure(i)" />
        </li>
      </ul>
      <div v-if="canManage && closures.length < MAX_CLOSURES" class="px-4 py-2.5"><UiButton variant="secondary" size="sm" data-add-closure @click="addClosure"><UiIcon name="plus" :size="14" />{{ t('teamHours.closures.add') }}</UiButton></div>
    </SettingsCard>

    <SettingsCard id="messages" :title="t('teamHours.messages.title')" :description="t('teamHours.messages.sub')">
      <template #actions><UiHelp :title="t('help.autoMessages.title')" :text="t('help.autoMessages.body')" :href="helpUrl('auto-messages', locale)" /></template>
      <div v-for="m in [{ id: 'welcome' as const, model: welcome, issue: welcomeIssue }, { id: 'away' as const, model: away, issue: awayIssue }]" :key="m.id" :data-message="m.id">
        <SettingsRow :label="t(`teamHours.messages.${m.id}.label`)" :hint="t(`teamHours.messages.${m.id}.hint`)" inline>
          <UiSwitch v-model="m.model.enabled" :label="t(`teamHours.messages.${m.id}.label`)" hide-label :disabled="!canManage" />
        </SettingsRow>
        <div v-if="m.model.enabled" class="grid gap-3 px-4 pb-3 md:grid-cols-2">
          <UiTextarea v-model="m.model.ar" :label="t('teamHours.messages.ar')" :rows="3" :maxlength="1000" dir="rtl" :disabled="!canManage" :placeholder="t(`teamHours.messages.${m.id}.sampleAr`)" :error="tried && m.issue === 'empty' ? t('teamHours.messages.errors.empty') : m.issue === 'long' ? t('teamHours.messages.errors.long') : undefined" />
          <UiTextarea v-model="m.model.en" :label="t('teamHours.messages.en')" :rows="3" :maxlength="1000" dir="ltr" :disabled="!canManage" :placeholder="t(`teamHours.messages.${m.id}.sampleEn`)" />
        </div>
        <UiAlert v-if="m.id === 'away' && m.model.enabled && !enabled" tone="warning" class="mx-4 mb-3">{{ t('teamHours.messages.away.needsHours') }}</UiAlert>
      </div>
      <SettingsRow v-if="welcome.enabled || away.enabled" :label="t('teamHours.messages.cooldown')" :hint="t('teamHours.messages.cooldownHint')" auto>
        <UiInput v-model="cooldown" class="md:w-36" inputmode="numeric" dir="ltr" :label="t('teamHours.messages.cooldown')" hide-label :suffix="t('teamHours.units.hours')" :disabled="!canManage" :error="cooldownIssue ? t('teamHours.messages.errors.cooldown') : undefined" />
      </SettingsRow>
      <template #footer>{{ t('teamHours.messages.note') }}</template>
    </SettingsCard>
  </div>
</template>
