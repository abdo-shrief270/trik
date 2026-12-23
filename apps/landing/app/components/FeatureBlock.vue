<script setup lang="ts">
/** One feature on /features: "01 · Confirmation engine", its headline, its paragraph and the link to its page. */
defineProps<{ slug: FeatureSlug; index: number }>()
const { t } = useI18n()
const localePath = useLocalePath()
</script>

<template>
  <div>
    <p v-reveal class="eyebrow mb-3.5"><span dir="ltr">{{ String(index + 1).padStart(2, '0') }}</span> · {{ t(`features.items.${slug}.eyebrow`) }}</p>
    <h2 v-reveal="60" class="font-display text-[26px] leading-[1.2] font-bold lg:text-[34px] lg:leading-[1.12]">{{ t(`features.items.${slug}.headline`) }}</h2>
    <p v-reveal="120" class="mt-3.5 max-w-[34em] text-soft">{{ t(`features.items.${slug}.sub`) }}</p>
    <MoreLink :to="localePath(`/features/${slug}`)" :about="t(`features.items.${slug}.about`)" class="mt-2">{{ t('cta.learnMore') }}</MoreLink>
  </div>
</template>
