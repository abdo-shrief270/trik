<script setup lang="ts">
// A6. A team invitation link (#36), opened from the email or WhatsApp. Public: the token is the secret.
definePageMeta({ layout: 'auth', auth: 'public', authPanel: 'invite' })
const { t, te, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
useHead({
  title: () => `${t('invite.title')} · ${t('brand.name')}`,
  meta: [{ name: 'referrer', content: 'no-referrer' }],
})

const token = computed(() => String(route.params.token ?? ''))
const here = computed(() => `/invite/${token.value}`)

const { data: invitation, error, status, refresh } = useAsyncData(
  `invite-${token.value}`,
  async () =>
    (await call(useApi().GET('/invitations/{token}', { params: { path: { token: token.value } } }), { quiet401: true }))
      .data,
)

const problem = computed(() => apiProblem(error.value))
const missing = computed(() => problem.value.status === 404)

// while the account is being made the form stays: the person becomes signed in halfway through
const creating = ref(false)
const user = computed(() => (creating.value ? null : session.user))
const mine = computed(
  () =>
    !!user.value &&
    !!invitation.value &&
    (user.value.email ?? '').toLowerCase() === invitation.value.email.toLowerCase(),
)
// the link was used by this address: it's their workspace now
const alreadyIn = computed(() => mine.value && invitation.value?.status === 'accepted')
const role = computed(() =>
  invitation.value?.role === 'custom' && invitation.value.custom_role
    ? invitation.value.custom_role
    : t(`roles.${invitation.value?.role ?? 'agent'}`),
)

const roleHelp = computed(() => {
  const key = `invite.roleHelp.${invitation.value?.role}`
  return te(key) ? t(key) : ''
})
const pending = computed(() => invitation.value?.status === 'pending')

const joining = ref(false)
const failure = ref('')
async function join() {
  failure.value = ''
  joining.value = true
  try {
    const res = await call(useApi().POST('/invitations/{token}/accept', { params: { path: { token: token.value } } }))
    await session.load()
    if (res.data.workspace?.id) session.selectWorkspace(res.data.workspace.id)
    await navigateTo('/')
  } catch (e) {
    failure.value = t(e instanceof ApiError ? inviteProblemKey(e.problem) : 'errors.generic')
  } finally {
    joining.value = false
  }
}

function inviteProblemKey(p: ApiProblem): string {
  return p.code.startsWith('invitation-') ? `invite.errors.${p.code}` : problemMessageKey(p)
}

async function switchAccount() {
  await session.signOut()
  await navigateTo({ path: '/sign-in', query: { next: here.value } })
}
</script>

<template>
  <div>
    <div v-if="!invitation && !error" class="space-y-4" aria-busy="true">
      <UiSkeleton class="h-10 w-3/4" /><UiSkeleton class="h-24" />
    </div>

    <!-- not the same thing: a link that does not exist, and an answer that never came -->
    <div v-else-if="error || !invitation">
      <template v-if="missing">
        <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('invite.notFoundTitle') }}</h1>
        <p class="mt-2 text-muted">{{ t('invite.notFoundBody') }}</p>
        <UiButton to="/" size="lg" block class="mt-6">{{ t('invite.home') }}</UiButton>
      </template>
      <template v-else>
        <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('invite.title') }}</h1>
        <UiAlert tone="danger" live="assertive" class="mt-4">{{ t(error ? problemMessageKey(problem) : 'errors.generic') }}</UiAlert>
        <UiButton size="lg" block class="mt-4" :loading="status === 'pending'" @click="refresh()">{{ t('ui.error.retry') }}</UiButton>
      </template>
    </div>

    <div v-else>
      <p class="text-caption font-semibold text-indigo">{{ t('invite.kicker') }}</p>
      <h1 class="mt-1 font-display text-display font-bold tracking-[-0.02em] break-words">{{ t('invite.join', { workspace: invitation.workspace.name }) }}</h1>

      <div class="mt-4 flex items-start gap-3 rounded-card border border-line bg-surface-page px-3.5 py-3">
        <UiAvatar :name="invitation.workspace.name" size="lg" square />
        <div class="min-w-0">
          <i18n-t :keypath="invitation.inviter ? 'invite.invitedAs' : 'invite.invitedOnly'" tag="p" class="break-words">
            <template #name><strong class="font-semibold">{{ invitation.inviter?.name }}</strong></template>
            <template #role><UiChip tone="info">{{ role }}</UiChip></template>
          </i18n-t>
          <p v-if="roleHelp" class="mt-0.5 text-caption text-muted">{{ roleHelp }}</p>
        </div>
      </div>

      <UiAlert v-if="failure" tone="danger" live="assertive" class="mt-4">{{ failure }}</UiAlert>

      <template v-if="alreadyIn">
        <p class="mt-4">{{ t('invite.alreadyIn') }}</p>
        <UiButton to="/" size="lg" block class="mt-4">{{ t('invite.open') }}</UiButton>
      </template>

      <UiAlert v-else-if="!pending" tone="warning" class="mt-4">{{ t(`invite.closed.${invitation.status}`) }}</UiAlert>

      <UiButton v-else-if="mine" size="lg" block class="mt-5" :loading="joining" @click="join">{{ t('invite.accept', { workspace: invitation.workspace.name }) }}</UiButton>

      <template v-else-if="user">
        <UiAlert tone="warning" class="mt-4">{{ t('invite.otherAccount', { invited: invitation.email, current: user.email }) }}</UiAlert>
        <UiButton variant="secondary" size="lg" block class="mt-4" @click="switchAccount">{{ t('invite.switchAccount') }}</UiButton>
      </template>

      <template v-else>
        <SignUpForm v-model:busy="creating" :invitation="{ token, email: invitation.email }" :done="() => navigateTo('/')" />
        <p class="mt-4 text-center"><NuxtLink :to="{ path: '/sign-in', query: { next: here, email: invitation.email } }" class="relative font-semibold text-indigo hit-44 hover:underline">{{ t('invite.haveAccount') }}</NuxtLink></p>
      </template>
      <p v-if="pending && !alreadyIn" class="mt-4 text-center text-caption text-muted">{{ t('invite.until', { date: formatDate(invitation.expires_at, locale, 'long') }) }}</p>
    </div>
  </div>
</template>
