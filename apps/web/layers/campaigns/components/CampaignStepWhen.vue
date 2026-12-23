<script setup lang="ts">
import { capSourceKey } from '../utils/campaigns'

/** When a new campaign goes out: now, or a day and time; with the daily limit, how long it takes and quiet hours, from the API. */
const { t, locale } = useI18n()
const d = useCampaignDraftContext()
const { preview, mode, date, time, scheduleError, split, eta, schedule } = d
const num = (n: number) => formatNumber(n, locale.value)
const pad = (n: number) => String(n).padStart(2, '0')
const ymd = (at: Date) => `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}`
const minDate = computed(() => ymd(new Date()))
const maxDate = computed(() => ymd(new Date(Date.now() + 30 * 86_400_000)))
</script>

<template>
  <CampaignSection id="when" :n="3" :title="t('campaigns.review.when')" :note="t('campaigns.compose.notes.when')" :done="!!preview && (mode === 'now' || schedule.ok)">
    <div class="grid gap-3 md:grid-cols-2" role="radiogroup" :aria-label="t('campaigns.review.when')">
      <label v-for="m in (['now', 'later'] as const)" :key="m" class="flex cursor-pointer items-start gap-3 rounded-card border px-3.5 py-3" :class="mode === m ? 'border-indigo bg-surface-selected' : 'border-line hover:bg-surface-hover'">
        <input v-model="mode" type="radio" name="campaign-when" :value="m" class="mt-1 size-4 shrink-0 accent-[var(--trik-color-indigo)]">
        <span><span class="block font-semibold">{{ t(m === 'now' ? 'campaigns.review.sendNow' : 'campaigns.review.later') }}</span><span class="block text-caption text-muted">{{ t(`campaigns.compose.when.${m}`) }}</span></span>
      </label>
    </div>
    <div v-if="mode === 'later'" class="mt-3 grid gap-3 max-md:grid-cols-2 md:grid-cols-[12.5rem_9rem_minmax(0,1fr)] md:items-start">
      <UiDateField v-model="date" :label="t('campaigns.review.schedule.date')" :min="minDate" :max="maxDate" required />
      <UiField v-slot="{ id, describedBy }" :label="t('campaigns.review.schedule.time')">
        <input :id="id" v-model="time" type="time" required :aria-describedby="describedBy" class="h-9 w-full rounded-control border border-line-strong bg-surface px-3 text-body focus:border-indigo focus:shadow-focus focus:outline-none max-md:h-11" dir="ltr">
      </UiField>
      <p v-if="scheduleError" class="self-end text-caption font-medium text-danger max-md:col-span-2" role="alert">{{ scheduleError }}</p>
      <p v-else class="self-end text-caption text-muted max-md:col-span-2">{{ t('campaigns.review.schedule.hint') }}</p>
    </div>

    <template v-if="preview">
      <UiAlert v-if="mode === 'now' && preview.deferred_for_quiet_hours" tone="warning" class="mt-3" icon="clock" :title="t('campaigns.review.quiet.deferredTitle', { at: formatDateTime(preview.starts_at, locale, preview.quiet_hours.timezone) })" />
      <dl class="mt-3">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 border-b border-line-soft py-2">
          <dt class="text-muted">{{ t('campaigns.review.cap') }}</dt>
          <dd class="min-w-0 md:text-end">
            <span class="font-semibold">{{ t('campaigns.review.capLeft', { left: num(preview.daily_cap.remaining), cap: num(preview.daily_cap.cap) }) }}</span>
            {{ ' ' }}<UiChip :tone="preview.daily_cap.fits ? 'ok' : 'warn'">{{ t(preview.daily_cap.fits ? 'campaigns.review.capFits' : 'campaigns.review.capOver') }}</UiChip>
            <span class="block text-caption text-muted">{{ t(capSourceKey(preview.daily_cap.source), { plan: preview.daily_cap.plan ?? '' }) }} · {{ t('campaigns.review.capResets', { at: formatDateTime(preview.daily_cap.resets_at, locale, preview.daily_cap.timezone) }) }}</span>
          </dd>
        </div>
        <div class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2 last:border-b-0"><dt class="text-muted">{{ t('campaigns.review.takes') }}</dt><dd class="font-semibold">{{ eta }}</dd></div>
        <div v-if="preview.quiet_hours.applies" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2">
          <dt class="text-muted">{{ t('campaigns.compose.quiet') }}</dt>
          <dd class="min-w-0 text-caption md:max-w-md md:text-end">{{ t('campaigns.review.quiet.body', { start: preview.quiet_hours.start, end: preview.quiet_hours.end, tz: preview.quiet_hours.timezone }) }}</dd>
        </div>
      </dl>
      <UiAlert v-if="split" tone="info" icon="calendar" class="mt-2" :title="t('campaigns.review.split.title', { parts: num(split.parts) })">
        {{ t('campaigns.review.split.body', { first: num(split.first), perDay: num(split.perDay), at: formatDateTime(split.lastAt, locale, preview.daily_cap.timezone) }) }}
      </UiAlert>
    </template>
  </CampaignSection>
</template>
