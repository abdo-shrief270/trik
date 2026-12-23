<script setup lang="ts">
/**
 * The step's one main action. From `md` it stays where it is written; on a phone it moves to the bar pinned at the
 * bottom of the onboarding page (PhOnboarding), so the action is always under the thumb.
 *
 *   <OnboardingCta><UiButton size="lg" @click="start">…</UiButton></OnboardingCta>
 */
const tablet = useMediaQuery(FRAME_QUERY.tablet)
</script>

<template>
  <Teleport defer to="#onboarding-cta" :disabled="tablet"><slot :phone="!tablet" /></Teleport>
</template>
