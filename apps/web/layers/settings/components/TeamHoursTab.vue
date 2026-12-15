<script setup lang="ts">
import type { components } from '~/types/api'
import { MAX_CLOSURES, cleanClosures, cleanWeek, closureErrors, closurePast, messageError, openNow, toWeek, weekEmpty, weekValid, wholeNumber, zoneNow, type Closure, type WeekHours } from '../utils/teamHours'

type Rules = components['schemas']['InboxRules']
type RulesUpdate = components['schemas']['InboxRulesUpdate']

/**
 * Settings › Team & hours › Hours and messages: the weekly working hours (#59), closures (holidays), and the
 * welcome and away messages (#132). Everything is off until someone turns it on: no hours means always open.
 */
const props = defineProps<{ rules: Rules; canManage: boolean; save: (body: RulesUpdate) => Promise<boolean> }>()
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
const initial = ref('')
watch(() => props.rules, (r) => {
  apply(r)
  initial.value = JSON.stringify(body())
}, { immediate: true })
const dirty = computed(() => JSON.stringify(body()) !== initial.value)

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

const tried = ref(false)
const saving = ref(false)
async function submit() {
  tried.value = true
  if (!valid.value || saving.value) {
    await nextTick()
    focusFirstInvalid()
    return
  }
  saving.value = true
  try {
    if (await props.save(body())) tried.value = false
  } finally {
    saving.value = false
  }
}
const zone = computed(() => `${props.rules.timezone.replace(/_/g, ' ')} (${zoneOffsetLabel(props.rules.timezone)})`)
</script>

