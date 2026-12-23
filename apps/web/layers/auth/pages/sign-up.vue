<script setup lang="ts">
// A2. A link with ?invitation= (older invitation emails) goes to the invitation's own page, which has the form now.
definePageMeta({
  layout: 'auth',
  auth: 'guest',
  authPanel: 'signUp',
  middleware: (to) => {
    const invitation = to.query.invitation
    if (typeof invitation === 'string' && /^[A-Za-z0-9_-]{43}$/.test(invitation)) return navigateTo(`/invite/${invitation}`, { replace: true })
  },
})
const { t } = useI18n()
const route = useRoute()
useHead({ title: () => `${t('auth.signUp')} · ${t('brand.name')}` })
</script>

<template>
  <div>
    <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('auth.signUpTitle') }}</h1>
    <p class="mt-2 text-muted">{{ t('auth.signUpSub') }}</p>
    <p class="mt-4 flex items-center gap-2 rounded-card border border-indigo/25 bg-surface-selected px-3 py-2.5 text-caption text-indigo-strong lg:hidden"><UiIcon name="check" :size="14" />{{ t('auth.panel.signUp.title') }}</p>
    <SignUpForm :done="() => navigateTo(safeNext(route.query.next))" />
    <p class="mt-5 text-center text-muted">
      {{ t('auth.haveAccount') }}
      <NuxtLink to="/sign-in" class="relative font-semibold text-indigo hit-44 hover:underline">{{ t('auth.signIn') }}</NuxtLink>
    </p>
  </div>
</template>
