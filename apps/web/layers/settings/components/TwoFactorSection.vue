<script setup lang="ts">
/** Settings → Account: two-step sign-in with an authenticator app (#36). */
const { t } = useI18n()
const session = useSessionStore()
const toast = useToast()

const enabled = computed(() => !!session.user?.two_factor)

type Step = 'password' | 'scan' | 'codes'
const open = ref(false)
const step = ref<Step>('password')
const mode = ref<'enable' | 'regenerate' | 'disable'>('enable')
const password = ref('')
const code = ref('')
const setup = ref<{ secret: string; otpauth_url: string } | null>(null)
const codes = ref<string[]>([])
const errors = reactive<{ password?: string; code?: string }>({})
const busy = ref(false)

function start(m: typeof mode.value) {
  mode.value = m
  step.value = 'password'
  password.value = ''
  code.value = ''
  setup.value = null
  codes.value = []
  errors.password = errors.code = undefined
  open.value = true
}

function fieldErrors(e: unknown): boolean {
  if (!(e instanceof ApiError) || e.status !== 422) return false
  errors.password = e.field('password') ? t('twoFactor.errors.wrongPassword') : undefined
  errors.code = e.field('code') ? t('twoFactor.errors.wrongCode') : undefined
  return true
}

async function next() {
  errors.password = errors.code = undefined
  if (step.value === 'password' && !password.value) return (errors.password = t('forms.required'))
  if ((step.value === 'scan' || mode.value === 'disable') && !code.value.trim()) return (errors.code = t('forms.required'))
  busy.value = true
  try {
    if (mode.value === 'enable' && step.value === 'password') {
      setup.value = (await call(useApi().POST('/auth/two-factor/setup', { body: { password: password.value } }))).data
      step.value = 'scan'
    } else if (mode.value === 'enable' && step.value === 'scan') {
      codes.value = (await call(useApi().POST('/auth/two-factor/confirm', { body: { code: cleanCode(code.value) } }))).data.recovery_codes
      step.value = 'codes'
      await session.load()
    } else if (mode.value === 'regenerate') {
      codes.value = (await call(useApi().POST('/auth/two-factor/recovery-codes', { body: { password: password.value } }))).data.recovery_codes
      step.value = 'codes'
    } else if (mode.value === 'disable') {
      await call(useApi().DELETE('/auth/two-factor', { body: { password: password.value, code: cleanCode(code.value) } }))
      open.value = false
      toast.success(t('twoFactor.turnedOff'))
      await session.load()
    }
  } catch (e) {
    if (!fieldErrors(e)) toast.error(t(e instanceof ApiError && e.code === 'two-factor-locked' ? 'twoFactor.errors.locked' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    busy.value = false
  }
}

function done() {
  open.value = false
  if (mode.value === 'enable') toast.success(t('twoFactor.turnedOn'))
}

const qr = computed(() => (setup.value ? qrSvg(setup.value.otpauth_url) : ''))

async function copyCodes() {
  try {
    await navigator.clipboard.writeText(codes.value.join('\n'))
    toast.success(t('twoFactor.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}

function downloadCodes() {
  const blob = new Blob([recoveryCodesFile(codes.value, session.user?.email ?? '', new Date())], { type: 'text/plain' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = 'trik-recovery-codes.txt'
  a.click()
  URL.revokeObjectURL(a.href)
}

const title = computed(() => t(`twoFactor.titles.${mode.value}`))
</script>

<template>
  <section class="mt-6 rounded-2xl border border-line bg-white p-6" aria-labelledby="two-factor">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div class="max-w-lg">
        <h2 id="two-factor" class="flex items-center gap-2 text-lg font-bold">
          {{ t('twoFactor.title') }}
          <UiBadge :tone="enabled ? 'success' : 'neutral'">{{ enabled ? t('twoFactor.on') : t('twoFactor.off') }}</UiBadge>
        </h2>
        <p class="mt-1 text-[15px] text-muted">{{ enabled ? t('twoFactor.subOn') : t('twoFactor.subOff') }}</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <UiButton v-if="!enabled" @click="start('enable')">{{ t('twoFactor.turnOn') }}</UiButton>
        <template v-else>
          <UiButton variant="secondary" @click="start('regenerate')">{{ t('twoFactor.newCodes') }}</UiButton>
          <UiButton variant="ghost" @click="start('disable')">{{ t('twoFactor.turnOff') }}</UiButton>
        </template>
      </div>
    </div>

    <UiModal v-model="open" :title="title">
      <div v-if="step === 'codes'" class="space-y-4">
        <p class="text-[15px]">{{ t('twoFactor.codesIntro') }}</p>
        <ol class="grid grid-cols-2 gap-2 rounded-xl border border-line bg-paper p-4 font-mono text-[15px]" dir="ltr">
          <li v-for="c in codes" :key="c">{{ c }}</li>
        </ol>
        <div class="flex flex-wrap gap-2">
          <UiButton variant="secondary" @click="copyCodes"><UiIcon name="copy" :size="18" />{{ t('twoFactor.copy') }}</UiButton>
          <UiButton variant="secondary" @click="downloadCodes">{{ t('twoFactor.download') }}</UiButton>
        </div>
      </div>

      <form v-else id="two-factor-form" class="space-y-5" novalidate @submit.prevent="next">
        <template v-if="step === 'password'">
          <p class="text-[15px] text-muted">{{ t(`twoFactor.passwordIntro.${mode}`) }}</p>
          <UiInput v-model="password" :label="t('auth.password')" type="password" autocomplete="current-password" dir="ltr" :error="errors.password" />
          <UiInput
            v-if="mode === 'disable'"
            v-model="code"
            :label="t('twoFactor.codeOrRecovery')"
            inputmode="text"
            autocomplete="one-time-code"
            dir="ltr"
            :error="errors.code"
          />
        </template>
        <template v-else-if="step === 'scan' && setup">
          <ol class="list-decimal space-y-2 ps-5 text-[15px]">
            <li>{{ t('twoFactor.scan1') }}</li>
            <li>{{ t('twoFactor.scan2') }}</li>
          </ol>
          <!-- eslint-disable-next-line vue/no-v-html -- an SVG we drew ourselves from the otpauth link (uqr) -->
          <div class="mx-auto w-52 rounded-xl border border-line bg-white p-2" role="img" :aria-label="t('twoFactor.qrLabel')" v-html="qr" />
          <details class="text-sm text-muted">
            <summary class="cursor-pointer font-semibold">{{ t('twoFactor.cantScan') }}</summary>
            <p class="mt-2">{{ t('twoFactor.typeKey') }}</p>
            <p class="mt-2 rounded-lg bg-paper px-3 py-2 font-mono text-[15px] break-all text-ink" dir="ltr">{{ groupSecret(setup.secret) }}</p>
          </details>
          <UiInput v-model="code" :label="t('twoFactor.code')" inputmode="numeric" autocomplete="one-time-code" dir="ltr" :hint="t('twoFactor.codeHint')" :error="errors.code" />
        </template>
      </form>

      <template #footer>
        <UiButton v-if="step === 'codes'" @click="done">{{ t('twoFactor.saved') }}</UiButton>
        <template v-else>
          <UiButton variant="ghost" @click="open = false">{{ t('ui.cancel') }}</UiButton>
          <UiButton type="submit" form="two-factor-form" :variant="mode === 'disable' ? 'danger' : 'primary'" :loading="busy">
            {{ mode === 'disable' ? t('twoFactor.turnOff') : step === 'scan' ? t('twoFactor.verify') : t('twoFactor.continue') }}
          </UiButton>
        </template>
      </template>
    </UiModal>
  </section>
</template>
