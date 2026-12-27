<script setup lang="ts">
// A3, and A16 once the link was asked for. The API answers the same for any email, and so does this page: it never
// says whether an address has an account.
definePageMeta({ layout: 'auth', auth: 'guest' })
const { t } = useI18n()
const route = useRoute()

const email = ref(typeof route.query.email === 'string' ? route.query.email : '')
const error = ref<string>()
const failure = ref('')
const summary = ref('')
const sent = ref(false)
useHead({ title: () => `${sent.value ? t('auth.forgotSentTitle') : t('auth.forgotTitle')} · ${t('brand.name')}` })
const busy = ref(false)
const emailInput = ref<{ focus: () => void } | null>(null)
const heading = ref<HTMLElement | null>(null)
const { show } = useAuthPanel()
const check = ref<BotCheckHandle | null>(null)

async function ask() {
  await check.value!.send((proof) => call(useApi().POST('/auth/forgot-password', { body: { email: email.value.trim(), ...proof } }), { quiet401: true }))
  startWait()
}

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
    await ask()
    sent.value = true
    show({ topLogo: true })
    await nextTick()
    heading.value?.focus()
  } catch (err) {
    failure.value = t(err instanceof ApiError ? problemMessageKey(err.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}

// Asking again: the API sends one link a minute to an address, so the button waits as long (and never says more).
const RESEND_AFTER = 60
const left = ref(0)
const resent = ref(false)
let timer: ReturnType<typeof setInterval> | undefined
function startWait() {
  const until = Date.now() + RESEND_AFTER * 1000
  clearInterval(timer)
  left.value = RESEND_AFTER
  timer = setInterval(() => {
    left.value = Math.max(0, Math.ceil((until - Date.now()) / 1000))
    if (!left.value) clearInterval(timer)
  }, 500)
}
onBeforeUnmount(() => clearInterval(timer))
const clock = computed(() => `${Math.floor(left.value / 60)}:${String(left.value % 60).padStart(2, '0')}`)

async function again() {
  failure.value = ''
  resent.value = false
  busy.value = true
  try {
    await ask()
    resent.value = true
  } catch (err) {
    failure.value = t(err instanceof ApiError ? problemMessageKey(err.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}

async function change() {
  sent.value = false
  resent.value = false
  failure.value = ''
  show({})
  await nextTick()
  emailInput.value?.focus()
}
const tip = 'flex items-start gap-2.5 px-3 py-2'
</script>

<template>
  <div v-if="sent">
    <span class="grid size-12 place-items-center rounded-pill bg-indigo-soft text-indigo-strong"><UiIcon name="mail" :size="22" /></span>
    <h1 ref="heading" tabindex="-1" class="mt-4 font-display text-display font-bold tracking-[-0.02em] outline-none">{{ t('auth.forgotSentTitle') }}</h1>
    <i18n-t keypath="auth.forgotSent" tag="p" class="mt-2 text-muted">
      <template #email><bdi class="font-semibold break-all text-ink">{{ email.trim() }}</bdi></template>
    </i18n-t>
    <UiAlert v-if="failure" tone="danger" live="assertive" class="mt-4">{{ failure }}</UiAlert>
    <ul class="mt-4 divide-y divide-line rounded-card border border-line bg-surface-page text-caption">
      <li :class="tip"><UiIcon name="clock" :size="14" class="mt-0.5 text-muted" />{{ t('auth.sentTips.wait') }}</li>
      <li :class="tip"><UiIcon name="search" :size="14" class="mt-0.5 text-muted" />{{ t('auth.sentTips.spam') }}</li>
      <li :class="tip">
        <UiIcon name="edit" :size="14" class="mt-0.5 text-muted" />
        <span>{{ t('auth.sentTips.wrong') }} <button type="button" class="relative text-indigo hit-44 hover:underline" @click="change">{{ t('auth.sentTips.change') }}</button></span>
      </li>
    </ul>
    <div class="mt-4">
      <BotCheck ref="check" lazy action="forgot_password" />
      <UiButton variant="secondary" size="lg" block :disabled="left > 0" :loading="busy" @click="again">
        <i18n-t v-if="left" keypath="auth.resendIn" tag="span"><template #time><bdi class="tabular-nums">{{ clock }}</bdi></template></i18n-t>
        <template v-else>{{ t('auth.resend') }}</template>
      </UiButton>
    </div>
    <p role="status" class="text-caption text-success" :class="resent ? 'mt-2' : ''">{{ resent ? t('auth.resent') : '' }}</p>
    <BackToSignIn />
  </div>

  <div v-else>
    <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('auth.forgotTitle') }}</h1>
    <p class="mt-2 text-muted">{{ t('auth.forgotSub') }}</p>
    <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-5">{{ failure || summary }}</UiAlert>
    <form class="mt-5 space-y-4" novalidate @submit.prevent="submit">
      <UiInput ref="emailInput" v-model="email" :label="t('auth.email')" type="email" autocomplete="email" inputmode="email" dir="ltr" required :placeholder="t('auth.placeholders.email')" :error="error" />
      <div>
        <BotCheck ref="check" action="forgot_password" />
        <UiButton type="submit" size="lg" block :loading="busy">{{ t('auth.sendLink') }}</UiButton>
      </div>
    </form>
    <p class="mt-4 flex items-start gap-2.5 rounded-card border border-line bg-surface-page px-3 py-2.5 text-caption text-muted"><UiIcon name="mail" :size="14" class="mt-0.5" />{{ t('auth.forgotNote') }}</p>
    <BackToSignIn />
  </div>
</template>
