<script setup lang="ts">
/** "Show 20 more" under a list that is shown a part at a time. */
defineProps<{ left: number }>()
defineEmits<{ more: [] }>()
const { t, locale } = useI18n()
</script>

<template>
  <div v-if="left > 0" class="border-t border-line px-4 py-2 max-md:px-0"><UiButton variant="ghost" size="sm" class="!text-indigo" @click="$emit('more')">{{ t('reports.more', { n: formatNumber(left, locale) }) }}</UiButton></div>
</template>
