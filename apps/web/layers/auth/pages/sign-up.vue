<script setup lang="ts">
definePageMeta({ layout: 'auth', auth: 'guest' })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
useHead({ title: () => `${t('auth.signUp')} · ${t('brand.name')}` })

// From a team invitation link (/invite/[token]): the email is the invited one and no workspace is created.
const invitation = computed(() =>
  typeof route.query.invitation === 'string' && /^[A-Za-z0-9_-]{43}$/.test(route.query.invitation) ? route.query.invitation : null,
)
const invitedEmail = typeof route.query.email === 'string' ? route.query.email : ''

// The terms and privacy policy are on the marketing site: Arabic at the root, English under /en.
const { locale } = useI18n()
const legal = (doc: 'terms' | 'privacy') => `${useRuntimeConfig().public.siteUrl}${locale.value === 'en' ? '/en' : ''}/${doc}`

const form = reactive({ name: '', email: invitation.value ? invitedEmail : '', password: '', password_confirmation: '', workspace_name: '' })
type Field = keyof typeof form
const errors = reactive<Partial<Record<Field, string>>>({})
const failure = ref('')
const busy = ref(false)
const rulesId = useId()
// One sentence for the whole form, shown and announced once per submit; each field keeps its own message.
const summary = ref('')

function validate(): boolean {
  const check: Record<Field, FieldError | null> = {
    name: checkName(form.name),
    email: checkEmail(form.email),
    password: checkNewPassword(form.password),
    password_confirmation: !form.password_confirmation ? 'required' : form.password_confirmation !== form.password ? 'passwordMismatch' : null,
    workspace_name: invitation.value ? null : checkName(form.workspace_name),
  }
  for (const k of Object.keys(check) as Field[]) errors[k] = check[k] ? t(`forms.${check[k]}`) : undefined
  return Object.values(check).every((v) => v === null)
}

async function submit() {
  failure.value = ''
  summary.value = ''
  if (!validate()) return showErrors()
  busy.value = true
  try {
    const { workspace_name, ...account } = form
    // The language they are reading now becomes the account's (#89): Trik's emails follow it.
    const who = { ...account, name: form.name.trim(), email: form.email.trim(), locale: isAppLocale(locale.value) ? locale.value : undefined }
    await session.signUp(invitation.value ? { ...who, invitation: invitation.value } : { ...who, workspace_name: workspace_name.trim() })
    await navigateTo(invitation.value ? '/' : safeNext(route.query.next))
  } catch (e) {
    if (e instanceof ApiError && e.problem.errors) {
      for (const k of Object.keys(form) as Field[]) {
        const key = serverFieldKey(e.field(k))
        errors[k] = key ? t(key) : undefined
      }
      if (e.field('invitation')) failure.value = t('invite.errors.invitation-invalid')
      await showErrors()
    } else {
      failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
    }
  } finally {
    busy.value = false
  }
}

async function showErrors() {
  const n = errorCount(errors)
  await nextTick() // the alert leaves and comes back, so a second failed submit is announced too
  summary.value = n ? t('forms.summary', { n }, n) : ''
  await nextTick()
  focusFirstInvalid()
}
</script>

<template>
  <div>
    <h1 class="font-display text-h1 font-bold tracking-[-0.03em] sm:text-display">{{ invitation ? t('invite.signUpTitle') : t('auth.signUpTitle') }}</h1>
    <p class="mt-3 text-muted">{{ invitation ? t('invite.signUpSub') : t('auth.signUpSub') }}</p>
    <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-6">{{ failure || summary }}</UiAlert>

    <form class="mt-8 space-y-5" novalidate @submit.prevent="submit">
      <UiInput v-model="form.name" :label="t('auth.name')" autocomplete="name" required :placeholder="t('auth.placeholders.name')" :error="errors.name" />
      <UiInput
        v-if="!invitation"
        v-model="form.workspace_name"
        :label="t('auth.workspaceName')"
        :hint="t('auth.workspaceHint')"
        autocomplete="organization"
        required
        :placeholder="t('auth.placeholders.workspace')"
        :error="errors.workspace_name"
      />
      <UiInput
        v-model="form.email"
        :label="t('auth.email')"
        type="email"
        autocomplete="email"
        inputmode="email"
        dir="ltr"
        required
        :placeholder="t('auth.placeholders.email')"
        :readonly="!!invitation && !!invitedEmail"
        :hint="invitation ? t('invite.emailHint') : undefined"
        :error="errors.email"
      />
      <div class="flex flex-col gap-2">
        <UiInput v-model="form.password" :label="t('auth.password')" type="password" autocomplete="new-password" dir="ltr" required :describedby="rulesId" :error="errors.password" />
        <PasswordRules :id="rulesId" :value="form.password" />
      </div>
      <UiInput v-model="form.password_confirmation" :label="t('auth.passwordConfirm')" type="password" autocomplete="new-password" dir="ltr" required :error="errors.password_confirmation" />
      <UiButton type="submit" size="lg" block :loading="busy">{{ t('auth.createAccount') }}</UiButton>
      <i18n-t keypath="auth.agree" tag="p" class="text-center text-sm text-muted">
        <template #terms>
          <a :href="legal('terms')" target="_blank" rel="noopener" class="font-semibold text-indigo hover:text-indigo-strong">{{ t('auth.terms') }}</a>
        </template>
        <template #privacy>
          <a :href="legal('privacy')" target="_blank" rel="noopener" class="font-semibold text-indigo hover:text-indigo-strong">{{ t('auth.privacy') }}</a>
        </template>
      </i18n-t>
    </form>

    <p class="mt-8 text-center text-muted">
      {{ t('auth.haveAccount') }}
      <NuxtLink to="/sign-in" class="font-semibold text-indigo hover:text-indigo-strong">{{ t('auth.signIn') }}</NuxtLink>
    </p>
  </div>
</template>
