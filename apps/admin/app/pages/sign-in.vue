<script setup lang="ts">
/** Trik HQ sign-in (A8): email and password, then the code. One request sends all three, so a wrong password and a wrong code read the same. */
definePageMeta({ layout: false })
const { t, locale, setLocale } = useI18n()
const session = useAdminSession()
useHead({ title: () => t('signIn.title') })

const form = reactive({ email: '', password: '', code: '' })
const step = ref<1 | 2>(1)
const failure = ref('')
const busy = ref(false)
const otp = useTemplateRef<{ focus: () => void }>('otp')

async function next() {
  failure.value = ''
  if (!form.email.trim() || !form.password) {
    failure.value = t('signIn.fillBoth')
    return
  }
  step.value = 2
  await nextTick()
  otp.value?.focus()
}
function change() {
  step.value = 1
  form.code = ''
  failure.value = ''
}
async function submit() {
  if (busy.value) return
  failure.value = ''
  if (form.code.length !== 6) {
    failure.value = t('signIn.fillCode')
    return
  }
  busy.value = true
  try {
    const res = await useAdminApi().POST('/admin/session', { body: { email: form.email.trim(), password: form.password, code: form.code } })
    if (!res.response.ok || !res.data) throw new ApiError(toProblem(res.response.status, res.error))
    session.set(res.data.data.token, res.data.data.staff)
    useStepUp().mark() // signing in counts as a step-up
    await navigateTo('/')
  } catch (e) {
    form.password = ''
    form.code = ''
    step.value = 1
    const status = e instanceof ApiError ? e.status : 0
    failure.value = t(status === 429 ? 'signIn.tooMany' : status === 0 ? 'errors.network' : 'signIn.failed')
  } finally {
    busy.value = false
  }
}
const promises = ['twoStep', 'closed', 'fresh'] as const
</script>

<template>
  <main class="flex min-h-dvh flex-col bg-surface md:flex-row">
    <section class="on-dark flex flex-col bg-night px-5 py-5 text-white md:w-[36%] md:max-w-lg md:px-12 md:py-8">
      <div class="flex items-center gap-2.5"><BrandMark tone="tile" :size="32" /><span class="font-display text-title font-semibold">{{ t('shell.name') }}</span><span class="rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold">{{ t('shell.staff') }}</span></div>
      <div class="my-auto py-8 max-md:hidden">
        <p class="font-display text-display font-bold">{{ t('signIn.staffOnly') }}</p>
        <p class="mt-2 text-mist">{{ t('signIn.recorded') }}</p>
        <ul class="mt-6 divide-y divide-ink-3 border-t border-ink-3"><li v-for="p in promises" :key="p" class="flex items-start gap-2.5 py-3"><UiIcon name="check" :size="14" class="mt-1 shrink-0 text-mist" />{{ t(`signIn.promises.${p}`) }}</li></ul>
      </div>
      <p class="mt-auto text-caption text-mist max-md:hidden">{{ t('signIn.selling') }} <a href="https://app.trik.chat" class="font-medium text-white underline underline-offset-2">{{ t('signIn.toShop') }}</a></p>
    </section>

    <section class="flex flex-1 flex-col px-5 py-6 md:px-12 md:py-8">
      <div class="flex justify-end"><button type="button" class="relative inline-flex items-center gap-1.5 rounded-control text-caption font-medium text-muted hit-44 hover:text-ink" :lang="locale === 'ar' ? 'en' : 'ar'" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"><UiIcon name="globe" :size="14" />{{ locale === 'ar' ? 'English' : 'العربية' }}</button></div>
      <div class="m-auto w-full max-w-sm py-6">
        <h1 class="font-display text-display font-bold">{{ t('signIn.title') }}</h1>
        <p class="mt-1 text-muted">{{ t('signIn.steps') }}</p>
        <UiAlert v-if="failure" tone="danger" live="assertive" class="mt-5">{{ failure }}</UiAlert>

        <form v-if="step === 1" class="mt-5 flex flex-col gap-4 rounded-card border border-line p-4" novalidate @submit.prevent="next">
          <UiInput v-model="form.email" :label="t('signIn.email')" type="email" inputmode="email" autocomplete="username" dir="ltr" />
          <UiInput v-model="form.password" :label="t('signIn.password')" type="password" autocomplete="current-password" dir="ltr" />
          <UiButton type="submit" block>{{ t('signIn.continue') }}</UiButton>
        </form>
        <template v-else>
          <div class="mt-5 flex items-center gap-3 rounded-card border border-line px-4 py-3"><span class="grid size-7 shrink-0 place-items-center rounded-pill bg-success-bg text-success"><UiIcon name="check" :size="14" /></span><div class="min-w-0 flex-1"><p class="font-semibold">{{ t('signIn.emailPassword') }}</p><span class="block truncate text-caption text-muted"><bdi dir="ltr">{{ form.email }}</bdi></span></div><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="change">{{ t('signIn.change') }}</button></div>
          <form class="mt-3 flex flex-col gap-4 rounded-card border border-ink p-4" novalidate @submit.prevent="submit">
            <HqOtp ref="otp" v-model="form.code" :label="t('signIn.code')" :hint="t('signIn.codeHint')" @complete="submit" />
            <UiButton type="submit" block :loading="busy">{{ t('signIn.submit') }}</UiButton>
          </form>
        </template>
        <p class="mt-4 text-caption text-muted">{{ t('signIn.lost') }}</p>
        <div class="mt-6 border-t border-line pt-5 md:hidden"><p class="font-semibold">{{ t('signIn.staffOnly') }}</p><p class="mt-1 text-caption text-muted">{{ t('signIn.recorded') }}</p></div>
      </div>
    </section>
  </main>
</template>
