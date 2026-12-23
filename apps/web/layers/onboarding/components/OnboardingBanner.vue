<script setup lang="ts">
/**
 * The line above a step that says what is already connected (W50: "WhatsApp connected", W52: "Shopify connected").
 * A card from `md`; a tinted strip on a phone. The default slot is the detail line.
 */
defineProps<{ icon: IconName; title: string }>()
const { t } = useI18n()
</script>

<template>
  <div class="flex items-center gap-3.5 rounded-card border border-line bg-surface p-4 max-md:items-start max-md:border-transparent max-md:bg-success-bg max-md:px-3.5 max-md:py-3" data-connected>
    <span class="grid size-9 shrink-0 place-items-center rounded-card bg-success-bg text-success max-md:hidden"><UiIcon :name="icon" :size="18" /></span>
    <UiIcon name="check" :size="16" class="mt-1 shrink-0 text-success md:hidden" />
    <div class="min-w-0 flex-1">
      <p class="font-semibold max-md:text-success">{{ title }}</p>
      <p class="text-caption text-muted max-md:text-success"><slot /></p>
    </div>
    <UiChip tone="ok" icon="check" class="shrink-0 max-md:hidden">{{ t('onboarding.connected') }}</UiChip>
  </div>
</template>
