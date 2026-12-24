<script setup lang="ts">
// A7. The API's signed verification link redirects here after marking the email verified.
definePageMeta({ layout: 'auth', auth: 'public', authTopLogo: true })
const { t } = useI18n()
const session = useSessionStore()
const { can, loaded } = usePermissions()
useHead({ title: () => `${t('verify.doneTitle')} · ${t('brand.name')}` })
onMounted(() => session.user && session.load().catch(() => {}))

// The next steps are for whoever sets the workspace up; a teammate just carries on.
const setsUp = computed(() => !!session.user && loaded.value && can('whatsapp.numbers.manage'))
const steps = computed(() => [
  { id: 'email', hint: session.user?.email ?? '' },
  ...(['whatsapp', 'store', 'confirm'] as const).map((id) => ({ id, hint: t(`verify.steps.${id}Hint`) })),
])
</script>

<template>
  <div>
    <span class="grid size-12 place-items-center rounded-pill bg-success-bg text-success"><UiIcon name="check" :size="22" /></span>
    <h1 class="mt-4 font-display text-display font-bold tracking-[-0.02em]">{{ t('verify.doneTitle') }}</h1>
    <p class="mt-2 text-muted">{{ setsUp ? t('verify.doneBodyName', { name: session.user?.name ?? '' }) : session.user ? t('verify.doneBody') : t('verify.signedOutBody') }}</p>

    <template v-if="setsUp">
      <ol class="mt-4 divide-y divide-line border-b border-line" :aria-label="t('verify.stepsLabel')">
        <li v-for="(step, i) in steps" :key="step.id" class="flex items-start gap-3 py-2.5">
          <span
            class="grid size-6 shrink-0 place-items-center rounded-pill border text-caption font-semibold tabular-nums"
            :class="i === 0 ? 'border-success bg-success-bg text-success' : i === 1 ? 'border-indigo text-indigo' : 'border-outline text-muted'"
            aria-hidden="true"
          ><UiIcon v-if="i === 0" name="check" :size="13" /><template v-else>{{ i + 1 }}</template></span>
          <div class="min-w-0">
            <p class="font-medium" :class="i === 0 ? 'text-muted' : ''">{{ t(`verify.steps.${step.id}`) }}<span v-if="i === 0" class="sr-only">: {{ t('auth.rules.met') }}</span></p>
            <p class="text-caption break-words text-muted"><bdi>{{ step.hint }}</bdi></p>
          </div>
        </li>
      </ol>
      <UiButton to="/setup?step=whatsapp" size="lg" block class="mt-5">{{ t('verify.connect') }}</UiButton>
      <p class="mt-4 text-center"><NuxtLink to="/" class="relative font-medium text-muted hit-44 hover:text-ink">{{ t('verify.home') }}</NuxtLink></p>
    </template>
    <UiButton v-else :to="session.user ? '/' : '/sign-in'" size="lg" block class="mt-6">{{ session.user ? t('verify.continue') : t('auth.signIn') }}</UiButton>
  </div>
</template>
