<script setup lang="ts">
/** S2: change your password while signed in. The current one first; every other device is signed out. */
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { busy, run } = useSettingsAction()
const form = reactive({ current: '', next: '', repeat: '' })
const errors = reactive<{ current?: string; next?: string; repeat?: string }>({})
const failed = computed(() => errorCount(errors))
const rulesId = useId()
const root = ref<HTMLFormElement | null>(null)
const check = ref<BotCheckHandle | null>(null)
// typed and not sent: leaving asks first, as any unsaved form
useUnsavedGuard(() => !!(form.current || form.next || form.repeat) && busy.value === null)

async function submit() {
  const bad = checkNewPassword(form.next)
  errors.current = form.current ? undefined : t('forms.required')
  errors.next = bad ? t(`forms.${bad}`) : form.next === form.current ? t('settingsUi.security.samePassword') : undefined
  errors.repeat = form.repeat === form.next ? undefined : t('forms.passwordMismatch')
  if (!failed.value) {
    const ok = await run('password', async () => {
      await call(useApi().POST('/auth/password', { body: { current_password: form.current, password: form.next, password_confirmation: form.repeat } }))
      if (session.user) session.user.pending_email = null // an email change that was waiting is dropped
    }, t('settingsUi.security.passwordChanged'), (e) => {
      if (!(e instanceof ApiError) || e.status !== 422) return undefined
      errors.current = e.field('current_password') ? t('twoFactor.errors.wrongPassword') : undefined
      const key = serverFieldKey(e.field('password'))
      errors.next = key ? t(key) : undefined
      return failed.value ? true : undefined
    })
    if (ok) { form.current = form.next = form.repeat = ''; emit('changed') }
  }
  if (failed.value) { await nextTick(); focusFirstInvalid(root.value ?? document) }
}
const reset = () => run('reset', async () => {
  await check.value!.send((proof) => call(useApi().POST('/auth/forgot-password', { body: { email: session.user?.email ?? '', ...proof } })))
}, t('settingsUi.security.resetSent', { email: session.user?.email ?? '' }))
</script>

<template>
  <SettingsCard :title="t('settingsUi.security.password')" :description="t('settingsUi.security.passwordSub')">
    <form ref="root" class="divide-y divide-line-soft" novalidate :lang="locale" @submit.prevent="submit">
      <UiAlert v-if="failed" tone="danger" live="assertive" class="m-4">{{ t('forms.summary', { n: failed }, failed) }}</UiAlert>
      <!-- a password manager saves the new password under the right account -->
      <input type="hidden" autocomplete="username" :value="session.user?.email">
      <SettingsRow :label="t('settingsUi.security.current')">
        <UiInput v-model="form.current" type="password" dir="ltr" autocomplete="current-password" :label="t('settingsUi.security.current')" hide-label :error="errors.current" />
      </SettingsRow>
      <SettingsRow :label="t('settingsUi.security.next')">
        <template #hint><PasswordRules :id="rulesId" class="mt-1" :value="form.next" /></template>
        <UiInput v-model="form.next" type="password" dir="ltr" autocomplete="new-password" :label="t('settingsUi.security.next')" hide-label :error="errors.next" :describedby="rulesId" />
      </SettingsRow>
      <SettingsRow :label="t('settingsUi.security.repeat')">
        <UiInput v-model="form.repeat" type="password" dir="ltr" autocomplete="new-password" :label="t('settingsUi.security.repeat')" hide-label :error="errors.repeat" />
      </SettingsRow>
      <div class="px-4 py-3">
        <!-- the emailed link is the same request as on "Forgot your password?", so it has the same check -->
        <BotCheck ref="check" lazy action="forgot_password" />
        <div class="flex flex-wrap items-center justify-between gap-3">
          <button type="button" class="relative text-indigo hit-44 hover:underline disabled:opacity-55" :disabled="busy !== null" @click="reset">{{ t('settingsUi.security.forgot') }}</button>
          <UiButton type="submit" variant="secondary" :loading="busy === 'password'">{{ t('settingsUi.security.change') }}</UiButton>
        </div>
      </div>
    </form>
  </SettingsCard>
</template>
