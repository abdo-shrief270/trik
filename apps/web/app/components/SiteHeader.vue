<script setup lang="ts">
/** The mark and the language switch at the top of a signed-out page. `logo="wide"`: the phone shows the mark in the page instead. */
withDefaults(defineProps<{ logo?: 'always' | 'wide' }>(), { logo: 'always' })
const { other, set: setLanguage } = useLanguage()
</script>

<template>
  <header class="flex items-center justify-between gap-3">
    <span class="flex items-center gap-2.5" :class="logo === 'wide' ? 'max-sm:invisible' : ''" dir="ltr">
      <BrandMark tone="tile" :size="32" />
      <span class="font-display text-h1 font-bold tracking-[-0.03em]" lang="en">trik</span>
    </span>
    <UiButton v-if="other" variant="ghost" size="sm" icon="globe" class="-me-2" @click="setLanguage(other.code)"><span :lang="other.code">{{ other.name }}</span></UiButton>
  </header>
</template>
