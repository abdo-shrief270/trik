<script setup lang="ts">
import type { Campaign } from '../utils/campaigns'
import type { Fact } from './CampaignFacts.vue'

/** What a campaign sent, when and to whom: the end panel of its page, and the end of the page on a phone. */
defineProps<{ campaign: Campaign; message: { header: string | null; body: string; footer: string | null; buttons: string[] } | null; timeline: Fact[]; audience: Fact[] }>()
const { t } = useI18n()
</script>

<template>
  <div class="flex flex-col gap-3">
    <section class="max-md:rounded-card max-md:border max-md:border-line max-md:p-4" :aria-label="t('campaigns.detail.message')">
      <h2 class="mb-2 text-title font-semibold md:hidden">{{ t('campaigns.detail.message') }}</h2>
      <p class="flex flex-wrap items-center gap-1.5">
        <span class="min-w-0 truncate font-semibold" dir="ltr">{{ campaign.template.name }}</span>
        <UiChip><span dir="ltr">{{ campaign.template.language.replace('_', '-') }}</span></UiChip>
        <UiChip>{{ t(`campaigns.category.${campaign.template.category}`) }}</UiChip>
      </p>
      <CampaignMessagePreview v-if="message" class="mt-2.5" v-bind="message" />
      <p class="mt-2 text-caption text-muted">{{ t(`campaigns.wizard.audience.rule.${campaign.audience.purpose}`) }}</p>
    </section>
    <section class="rounded-card border border-line bg-surface px-3.5 py-3">
      <h2 class="text-title font-semibold">{{ t('campaigns.detail.timeline') }}</h2>
      <CampaignFacts :rows="timeline" />
    </section>
    <section class="rounded-card border border-line bg-surface px-3.5 py-3">
      <h2 class="text-title font-semibold">{{ t('campaigns.audience.title') }}</h2>
      <CampaignFacts :rows="audience" />
    </section>
  </div>
</template>
