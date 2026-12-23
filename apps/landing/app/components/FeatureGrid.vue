<script setup lang="ts">
const { t } = useI18n()
const localePath = useLocalePath()
// The order of the drawing: the inbox first.
const order: FeatureSlug[] = ['inbox', 'confirmation', 'risk', 'stores']
</script>

<template>
  <ul class="grid grid-cols-1 gap-4 sm:grid-cols-2 desk:grid-cols-4">
    <li v-for="(slug, i) in order" :key="slug" v-reveal="i * 70">
      <FeatureCard :slug="slug" :to="localePath(`/features/${slug}`)">
        <template #more>{{ t(`features.items.${slug}.more`) }}<span class="sr-only"> {{ t(`features.items.${slug}.about`) }}</span></template>
      </FeatureCard>
    </li>
  </ul>
</template>
