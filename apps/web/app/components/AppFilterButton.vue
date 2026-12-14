<script setup lang="ts">
/** Opens the filter sheet below `lg` (or `from`, the same value as its AppFilterPanel) and shows how many filters are on. */
withDefaults(defineProps<{ count?: number; from?: 'lg' | '2xl' }>(), { count: 0, from: 'lg' })
defineEmits<{ click: [] }>()
const { t, locale } = useI18n()
</script>

<template>
  <UiButton variant="secondary" size="sm" :class="from === '2xl' ? '2xl:hidden' : 'lg:hidden'" aria-haspopup="dialog" @click="$emit('click')">
    <UiIcon name="filter" :size="16" />{{ t('shell.filters.button') }}
    <template v-if="count">
      <UiBadge tone="indigo" :count="count" aria-hidden="true" />
      <span class="sr-only">{{ t('shell.filters.on', { n: formatNumber(count, locale) }) }}</span>
    </template>
  </UiButton>
</template>
