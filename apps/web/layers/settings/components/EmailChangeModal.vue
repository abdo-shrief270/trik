<script setup lang="ts">
/**
 * S1: ask to change the sign-in email. The password first; a link goes to the new address and nothing changes until
 * it is used. The answer is the same whether or not the address already has an account, so the copy says so.
 */
const open = defineModel<boolean>({ required: true })
const { t } = useI18n()
const session = useSessionStore()
const { busy, run } = useSettingsAction()
const email = ref('')
const password = ref('')
const errors = reactive<{ email?: string; password?: string }>({})
watch(open, (v) => { if (v) { email.value = ''; password.value = ''; errors.email = errors.password = undefined } })

async function submit() {
  const bad = checkEmail(email.value)
  const next = email.value.trim()
  errors.email = bad ? t(`forms.${bad}`) : next.toLowerCase() === session.user?.email?.toLowerCase() ? t('settingsUi.profile.emailSame') : undefined
  errors.password = password.value ? undefined : t('forms.required')
  if (!errors.email && !errors.password) {
    const ok = await run('email', async () => {
      const res = await call(useApi().POST('/auth/email/change', { body: { email: next, current_password: password.value } }))
      if (session.user) session.user.pending_email = res.data.pending_email
    }, t('settingsUi.profile.emailSent'), (e) => {
      if (!(e instanceof ApiError) || e.status !== 422) return undefined
      errors.password = e.field('current_password') ? t('twoFactor.errors.wrongPassword') : undefined
      errors.email = e.field('email') ? t('settingsUi.profile.emailRefused') : undefined
      return errors.password || errors.email ? true : undefined
    })
    if (ok) { open.value = false; password.value = '' }
  }
  if (errors.email || errors.password) { await nextTick(); focusFirstInvalid(document.getElementById('email-change') ?? document) }
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('settingsUi.profile.changeEmail')">
    <form id="email-change" class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p class="text-muted">{{ t('settingsUi.profile.changeEmailIntro') }}</p>
      <UiInput v-model="email" type="email" dir="ltr" autocomplete="email" inputmode="email" :label="t('settingsUi.profile.newEmail')" :error="errors.email" />
      <UiInput v-model="password" type="password" dir="ltr" autocomplete="current-password" :label="t('settingsUi.security.current')" :error="errors.password" />
    </form>
    <template #footer>
      <UiButton variant="secondary" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="email-change" :loading="busy === 'email'">{{ t('settingsUi.profile.sendLink') }}</UiButton>
    </template>
  </UiModal>
</template>
