<script setup lang="ts">
/** An address the app does not have (C7): inside the shell for someone signed in, a plain card for anyone else. */
definePageMeta({ layout: false, auth: 'public' })
const { t } = useI18n()
const session = useSessionStore()
const route = useRoute()
useHead({ title: () => `${t('appNotFound.title')} · ${t('brand.name')}` })
</script>

<template>
  <NuxtLayout v-if="session.user" name="default"><AppNotFound /></NuxtLayout>
  <NuxtLayout v-else name="plain">
    <div class="rounded-card border border-line bg-surface p-5 sm:p-7">
      <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('appNotFound.heading') }}</h1>
      <p class="mt-1.5 text-muted">{{ t('appNotFound.body') }}</p>
      <UiButton :to="{ path: '/sign-in', query: { next: route.fullPath } }" size="lg" block class="mt-5">{{ t('appNotFound.signIn') }}</UiButton>
    </div>
  </NuxtLayout>
</template>
