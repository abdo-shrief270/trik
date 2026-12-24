<script setup lang="ts">
import type { WizardStep } from '../utils/campaigns'

/** The last step on a phone (W31-M): everything chosen, each line leading back to its step, then the message. */
const { t, locale } = useI18n()
const d = useCampaignDraftContext()
const { draft, numbers, preview, message, startsAt, category, eta } = d
const { nameOf } = useSegments()
const number = computed(() => numbers.value.find((n) => n.id === draft.numberId))
const rows = computed<{ step: WizardStep; n: number; label: string; value: string; note?: string }[]>(() => [
  { step: 'template', n: 1, label: t('campaigns.wizard.name'), value: draft.name },
  { step: 'template', n: 1, label: t('campaigns.col.template'), value: draft.template?.name ?? '', note: category.value ? t(`campaigns.category.${category.value}`) : undefined },
  { step: 'template', n: 1, label: t('campaigns.wizard.number'), value: number.value?.label || number.value?.verified_name || '', note: formatPhone(number.value?.display_phone_number ?? '') },
  { step: 'audience', n: 2, label: t('campaigns.wizard.step.audience'), value: t('campaigns.customers', { n: formatNumber(preview.value?.audience_count, locale.value) }, preview.value?.audience_count ?? 0), note: nameOf(draft.segmentId) ?? t(`campaigns.who.${preview.value?.purpose ?? 'marketing'}`) },
  { step: 'when', n: 3, label: t('campaigns.review.when'), value: startsAt.value, note: `${t('campaigns.review.takes')} ${eta.value}` },
])
</script>

<template>
  <div class="flex flex-col gap-3" data-step="review">
    <h2 tabindex="-1" class="text-h2 font-semibold outline-none">{{ t('campaigns.wizard.review.title') }}</h2>
    <ul class="rounded-card border border-line px-3.5">
      <li v-for="r in rows" :key="r.label" class="border-b border-line-soft last:border-b-0">
        <button type="button" class="flex w-full items-start justify-between gap-3 py-2.5 text-start" @click="d.go(r.step)">
          <span class="min-w-0">
            <span class="block text-caption text-muted">{{ r.label }}</span>
            <span class="block font-medium break-words"><bdi>{{ r.value }}</bdi></span>
            <span v-if="r.note" class="block text-caption text-muted"><bdi>{{ r.note }}</bdi></span>
          </span>
          <span class="text-caption font-semibold text-indigo"><span class="sr-only">{{ t('campaigns.compose.change') }} </span>{{ formatNumber(r.n, locale) }}</span>
        </button>
      </li>
    </ul>
    <section v-if="message" class="rounded-card border border-line p-3.5">
      <h3 class="mb-2 font-semibold">{{ t('campaigns.wizard.message.preview') }}</h3>
      <CampaignMessagePreview v-bind="message" />
    </section>
  </div>
</template>
