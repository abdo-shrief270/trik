<script setup lang="ts">
/** S31: turn on two-step sign-in: the password, the authenticator app, then the recovery codes (shown once). */
const { t } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { busy, run } = useSettingsAction()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('twoFactor.titles.enable')} · ${t('brand.name')}` })

const step = ref<1 | 2 | 3>(1)
const password = ref('')
const code = ref('')
const error = ref<string>()
const setup = ref<{ secret: string; otpauth_url: string } | null>(null)
const codes = ref<string[]>([])
const saved = ref(false)
const showQr = ref(false)
const codeBox = ref<HTMLInputElement | null>(null)
// a function: inside the steps' v-for a named ref would be a list
const setCodeBox = (el: unknown) => { codeBox.value = el instanceof HTMLInputElement ? el : null }
const qr = computed(() => (setup.value ? qrSvg(setup.value.otpauth_url) : ''))
if (session.user?.two_factor) void navigateTo('/settings/security', { replace: true })
// the codes are on screen once: leaving before "I saved them" asks first
useUnsavedGuard(() => step.value === 3 && !saved.value)
onBeforeUnmount(() => { setup.value = null; codes.value = []; password.value = '' })

const refused = (e: unknown, key: string) => {
  if (!(e instanceof ApiError)) return undefined
  if (e.code === 'two-factor-locked') { error.value = t('twoFactor.errors.locked'); return true as const }
  if (e.status === 422) { error.value = t(key); return true as const }
  return undefined
}
async function begin() {
  error.value = password.value ? undefined : t('forms.required')
  if (error.value) return void nextTick(() => focusFirstInvalid())
  const ok = await run('password', async () => {
    setup.value = (await call(useApi().POST('/auth/two-factor/setup', { body: { password: password.value } }))).data
  }, undefined, (e) => refused(e, 'twoFactor.errors.wrongPassword'))
  await nextTick()
  if (!ok) return void focusFirstInvalid()
  password.value = ''
  step.value = 2
  await nextTick()
  codeBox.value?.focus()
}
async function verify() {
  if (busy.value) return
  error.value = /^\d{6}$/.test(code.value) ? undefined : t('forms.required')
  if (error.value) return void codeBox.value?.focus()
  const ok = await run('code', async () => {
    codes.value = (await call(useApi().POST('/auth/two-factor/confirm', { body: { code: code.value } }))).data.recovery_codes
  }, undefined, (e) => refused(e, 'twoFactor.errors.wrongCode'))
  code.value = ''
  if (!ok) { await nextTick(); return void codeBox.value?.focus() }
  setup.value = null
  step.value = 3
  toast.success(t('twoFactor.turnedOn'))
  await session.load().catch(() => {})
}
// checked as soon as the sixth digit is in; Arabic keyboards type Eastern digits
function typed(e: Event) {
  code.value = toWesternDigits((e.target as HTMLInputElement).value).replace(/\D/g, '').slice(0, 6)
  ;(e.target as HTMLInputElement).value = code.value
  if (code.value) error.value = undefined
  if (code.value.length === 6) void verify()
}
async function copyKey() {
  try { await navigator.clipboard.writeText(setup.value?.secret ?? ''); toast.success(t('settingsUi.secret.copied')) } catch { toast.error(t('settingsUi.secret.copyFailed')) }
}
const steps = computed(() => [
  { n: 1, title: t('settingsUi.twoFactor.step1'), hint: step.value > 1 ? t('settingsUi.twoFactor.step1Done') : t('twoFactor.passwordIntro.enable') },
  { n: 2, title: t('settingsUi.twoFactor.step2'), hint: step.value > 2 ? t('settingsUi.twoFactor.step2Done') : '' },
  { n: 3, title: t('settingsUi.twoFactor.step3'), hint: t(step.value === 3 ? 'settingsUi.twoFactor.step3Now' : 'settingsUi.twoFactor.step3Later') },
])
const refusals = ['wrong', 'locked'] as const
</script>

<template>
  <SettingsFrame :title="t('twoFactor.title')" back="/settings/security" :back-label="t('settingsNav.security')">
    <template #actions><UiButton v-if="step < 3" variant="secondary" to="/settings/security">{{ t('ui.close') }}</UiButton></template>

    <SettingsCard :title="t('twoFactor.titles.enable')" :description="t('twoFactor.subOff')">
      <template #actions><UiChip :tone="step === 3 ? 'ok' : 'mute'">{{ t(step === 3 ? 'twoFactor.on' : 'twoFactor.off') }}</UiChip></template>
      <section v-for="s in steps" :key="s.n" class="flex gap-3 px-4 py-3.5" :aria-current="s.n === step ? 'step' : undefined">
        <span class="grid size-6 shrink-0 place-items-center rounded-pill text-caption font-semibold" :class="s.n < step ? 'border border-success bg-success-bg text-success' : s.n === step ? 'bg-indigo text-white' : 'border border-line-strong text-muted'" aria-hidden="true">
          <UiIcon v-if="s.n < step" name="check" :size="13" /><template v-else>{{ s.n }}</template>
        </span>
        <div class="min-w-0 flex-1">
          <h3 class="font-semibold" :class="s.n > step ? 'text-muted' : ''">{{ s.title }}</h3>
          <p v-if="s.hint" class="text-caption text-muted">{{ s.hint }}</p>

          <form v-if="s.n === 1 && step === 1" class="mt-3 flex max-w-sm flex-col items-start gap-3" novalidate @submit.prevent="begin">
            <UiInput v-model="password" class="w-full" type="password" dir="ltr" autocomplete="current-password" :label="t('auth.password')" :error="error" />
            <UiButton type="submit" :loading="busy === 'password'">{{ t('twoFactor.continue') }}</UiButton>
          </form>

          <div v-if="s.n === 2 && step === 2 && setup" class="mt-3 flex flex-col gap-5 md:flex-row">
            <!-- eslint-disable-next-line vue/no-v-html -- an SVG we drew ourselves from the otpauth link (uqr); always light, so a camera reads it -->
            <div v-if="tablet || showQr" data-theme="light" class="size-44 shrink-0 self-center rounded-card border border-line bg-surface p-2 md:self-start" role="img" :aria-label="t('twoFactor.qrLabel')" data-private v-html="qr" />
            <div class="flex min-w-0 flex-1 flex-col gap-4">
              <div>
                <p class="font-medium">{{ t(tablet ? 'settingsUi.twoFactor.scan' : 'settingsUi.twoFactor.add') }}</p>
                <p class="text-caption text-muted">{{ t(tablet ? 'twoFactor.scan1' : 'settingsUi.twoFactor.addHint') }}</p>
                <div v-if="!tablet" class="mt-3 flex flex-col items-start gap-2">
                  <UiButton block :to="setup.otpauth_url">{{ t('settingsUi.twoFactor.openApp') }}</UiButton>
                  <button type="button" class="relative text-caption text-indigo hit-44" :aria-expanded="showQr" @click="showQr = !showQr">{{ t('settingsUi.twoFactor.otherDevice') }}</button>
                </div>
                <p class="mt-3 text-caption font-medium">{{ t(tablet ? 'settingsUi.twoFactor.cantScan' : 'settingsUi.twoFactor.orType') }}</p>
                <div class="mt-1 flex items-center justify-between gap-2 rounded-control border border-line bg-surface-sunken py-1 ps-3 pe-1">
                  <code class="min-w-0 font-mono text-caption break-words" dir="ltr" data-private>{{ groupSecret(setup.secret) }}</code>
                  <UiButton icon="copy" size="sm" variant="ghost" :label="t('settingsUi.twoFactor.copyKey')" @click="copyKey" />
                </div>
                <p class="mt-1 text-caption text-muted">{{ t('settingsUi.twoFactor.account') }} <bdi dir="ltr" class="break-all">{{ session.user?.email }}</bdi></p>
              </div>
              <form novalidate @submit.prevent="verify">
                <label for="otp" class="font-medium">{{ t('settingsUi.twoFactor.enter') }}</label>
                <!-- one real field (autofill, paste, screen readers) under six drawn boxes -->
                <div class="group relative mt-1.5 flex w-fit gap-2" dir="ltr">
                  <span v-for="i in 6" :key="i" class="grid h-12 w-10 place-items-center rounded-card border bg-surface text-h2 font-semibold sm:w-11" :class="[error ? 'border-danger' : 'border-line-strong', i === Math.min(code.length + 1, 6) ? 'group-focus-within:border-indigo group-focus-within:shadow-focus' : '']" aria-hidden="true">{{ code[i - 1] }}</span>
                  <input id="otp" :ref="setCodeBox" :value="code" class="absolute inset-0 size-full cursor-text opacity-0" inputmode="numeric" autocomplete="one-time-code" maxlength="12" :aria-invalid="!!error || undefined" aria-describedby="otp-hint" :disabled="busy === 'code'" @input="typed">
                </div>
                <p id="otp-hint" class="mt-1.5 text-caption" :class="error ? 'text-danger' : 'text-muted'" :role="error ? 'alert' : undefined">{{ error ?? t('settingsUi.twoFactor.enterHint') }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                  <UiButton type="submit" :loading="busy === 'code'">{{ t('twoFactor.verify') }}</UiButton>
                  <UiButton variant="ghost" to="/settings/security">{{ t('ui.cancel') }}</UiButton>
                  <span class="text-caption text-muted md:ms-auto">{{ t('settingsUi.twoFactor.nothingYet') }}</span>
                </div>
              </form>
            </div>
          </div>

          <div v-if="s.n === 3 && step === 3" class="mt-3 flex flex-col items-start gap-3">
            <RecoveryCodes class="w-full" :codes="codes" wide><span class="text-caption text-muted md:ms-auto">{{ t('settingsUi.security.codesOnce') }}</span></RecoveryCodes>
            <UiCheckbox v-model="saved" :label="t('settingsUi.twoFactor.savedThem')" />
            <div class="flex flex-wrap items-center gap-2">
              <UiButton :disabled="!saved" @click="navigateTo('/settings/security')">{{ t('settingsUi.twoFactor.finish') }}</UiButton>
              <span class="text-caption text-muted">{{ t('settingsUi.twoFactor.finishHint') }}</span>
            </div>
          </div>
        </div>
      </section>
    </SettingsCard>

    <template #aside>
      <SettingsNotes :title="t('twoFactor.title')" :items="[1, 2, 3].map((n) => t(`settingsUi.security.twoFactorNote${n}`))" />
      <SettingsCard :title="t('settingsUi.twoFactor.refused')" padded>
        <dl class="flex flex-col gap-2.5 text-caption">
          <div v-for="r in refusals" :key="r"><dt class="font-medium text-danger">{{ t(`settingsUi.twoFactor.refusal.${r}.title`) }}</dt><dd class="text-muted">{{ t(`settingsUi.twoFactor.refusal.${r}.body`) }}</dd></div>
        </dl>
      </SettingsCard>
      <SettingsCard :title="t('settingsUi.twoFactor.after')" padded>
        <SettingsFacts :facts="[{ label: t('settingsUi.twoFactor.otherDevices'), value: t('settingsUi.twoFactor.staySignedIn') }, { label: t('settingsUi.twoFactor.nextSignIn'), value: t('settingsUi.twoFactor.passwordThenCode') }]" />
      </SettingsCard>
    </template>
  </SettingsFrame>
</template>
