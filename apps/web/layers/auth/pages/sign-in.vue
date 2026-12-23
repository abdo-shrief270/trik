<script setup lang="ts">
definePageMeta({ layout: 'auth', auth: 'guest' })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
useHead({ title: () => `${t('auth.signIn')} · ${t('brand.name')}` })

const email = ref(typeof route.query.email === 'string' ? route.query.email : '')
const password = ref('')
const errors = reactive<{ email?: string; password?: string }>({})
const failure = ref('')
// One sentence for the form after a submit with mistakes, announced once; each field keeps its own message.
const summary = ref('')
const busy = ref(false)
const emailInput = ref<{ focus: () => void } | null>(null)
const forgot = computed(() => ({ path: '/forgot-password', query: email.value ? { email: email.value } : {} }))
const passwordInput = ref<{ focus: () => void } | null>(null)

// Two-step sign-in: after a right password, a code from the app (or a recovery code) finishes signing in.
const challenge = ref<string | null>(null)
const code = ref('')
const useRecovery = ref(false)
const codeError = ref<string | undefined>()
const codeInput = ref<{ focus: () => void } | null>(null)
const step = computed(() => (challenge.value ? 'code' : 'password'))
const { show: showPanel } = useAuthPanel()
watch(step, (s) => showPanel({ panel: s === 'code' ? 'twoFactor' : null }))

