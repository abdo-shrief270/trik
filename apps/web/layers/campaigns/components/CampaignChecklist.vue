<script setup lang="ts">
import { formatUsd } from '../../analytics/utils/reports'

/** "Before it goes": what is ready and what is not, each with its value from the API. Beside the form on a wide screen. */
const { t, locale } = useI18n()
const d = useCampaignDraftContext()
const { preview, message, startsAt, blockers, messageReady, dirty } = d
const rows = computed(() => {
  const p = preview.value && !dirty.value ? preview.value : null
  return [
    { id: 'template', ok: messageReady.value, value: t(messageReady.value ? 'campaigns.compose.approved' : 'campaigns.compose.missing') },
    { id: 'customers', ok: !!p && p.audience_count > 0, value: p ? formatNumber(p.audience_count, locale.value) : '—' },
    { id: 'starts', ok: !!startsAt.value, value: startsAt.value || t('campaigns.compose.missing') },
    { id: 'limit', ok: !!p && !blockers.value.includes('broadcast-daily-cap'), value: p ? (p.split && p.split.parts > 1 ? t('campaigns.compose.inParts', { n: formatNumber(p.split.parts, locale.value) }, p.split.parts) : t('campaigns.compose.oneDay')) : '—' },
    ...(p?.cost_estimate ? [{ id: 'cost', ok: !blockers.value.includes('message-budget-reached'), value: formatUsd(p.cost_estimate.cost_micros, locale.value) }] : []),
  ]
})
</script>

<template>
  <div class="flex flex-col gap-3">
    <template v-if="message">
      <CampaignMessagePreview v-bind="message" />
      <p class="text-caption text-muted">{{ t('campaigns.wizard.message.preview') }}. {{ t('campaigns.wizard.audience.stop') }}</p>
    </template>
    <p v-else class="rounded-card bg-surface-sunken px-3.5 py-6 text-center text-muted">{{ t('campaigns.compose.previewEmpty') }}</p>
    <section class="rounded-card border border-line bg-surface px-3.5 py-3" aria-labelledby="campaign-checklist">
      <h2 id="campaign-checklist" class="text-title font-semibold">{{ t('campaigns.compose.before') }}</h2>
      <ul>
        <li v-for="r in rows" :key="r.id" class="flex items-center gap-2.5 border-b border-line-soft py-2 last:border-b-0">
          <UiIcon :name="r.ok ? 'check' : 'minus'" :size="14" :class="r.ok ? 'text-success' : 'text-muted'" :label="t(r.ok ? 'campaigns.wizard.done' : 'campaigns.compose.missing')" />
          <span class="flex-1">{{ t(`campaigns.compose.check.${r.id}`) }}</span>
          <span class="min-w-0 text-end text-caption text-muted"><bdi>{{ r.value }}</bdi></span>
        </li>
      </ul>
    </section>
  </div>
</template>
