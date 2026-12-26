<script setup lang="ts">
/**
 * A product's picture: the small one Trik made (`useProductPictures`), or a parcel where there is none or it isn't here yet.
 * A shop's own address is never put here: the app's Content-Security-Policy doesn't load it (`img-src 'self' data: blob:`).
 */
const props = withDefaults(defineProps<{ size?: 'md' | 'lg' | 'xl'; src?: string | null; /** Sold out: still there to see. */ faded?: boolean }>(), { size: 'md', src: null })
const shown = computed(() => (props.src?.startsWith('data:image/') ? props.src : null))
</script>

<template>
  <span
    class="grid shrink-0 place-items-center overflow-hidden rounded-control bg-surface-sunken text-muted"
    :class="[{ md: 'size-9', lg: 'size-11', xl: 'size-14' }[size], shown ? 'border border-line' : '', faded ? 'opacity-55' : '']"
    aria-hidden="true"
  >
    <img v-if="shown" :src="shown" alt="" decoding="async" class="size-full object-cover"><UiIcon v-else name="box" :size="size === 'xl' ? 20 : 16" />
  </span>
</template>
