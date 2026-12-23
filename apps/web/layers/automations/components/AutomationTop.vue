<script setup lang="ts">
import { statusTone, type Automation } from '../utils/automations'

/** The start of the top bar of one automation: back to the list, its name (the page's `h1`) and its state. */
defineProps<{ automation: Automation | null; loading?: boolean }>()
const { t } = useI18n()
</script>

<template>
  <NuxtLink to="/automations" class="relative -ms-1 inline-flex shrink-0 items-center gap-1 rounded-control px-1 text-muted hit-44 hover:text-ink">
    <UiIcon name="chevronRight" :size="16" class="rotate-180" /><span class="max-md:sr-only">{{ t('automations.title') }}</span>
  </NuxtLink>
  <span class="text-muted max-md:hidden" aria-hidden="true">/</span>
  <h1 class="min-w-0 truncate font-display text-h1 font-bold tracking-[-0.01em] max-md:flex-1 max-md:text-title"><bdi>{{ automation?.name ?? (loading ? '…' : t('automations.title')) }}</bdi></h1>
  <UiChip v-if="automation" :tone="statusTone(automation.status)">{{ t(`automations.status.${automation.status}`) }}</UiChip>
</template>
