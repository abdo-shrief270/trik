<script setup lang="ts">
/** The loading shape of a detail page (workspace, user, ticket): a line of meta and a few cards. */
const { t } = useI18n()
</script>

<template>
  <div aria-busy="true" data-test="detail-skeleton">
    <span class="sr-only">{{ t('ui.loading') }}</span>
    <UiSkeleton class="h-4 w-72 max-w-full" />
    <div class="mt-6 grid gap-4 lg:grid-cols-2">
      <div v-for="i in 4" :key="i" class="rounded-card border border-line bg-surface p-5">
        <UiSkeleton class="h-5 w-40" />
        <UiSkeleton class="mt-4 h-4 w-full" />
        <UiSkeleton class="mt-2 h-4 w-2/3" />
      </div>
    </div>
  </div>
</template>