<template>
  <form class="space-y-6" novalidate @submit.prevent="submit">
    <UiCard :title="t('teamHours.hours.title')" :description="t('teamHours.hours.sub')">
      <UiSwitch v-model="enabled" :label="t('teamHours.hours.enable')" :description="t('teamHours.hours.enableHint')" :disabled="!canManage" data-hours-switch />
      <div v-if="!enabled" class="mt-5 flex items-start gap-3 rounded-card bg-paper p-4" data-always-open>
        <UiIcon name="clock" :size="20" class="mt-0.5 shrink-0 text-muted" />
        <div>
          <p class="font-semibold">{{ t('teamHours.hours.alwaysOpen') }}</p>
          <p class="mt-0.5 text-caption text-muted">{{ t('teamHours.hours.alwaysOpenBody') }}</p>
        </div>
      </div>
      <template v-else>
        <p class="mt-5 mb-3 text-caption text-muted">
          {{ t('teamHours.hours.zone') }} <bdi dir="ltr" class="font-medium text-ink">{{ zone }}</bdi>
          <span aria-hidden="true"> · </span>
          <NuxtLink to="/settings/workspace" class="font-semibold text-indigo hover:underline">{{ t('teamHours.hours.zoneChange') }}</NuxtLink>
        </p>
        <HoursEditor v-model="week" :disabled="!canManage" />
        <UiAlert v-if="weekEmpty(week)" :tone="tried ? 'danger' : 'warning'" class="mt-4" data-no-days>{{ t('teamHours.hours.noDays') }}</UiAlert>
      </template>
    </UiCard>

    <UiCard :title="t('teamHours.closures.title')" :description="t('teamHours.closures.sub')">
      <UiAlert v-if="!enabled && closures.length" tone="info" class="mb-4">{{ t('teamHours.closures.ignored') }}</UiAlert>
      <p v-if="!closures.length" class="text-muted">{{ t('teamHours.closures.empty') }}</p>
      <ul v-else class="space-y-4">
        <li v-for="(c, i) in closures" :key="i" class="grid items-start gap-3 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_auto]" :class="closurePast(c, today) ? 'opacity-60' : ''" data-closure>
          <UiInput v-model="c.name" :label="t('teamHours.closures.name')" :placeholder="t('teamHours.closures.namePlaceholder')" :maxlength="80" dir="auto" :disabled="!canManage" :error="closureIssues[i] === 'name' ? t('teamHours.closures.errors.name') : undefined" />
          <UiDateField v-model="c.from" :label="t('teamHours.closures.from')" :disabled="!canManage" required :error="tried && closureIssues[i] === 'from' ? t('teamHours.closures.errors.from') : undefined" />
          <UiDateField v-model="c.to" :label="t('teamHours.closures.to')" :min="c.from || undefined" :disabled="!canManage" :hint="closureIssues[i] === 'order' ? undefined : t('teamHours.closures.toHint')" :error="closureIssues[i] === 'order' ? t('teamHours.closures.errors.order') : undefined" />
          <UiButton v-if="canManage" icon="trash" variant="ghost" class="sm:mt-7" :label="t('teamHours.closures.remove', { name: c.name || c.from })" @click="removeClosure(i)" />
        </li>
      </ul>
      <UiButton v-if="canManage && closures.length < MAX_CLOSURES" variant="secondary" size="sm" class="mt-4" data-add-closure @click="addClosure"><UiIcon name="plus" :size="16" />{{ t('teamHours.closures.add') }}</UiButton>
    </UiCard>

    <UiCard :title="t('teamHours.messages.title')" :description="t('teamHours.messages.sub')">
      <template #help><UiHelp :title="t('help.autoMessages.title')" :text="t('help.autoMessages.body')" :href="helpUrl('auto-messages', locale)" /></template>
      <div class="space-y-6">
        <section v-for="m in [{ id: 'welcome' as const, model: welcome, issue: welcomeIssue }, { id: 'away' as const, model: away, issue: awayIssue }]" :key="m.id" :data-message="m.id">
          <UiSwitch v-model="m.model.enabled" :label="t(`teamHours.messages.${m.id}.label`)" :description="t(`teamHours.messages.${m.id}.hint`)" :disabled="!canManage" />
          <div v-if="m.model.enabled" class="mt-3 grid gap-3 sm:grid-cols-2">
            <UiTextarea v-model="m.model.ar" :label="t('teamHours.messages.ar')" :rows="4" :maxlength="1000" dir="rtl" :disabled="!canManage" :placeholder="t(`teamHours.messages.${m.id}.sampleAr`)" :error="tried && m.issue === 'empty' ? t('teamHours.messages.errors.empty') : m.issue === 'long' ? t('teamHours.messages.errors.long') : undefined" />
            <UiTextarea v-model="m.model.en" :label="t('teamHours.messages.en')" :rows="4" :maxlength="1000" dir="ltr" :disabled="!canManage" :placeholder="t(`teamHours.messages.${m.id}.sampleEn`)" />
          </div>
          <UiAlert v-if="m.id === 'away' && m.model.enabled && !enabled" tone="warning" class="mt-3">{{ t('teamHours.messages.away.needsHours') }}</UiAlert>
        </section>
        <UiInput
          v-if="welcome.enabled || away.enabled"
          v-model="cooldown"
          class="max-w-xs"
          inputmode="numeric"
          dir="ltr"
          :label="t('teamHours.messages.cooldown')"
          :hint="t('teamHours.messages.cooldownHint')"
          :suffix="t('teamHours.units.hours')"
          :disabled="!canManage"
          :error="cooldownIssue ? t('teamHours.messages.errors.cooldown') : undefined"
        />
        <p class="text-caption text-muted">{{ t('teamHours.messages.note') }}</p>
      </div>
    </UiCard>

    <div v-if="canManage" class="flex items-center justify-end gap-3">
      <p v-if="tried && !valid" class="text-sm text-danger" role="alert">{{ t('teamHours.fix') }}</p>
      <UiButton type="submit" :loading="saving" :disabled="!dirty" data-save="hours">{{ t('teamHours.save') }}</UiButton>
    </div>
    <p v-else class="text-sm text-muted">{{ t('teamHours.readOnly') }}</p>
  </form>
</template>
