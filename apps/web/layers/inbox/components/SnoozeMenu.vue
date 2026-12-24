<script setup lang="ts">
import { MENU_ITEM, customUntil, laterToday, snoozeBounds, type SnoozeChoice } from '../utils/tools'

/**
 * Snooze until: later today, tomorrow 9:00, next week 9:00, or a date and time. Times are the workspace's (its time
 * zone, never the browser's): the presets are resolved by the API, a custom time is sent without an offset.
 */
const props = withDefaults(defineProps<{ timeZone: string; disabled?: boolean; placement?: 'start' | 'end'; /** Only the clock (the chat header). */ compact?: boolean }>(), { disabled: false, placement: 'start', compact: false })
const emit = defineEmits<{ pick: [SnoozeChoice] }>()
const { t, locale } = useI18n()
const formId = useId() // more than one of these can be in the document: the button must send its own form

// Worked out when the menu opens, so "later today" is never stale.
const later = ref<string | null>(null)
function opening(toggle: () => void) {
  later.value = laterToday(new Date(), props.timeZone)
  toggle()
}

const custom = ref(false)
const day = ref('')
const time = ref('09:00')
const bounds = ref({ min: '', max: '' })
const TIMES = Array.from({ length: 48 }, (_, i) => `${String(Math.floor(i / 2)).padStart(2, '0')}:${i % 2 ? '30' : '00'}`)
function openCustom() {
  bounds.value = snoozeBounds(new Date(), props.timeZone)
  day.value = bounds.value.min.slice(0, 10)
  time.value = '09:00'
  tried.value = false
  custom.value = true
}
const until = computed(() => customUntil(`${day.value}T${time.value}`, bounds.value))
const tried = ref(false)
function saveCustom() {
  tried.value = true
  if (!until.value) return
  emit('pick', { until: until.value })
  custom.value = false
}
</script>

<template>
  <UiMenu :label="t('inbox.snooze.label')" :placement="placement" width="w-64">
    <template #trigger="{ toggle, attrs }">
      <UiTooltip v-if="compact" :text="t('inbox.snooze.action')" keys="S">
        <UiButton variant="secondary" size="sm" icon="clock" :label="t('inbox.snooze.action')" data-tool="snooze" :disabled="disabled" v-bind="attrs" @click="opening(toggle)" />
      </UiTooltip>
      <UiButton v-else variant="secondary" size="sm" data-tool="snooze" :disabled="disabled" v-bind="attrs" @click="opening(toggle)">
        <UiIcon name="clock" :size="16" />{{ t('inbox.snooze.action') }}<UiIcon name="chevronDown" :size="14" />
      </UiButton>
    </template>
    <template #default="{ close }">
      <p class="px-3 pt-1.5 pb-1 text-caption text-muted">{{ t('inbox.snooze.until') }}</p>
      <button v-if="later" type="button" role="menuitem" :class="MENU_ITEM" @click="emit('pick', { until: later }); close()">
        <span class="flex-1">{{ t('inbox.snooze.later') }}</span><span class="text-sm text-muted" dir="ltr">{{ formatTime(later, locale, timeZone) }}</span>
      </button>
      <button type="button" role="menuitem" :class="MENU_ITEM" @click="emit('pick', { preset: 'tomorrow' }); close()">
        <span class="flex-1">{{ t('inbox.snooze.tomorrow') }}</span><span class="text-sm text-muted" dir="ltr">9:00</span>
      </button>
      <button type="button" role="menuitem" :class="MENU_ITEM" @click="emit('pick', { preset: 'next_week' }); close()">
        <span class="flex-1">{{ t('inbox.snooze.nextWeek') }}</span><span class="text-sm text-muted" dir="ltr">9:00</span>
      </button>
      <button type="button" role="menuitem" :class="[MENU_ITEM, 'mt-1 border-t border-line']" @click="close(false); openCustom()">
        <UiIcon name="calendar" :size="16" class="text-muted" />{{ t('inbox.snooze.custom') }}
      </button>
    </template>
  </UiMenu>
  <UiModal v-model="custom" :title="t('inbox.snooze.customTitle')" size="sm">
    <form :id="formId" class="space-y-4" @submit.prevent="saveCustom">
      <UiDateField v-model="day" :label="t('inbox.snooze.day')" :min="bounds.min.slice(0, 10)" :max="bounds.max.slice(0, 10)" required />
      <UiSelect v-model="time" :label="t('inbox.snooze.time')" :options="TIMES.map((v) => ({ value: v, label: v }))" :hint="t('inbox.snooze.zone', { zone: timeZone, offset: zoneOffsetLabel(timeZone) })" :error="tried && !until ? t('inbox.snooze.invalid') : undefined" />
    </form>
    <template #footer>
      <UiButton variant="secondary" @click="custom = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId">{{ t('inbox.snooze.action') }}</UiButton>
    </template>
  </UiModal>
</template>
