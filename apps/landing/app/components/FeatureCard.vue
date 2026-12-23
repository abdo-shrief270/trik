<script setup lang="ts">
/** One feature on the home page: a card that tilts up to 4 degrees toward a mouse pointer, and is one link. */
defineProps<{ slug: FeatureSlug; to: string }>()
const { t } = useI18n()
const { style, move, leave } = useTilt(4)
</script>

<template>
  <NuxtLink :to="to" class="card group flex h-full flex-col gap-2.5 p-6 transition-[transform,border-color] duration-glide ease-out-expo hover:border-indigo-soft" :style="style" @pointermove="move" @pointerleave="leave">
    <FeatureIcon :slug="slug" class="size-5 text-indigo" />
    <h3 class="font-display text-[21px] leading-snug font-bold">{{ t(`features.items.${slug}.title`) }}</h3>
    <p class="flex-1 text-[16px] text-muted">{{ t(`features.items.${slug}.short`) }}</p>
    <span class="mt-1 inline-flex items-center gap-1.5 text-[15px] font-semibold text-indigo group-hover:underline">
      <slot name="more" />
    </span>
  </NuxtLink>
</template>
