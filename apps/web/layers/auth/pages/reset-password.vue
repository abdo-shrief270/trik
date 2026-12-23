<script setup lang="ts">
// Opened from the reset email: /reset-password?token=…&email=… (Identity module, ResetPassword::createUrlUsing).
definePageMeta({ layout: 'auth', auth: 'public' })
const { t } = useI18n()
const route = useRoute()
useHead({ title: () => `${t('auth.resetTitle')} · ${t('brand.name')}` })

const token = computed(() => (typeof route.query.token === 'string' ? route.query.token : ''))
const email = computed(() => (typeof route.query.email === 'string' ? route.query.email : ''))
const password = ref('')
const confirmation = ref('')
const errors = reactive<{ password?: string; confirmation?: string }>({})
const failure = ref('')
const busy = ref(false)
const rulesId = useId()
const summary = ref('')
// A used or expired link: the message carries a link to ask for a new one.
const expired = ref(false)

async function submit() {
  failure.value = ''
  summary.value = ''
  expired.value = false
  const p = checkNewPassword(password.value)
  errors.password = p ? t(`forms.${p}`) : undefined
  errors.confirmation = !confirmation.value ? t('forms.required') : confirmation.value !== password.value ? t('forms.passwordMismatch') : undefined
  const n = errorCount(errors)
  if (n) {
    await nextTick() // the alert leaves and comes back, so a second failed submit is announced too
    summary.value = t('forms.summary', { n }, n)
    await nextTick()
    focusFirstInvalid()
    return
  }
  busy.value = true
  try {
    await call(useApi().POST('/auth/reset-password', { body: { token: token.value, email: email.value, password: password.value, password_confirmation: confirmation.value } }), { quiet401: true })
    await navigateTo({ path: '/sign-in', query: { reset: '1', email: email.value } })
  } catch (e) {
    // A used or expired token comes back as a 422 on `email`.
    expired.value = e instanceof ApiError && !!e.field('email')
    failure.value = t(e instanceof ApiError && e.field('email') ? 'auth.resetInvalid' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div>
    <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('auth.resetTitle') }}</h1>

    <template v-if="!token || !email">
      <UiAlert tone="danger" class="mt-5">{{ t('auth.resetInvalid') }}</UiAlert>
      <UiButton to="/forgot-password" size="lg" block class="mt-4">{{ t('auth.sendLink') }}</UiButton>
      <BackToSignIn />
    </template>

    <template v-else>
      <p class="mt-2 text-muted">{{ t('auth.resetSub') }} <bdi class="font-semibold break-all text-ink">{{ email }}</bdi></p>
      <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-5">
        {{ failure || summary }}
        <template v-if="expired" #action>
          <UiButton :to="{ path: '/forgot-password', query: { email } }" variant="secondary" size="sm">{{ t('auth.sendLink') }}</UiButton>
        </template>
      </UiAlert>
      <form class="mt-5 space-y-4" novalidate @submit.prevent="submit">
        <!-- The account's email, for password managers: they save the new password under it. -->
        <input type="email" name="email" :value="email" autocomplete="username" readonly hidden>
        <div class="flex flex-col gap-2">
          <UiInput v-model="password" :label="t('auth.newPassword')" type="password" autocomplete="new-password" dir="ltr" required :describedby="rulesId" :error="errors.password" />
          <PasswordRules :id="rulesId" :value="password" />
        </div>
        <UiInput v-model="confirmation" :label="t('auth.passwordConfirm')" type="password" autocomplete="new-password" dir="ltr" required :error="errors.confirmation" />
        <p class="text-caption text-muted">{{ t('auth.resetNote') }}</p>
        <UiButton type="submit" size="lg" block :loading="busy">{{ t('auth.resetSave') }}</UiButton>
      </form>
      <BackToSignIn />
    </template>
  </div>
</template>
