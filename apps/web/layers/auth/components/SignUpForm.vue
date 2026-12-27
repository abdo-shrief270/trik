<script setup lang="ts">
/**
 * The form that creates an account (A2), and with `invitation` the one that joins a team (A6): then the email is the
 * invited one, read only, and no workspace is created. One password field: the eye shows what was typed.
 * `done` runs once the person is signed in. A prop and not an event: signing in changes the page around the form, and an
 * event of a form that has just left the page is dropped. `busy` (v-model) is true until then.
 */
const props = defineProps<{ invitation?: { token: string; email: string }; done: () => unknown }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { privacy, terms } = useSiteLinks()

const form = reactive({ name: '', workspace_name: '', email: props.invitation?.email ?? '', password: '' })
type Field = keyof typeof form
const errors = reactive<Partial<Record<Field, string>>>({})
const failure = ref('')
const busy = defineModel<boolean>('busy', { default: false })
const rulesId = useId()
const check = ref<BotCheckHandle | null>(null)
// One sentence for the whole form, shown and announced once per submit; each field keeps its own message.
const summary = ref('')

function validate(): boolean {
  const check: Record<Field, FieldError | null> = {
    name: checkName(form.name),
    workspace_name: props.invitation ? null : checkName(form.workspace_name),
    email: checkEmail(form.email),
    password: checkNewPassword(form.password),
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
    await check.value!.send((proof) => session.signUp({
      name: form.name.trim(),
      email: form.email.trim(),
      password: form.password,
      password_confirmation: form.password,
      // The language they are reading now becomes the account's (#89): Trik's emails follow it.
      locale: isAppLocale(locale.value) ? locale.value : undefined,
      ...(props.invitation ? { invitation: props.invitation.token } : { workspace_name: form.workspace_name.trim() }),
      ...proof,
    }))
    await props.done()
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
    <UiAlert v-if="failure || summary" tone="danger" live="assertive" class="mt-5">{{ failure || summary }}</UiAlert>
    <form class="mt-5 space-y-4" novalidate @submit.prevent="submit">
      <UiInput v-if="invitation" v-model="form.email" :label="t('auth.email')" type="email" autocomplete="username" dir="ltr" readonly :hint="t('invite.emailLocked')" :error="errors.email" />
      <UiInput v-model="form.name" :label="t('auth.name')" autocomplete="name" required :placeholder="t('auth.placeholders.name')" :error="errors.name" />
      <template v-if="!invitation">
        <UiInput v-model="form.workspace_name" :label="t('auth.workspaceName')" :hint="t('auth.workspaceHint')" autocomplete="organization" required :placeholder="t('auth.placeholders.workspace')" :error="errors.workspace_name" />
        <UiInput v-model="form.email" :label="t('auth.email')" type="email" autocomplete="email" inputmode="email" dir="ltr" required :placeholder="t('auth.placeholders.email')" :error="errors.email" />
      </template>
      <div class="flex flex-col gap-2">
        <UiInput v-model="form.password" :label="t('auth.password')" type="password" autocomplete="new-password" dir="ltr" required :describedby="rulesId" :error="errors.password" />
        <PasswordRules :id="rulesId" :value="form.password" />
      </div>
      <div>
        <BotCheck ref="check" action="register" />
        <UiButton type="submit" size="lg" block :loading="busy">{{ invitation ? t('invite.createAndJoin') : t('auth.createAccount') }}</UiButton>
      </div>
      <i18n-t keypath="auth.agree" tag="p" class="text-caption text-muted max-sm:text-center">
        <template #terms><a :href="terms" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('auth.terms') }}</a></template>
        <template #privacy><a :href="privacy" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('auth.privacy') }}</a></template>
      </i18n-t>
    </form>
  </div>
</template>
