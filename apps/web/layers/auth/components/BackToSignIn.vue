<script setup lang="ts">
const { t } = useI18n()
</script>

<template>
  <p class="mt-5 text-center">
    <NuxtLink to="/sign-in" class="relative inline-flex items-center gap-1.5 font-semibold text-indigo hit-44 hover:underline"><UiIcon name="arrowStart" :size="14" />{{ t('auth.backToSignIn') }}</NuxtLink>
  </p>
</template>
