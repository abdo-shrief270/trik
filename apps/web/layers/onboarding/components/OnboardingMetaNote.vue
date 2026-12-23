<script setup lang="ts">
/** Who is paid for WhatsApp messages: Meta, directly. With the way to the costs page where reports are on. */
const { t } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
</script>

<template>
  <div class="flex items-start gap-3 rounded-card border border-indigo-soft bg-surface-selected px-4 py-3.5 max-md:border-transparent max-md:bg-surface-sunken">
    <UiIcon name="card" :size="16" class="mt-0.5 shrink-0 text-indigo max-md:hidden" />
    <div class="min-w-0">
      <p class="font-semibold">{{ t('onboarding.meta.title') }}</p>
      <p class="mt-0.5 text-caption text-muted">
        {{ t('onboarding.meta.body') }}
        <NuxtLink v-if="enabled('reports') && can('analytics.reports.view')" to="/settings/message-costs" class="font-medium text-indigo hover:underline">{{ t('onboarding.meta.costs') }}</NuxtLink>
      </p>
    </div>
  </div>
</template>