async function submitCode() {
  failure.value = ''
  summary.value = ''
  codeError.value = code.value.trim() ? undefined : t('forms.required')
  if (codeError.value) return showCodeError()
  if (!challenge.value) return
  busy.value = true
  try {
    await session.completeTwoFactor(challenge.value, cleanCode(code.value))
    await navigateTo(safeNext(route.query.next))
  } catch (e) {
    code.value = ''
    if (e instanceof ApiError && e.status === 410) {
      // the challenge expired or ran out of tries: start again from the password
      challenge.value = null
      failure.value = t('twoFactor.errors.expired')
    } else if (e instanceof ApiError && e.status === 422) {
      codeError.value = t('twoFactor.errors.wrongCode')
      showCodeError()
    } else {
      failure.value = t(e instanceof ApiError && e.code === 'two-factor-locked' ? 'twoFactor.errors.locked' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
    }
  } finally {
    busy.value = false
  }
}

// The keyboard is usually in the code field already, so nothing would be read: the summary is the announcement.
async function showCodeError() {
  await nextTick() // the alert leaves and comes back, so a second failed submit is announced too
  summary.value = t('forms.summary', { n: 1 }, 1)
  codeInput.value?.focus()
}

function backToPassword() {
  summary.value = ''
  challenge.value = null
  code.value = ''
  codeError.value = undefined
  useRecovery.value = false
  failure.value = ''
  void nextTick(() => emailInput.value?.focus())
}

function switchCode() {
  useRecovery.value = !useRecovery.value
  code.value = ''
  codeError.value = undefined
  summary.value = ''
  void nextTick(() => codeInput.value?.focus())
}

async function submit() {
  failure.value = ''
  summary.value = ''
  errors.email = checkEmail(email.value) ? t(`forms.${checkEmail(email.value)}`) : undefined
  errors.password = password.value ? undefined : t('forms.required')
  if (errors.email || errors.password) {
    // The keyboard goes to the first field to fix; the screen reader reads its error there, once.
    const n = errorCount(errors)
    await nextTick() // the alert leaves and comes back, so a second failed submit is announced too
    summary.value = t('forms.summary', { n }, n)
    await nextTick()
    focusFirstInvalid()
    return
  }

  busy.value = true
  try {
    const next = await session.signIn(email.value.trim(), password.value)
    if (next) {
      challenge.value = next.challenge
      password.value = ''
      await nextTick()
      codeInput.value?.focus()
      return
    }
    await navigateTo(safeNext(route.query.next))
  } catch (e) {
    failure.value = t(e instanceof ApiError ? signInFailureKey(e.problem) : 'errors.generic')
    password.value = ''
    passwordInput.value?.focus()
  } finally {
    busy.value = false
  }
}
onMounted(() => emailInput.value?.focus())
</script>

<template>
  <div v-if="step === 'code'">
    <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('twoFactor.stepTitle') }}</h1>
    <p class="mt-2 text-muted">{{ useRecovery ? t('twoFactor.recoveryHint') : t('twoFactor.signInHint') }}</p>

    <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-5">{{ failure || summary }}</UiAlert>

    <form class="mt-5 space-y-4" novalidate @submit.prevent="submitCode">
      <div class="flex items-center gap-2.5 rounded-card border border-line bg-surface-page px-3 py-2">
        <UiAvatar :name="email.trim()" size="xs" />
        <bdi class="min-w-0 flex-1 truncate text-caption" dir="ltr">{{ email.trim() }}</bdi>
        <button type="button" class="relative shrink-0 text-indigo hit-44 hover:underline" @click="backToPassword">{{ t('twoFactor.notYou') }}</button>
      </div>
      <UiInput v-if="useRecovery" ref="codeInput" v-model="code" :label="t('twoFactor.recoveryCode')" autocomplete="off" required dir="ltr" :error="codeError" />
      <CodeInput v-else ref="codeInput" v-model="code" :label="t('twoFactor.code')" :error="codeError" />
      <UiButton type="submit" size="lg" block :loading="busy">{{ t('twoFactor.verify') }}</UiButton>
      <p class="flex items-start gap-2 text-caption text-muted lg:hidden"><UiIcon name="lock" :size="14" class="mt-0.5" /><span>{{ t('auth.panel.twoFactor.title') }} {{ t('auth.panel.twoFactor.body') }}</span></p>
      <div class="flex flex-wrap justify-between gap-3 font-medium">
        <button type="button" class="relative text-indigo hit-44 hover:underline" data-recovery @click="switchCode">{{ useRecovery ? t('twoFactor.useApp') : t('twoFactor.useRecovery') }}</button>
        <button type="button" class="relative text-muted hit-44 hover:text-ink" @click="backToPassword">{{ t('twoFactor.back') }}</button>
      </div>
    </form>
  </div>

  <div v-else>
    <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('auth.signInTitle') }}</h1>
    <p class="mt-2 text-muted">{{ t('auth.signInSub') }}</p>

    <UiAlert v-if="route.query.reset === '1' && !failure" tone="success" live="polite" class="mt-5">{{ t('auth.resetDone') }}</UiAlert>
    <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-5">{{ failure || summary }}</UiAlert>

    <form class="mt-5 space-y-4" novalidate @submit.prevent="submit">
      <UiInput ref="emailInput" v-model="email" :label="t('auth.email')" type="email" autocomplete="email" inputmode="email" dir="ltr" required :placeholder="t('auth.placeholders.email')" :error="errors.email" />
      <UiInput ref="passwordInput" v-model="password" :label="t('auth.password')" type="password" autocomplete="current-password" dir="ltr" required :error="errors.password">
        <template #help><NuxtLink :to="forgot" class="relative ms-auto text-caption text-indigo hit-44 hover:underline sm:hidden">{{ t('auth.forgot') }}</NuxtLink></template>
      </UiInput>
      <div class="flex justify-end max-sm:hidden"><NuxtLink :to="forgot" class="relative text-indigo hit-44 hover:underline">{{ t('auth.forgot') }}</NuxtLink></div>
      <UiButton type="submit" size="lg" block :loading="busy">{{ t('auth.signIn') }}</UiButton>
    </form>

    <p class="mt-5 text-center text-muted">
      {{ t('auth.noAccount') }}
      <NuxtLink :to="{ path: '/sign-up', query: route.query.next ? { next: route.query.next } : {} }" class="relative font-semibold text-indigo hit-44 hover:underline">{{ t('auth.signUp') }}</NuxtLink>
    </p>
  </div>
</template>
