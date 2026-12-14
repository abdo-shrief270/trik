<script setup lang="ts">
definePageMeta({ layout: false })
const { t, locale, setLocale } = useI18n()
const session = useAdminSession()
useHead({ title: () => t('signIn.title') })

const form = reactive({ email: '', password: '', code: '' })
const failure = ref('')
const busy = ref(false)

async function submit() {
  failure.value = ''
  if (!form.email || !form.password || !form.code) {
    failure.value = t('signIn.fillAll')
    return
  }
  busy.value = true
  try {
    const res = await useAdminApi().POST('/admin/session', { body: { email: form.email.trim(), password: form.password, code: form.code.replace(/\s+/g, '') } })
    if (!res.response.ok || !res.data) throw new ApiError(toProblem(res.response.status, res.error))
    session.set(res.data.data.token, res.data.data.staff)
    await navigateTo('/')
  } catch (e) {
    form.password = ''
    form.code = ''
    const status = e instanceof ApiError ? e.status : 0
    failure.value = t(status === 429 ? 'signIn.tooMany' : status === 0 ? 'errors.network' : 'signIn.failed')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="grid min-h-dvh place-items-center bg-ink-3 px-4 py-8">
    <div class="w-full max-w-sm">
      <div class="rounded-card bg-surface p-6 sm:p-8">
        <div class="flex items-center gap-2" dir="ltr">
          <BrandMark :size="28" />
          <span class="font-display text-xl font-bold" lang="en">trik</span>
          <span class="ms-auto rounded-md bg-danger px-2 py-0.5 text-xs font-bold tracking-wide text-white uppercase">{{ t('shell.staff') }}</span>
        </div>
        <h1 class="mt-6 font-display text-h2 font-bold">{{ t('signIn.title') }}</h1>
        <p class="mt-1 text-sm text-muted">{{ t('signIn.sub') }}</p>
        <UiAlert v-if="failure" tone="danger" live="assertive" class="mt-5">{{ failure }}</UiAlert>
        <form class="mt-6 space-y-4" novalidate @submit.prevent="submit">
          <UiInput v-model="form.email" :label="t('signIn.email')" type="email" inputmode="email" autocomplete="username" dir="ltr" />
          <UiInput v-model="form.password" :label="t('signIn.password')" type="password" autocomplete="current-password" dir="ltr" />
          <UiInput v-model="form.code" :label="t('signIn.code')" inputmode="numeric" autocomplete="one-time-code" dir="ltr" />
          <UiButton type="submit" block :loading="busy">{{ t('signIn.submit') }}</UiButton>
        </form>
      </div>
      <p class="on-dark mt-4 text-center">
        <button type="button" class="relative inline-flex items-center gap-1.5 rounded-control text-sm font-semibold text-mist hit-44 hover:text-white" :lang="locale === 'ar' ? 'en' : 'ar'" @click="setLocale(locale === 'ar' ? 'en' : 'ar')">
          <UiIcon name="globe" :size="16" />{{ locale === 'ar' ? 'English' : 'العربية' }}
        </button>
      </p>
    </div>
  </main>
</template>
