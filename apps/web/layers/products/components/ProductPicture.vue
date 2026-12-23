<script setup lang="ts">
/**
 * Where a product's picture goes: a parcel for now. Store pictures live on the stores' own addresses, which the app's
 * Content-Security-Policy does not load (`img-src 'self'`): they need to come through Trik first.
 */
withDefaults(defineProps<{ size?: 'md' | 'lg' }>(), { size: 'md' })
</script>

<template>
  <span class="grid shrink-0 place-items-center rounded-control bg-surface-sunken text-muted" :class="size === 'lg' ? 'size-11' : 'size-9'" aria-hidden="true"><UiIcon name="box" :size="16" /></span>
</template>
