<script setup lang="ts">
/** The start of the top bar on a page under the campaign list: back to it, then the page's own title (its `h1`). */
defineProps<{ title: string; sub?: string }>()
const { t } = useI18n()
</script>

<template>
  <NuxtLink to="/campaigns" class="relative -ms-1 inline-flex shrink-0 items-center gap-1 rounded-control px-1 text-muted hit-44 hover:text-ink">
    <UiIcon name="chevronRight" :size="16" class="rotate-180" /><span class="max-md:sr-only">{{ t('nav.campaigns') }}</span>
  </NuxtLink>
  <span class="text-muted max-md:hidden" aria-hidden="true">/</span>
  <div class="min-w-0 max-md:flex-1">
    <h1 class="truncate font-display text-h1 font-bold tracking-[-0.01em] max-md:text-title"><bdi>{{ title }}</bdi></h1>
    <p v-if="sub" class="truncate text-caption text-muted md:hidden">{{ sub }}</p>
  </div>
</template>
