<script setup lang="ts">
// Opened from "Confirm your new email" (Identity module, AccountSecurity::requestEmailChange), on any device, signed in or not.
definePageMeta({ layout: 'auth', auth: 'public', authTopLogo: true })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
const token = typeof route.query.token === 'string' ? route.query.token : ''
const state = ref<'working' | 'done' | 'invalid' | 'failed'>('working')
const email = ref('')
const failure = ref('')
const title = computed(() => t(`verify.change.${state.value}Title`))
useHead({ title: () => `${title.value} · ${t('brand.name')}` })

async function confirm() {
  if (!token) return void (state.value = 'invalid')
  state.value = 'working'
  try {
    email.value = (await call(useApi().POST('/auth/email/confirm', { body: { token } }), { quiet401: true })).data.email
    state.value = 'done'
    if (session.user) await session.load().catch(() => {}) // the new address, in the account menu
  } catch (e) {
    // used, expired or unknown: asking again with the same link will not help
    state.value = e instanceof ApiError && e.status === 422 ? 'invalid' : 'failed'
    failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  }
}
onMounted(confirm)
</script>

<template>
  <div>
    <span v-if="state === 'done'" class="grid size-12 place-items-center rounded-pill bg-success-bg text-success"><UiIcon name="check" :size="22" /></span>
    <div role="status"><h1 class="font-display text-display font-bold tracking-[-0.02em]" :class="state === 'done' ? 'mt-4' : ''">{{ title }}</h1></div>
    <div v-if="state === 'working'" class="mt-5"><UiSpinner :size="22" /></div>
    <template v-else-if="state === 'done'">
      <p class="mt-2 text-muted">{{ t('verify.change.doneBody') }} <bdi class="font-semibold break-all text-ink">{{ email }}</bdi></p>
      <UiButton :to="session.user ? '/' : { path: '/sign-in', query: { email } }" size="lg" block class="mt-6">{{ session.user ? t('verify.continue') : t('auth.signIn') }}</UiButton>
    </template>
    <template v-else>
      <p class="mt-2 text-muted">{{ state === 'invalid' ? t('verify.change.invalidBody') : failure }}</p>
      <UiButton v-if="state === 'failed'" size="lg" block class="mt-6" @click="confirm">{{ t('ui.error.retry') }}</UiButton>
      <UiButton v-else to="/settings/profile" size="lg" block class="mt-6">{{ t('verify.change.again') }}</UiButton>
    </template>
  </div>
</template>
