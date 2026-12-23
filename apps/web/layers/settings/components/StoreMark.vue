<script setup lang="ts">
/** A store platform's square mark: its first letter. Decorative: its name is always beside it. */
const props = defineProps<{ platform: string }>()
const { t } = useI18n()
const letter = computed(() => (storeBrand(props.platform) ?? t('stores.custom.title')).trim().slice(0, 1).toUpperCase())
</script>

<template>
  <span class="grid size-6.5 shrink-0 place-items-center rounded-control border border-line bg-surface-sunken text-caption font-semibold text-soft" aria-hidden="true">{{ letter }}</span>
</template>
