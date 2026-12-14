<script setup lang="ts">
definePageMeta({ layout: 'auth', auth: 'guest' })
const { t } = useI18n()
const route = useRoute()
useHead({ title: () => `${t('auth.forgotTitle')} · ${t('brand.name')}` })

const email = ref(typeof route.query.email === 'string' ? route.query.email : '')
const error = ref<string>()
const failure = ref('')
const summary = ref('')
const sent = ref(false)
const busy = ref(false)
const emailInput = ref<{ focus: () => void } | null>(null)

async function submit() {
  failure.value = ''
  summary.value = ''
  const e = checkEmail(email.value)
  error.value = e ? t(`forms.${e}`) : undefined
  if (e) {
    // The keyboard is usually in the field already, so its error would not be read: the summary is the announcement.
    await nextTick() // the alert leaves and comes back, so a second failed submit is announced too
    summary.value = t('forms.summary', { n: 1 }, 1)
    emailInput.value?.focus()
    return
  }
  busy.value = true
  try {
    // The API answers the same for any email (no account enumeration); so do we.
    await call(useApi().POST('/auth/forgot-password', { body: { email: email.value.trim() } }), { quiet401: true })
    sent.value = true
  } catch (err) {
    failure.value = t(err instanceof ApiError ? problemMessageKey(err.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div>
    <h1 class="font-display text-h1 font-bold tracking-[-0.03em] sm:text-display">{{ t('auth.forgotTitle') }}</h1>

    <template v-if="sent">
      <div role="status" class="mt-8 rounded-card border border-line bg-surface p-6">
        <UiIcon name="mail" :size="28" class="text-indigo" />
        <p class="mt-4 text-title font-semibold">{{ t('auth.forgotSentTitle') }}</p>
        <i18n-t keypath="auth.forgotSent" tag="p" class="mt-2 leading-relaxed text-muted">
          <template #email><bdi class="font-semibold break-all text-ink">{{ email.trim() }}</bdi></template>
        </i18n-t>
      </div>
      <UiButton to="/sign-in" variant="secondary" block class="mt-6">{{ t('auth.backToSignIn') }}</UiButton>
    </template>

    <template v-else>
      <p class="mt-3 text-muted">{{ t('auth.forgotSub') }}</p>
      <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-6">{{ failure || summary }}</UiAlert>
      <form class="mt-8 space-y-5" novalidate @submit.prevent="submit">
        <UiInput ref="emailInput" v-model="email" :label="t('auth.email')" type="email" autocomplete="email" inputmode="email" dir="ltr" required :placeholder="t('auth.placeholders.email')" :error="error" />
        <UiButton type="submit" size="lg" block :loading="busy">{{ t('auth.sendLink') }}</UiButton>
      </form>
      <p class="mt-8 text-center"><NuxtLink to="/sign-in" class="relative font-semibold text-indigo hit-44 hover:text-indigo-strong">{{ t('auth.backToSignIn') }}</NuxtLink></p>
    </template>
  </div>
</template>
