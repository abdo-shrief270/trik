<script setup lang="ts">
/**
 * A new request to Trik support. The app adds where you were and the last problem's code (shown here, so nothing is
 * sent unseen): never customer data. What is typed is kept in memory while the tab is open, for this person only, so folding the panel or
 * following a guide loses nothing.
 */
const props = defineProps<{ from: string | null }>()
const { t } = useI18n()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const version = useRuntimeConfig().public.appVersion as string
const draft = useState(`support-draft:${session.user?.id}`, () => ({ subject: '', body: '' }))
const errors = reactive<{ subject?: string; body?: string }>({})
const failure = ref('')
const busy = ref(false)
const form = ref<HTMLFormElement | null>(null)
// one key per request as written: pressing Send again after a lost answer does not open a second one
let key: { of: string; id: string } | null = null

const check = (v: string) => (v.trim().length >= 3 ? undefined : v.trim() ? t('support.tooShort') : t('forms.required'))
async function send() {
  failure.value = ''
  errors.subject = check(draft.value.subject)
  errors.body = check(draft.value.body)
  if (errorCount(errors)) {
    const n = errorCount(errors)
    await nextTick() // the alert leaves and comes back, so a second failed submit is announced too
    failure.value = t('forms.summary', { n }, n)
    await nextTick()
    if (form.value) focusFirstInvalid(form.value)
    return
  }
  busy.value = true
  try {
    const subject = draft.value.subject.trim()
    const body = draft.value.body.trim()
    const of = `${session.workspaceId}\n${subject}\n${body}`
    if (key?.of !== of) key = { of, id: crypto.randomUUID() }
    const created = (await call(useApi().POST('/support/tickets', {
      params: { header: { 'Idempotency-Key': key.id, ...(session.workspaceId ? { 'X-Workspace-Id': session.workspaceId } : {}) } },
      body: { subject, body, context: { route: props.from, app_version: version || null, problem_code: lastProblem.code, request_id: lastProblem.request_id } },
    }))).data
    draft.value = { subject: '', body: '' }
    toast.success(t('support.sent'))
    await router.push(`/support/${created.id}`)
  } catch (e) {
    failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form ref="form" class="flex flex-col gap-3" novalidate @submit.prevent="send">
    <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    <UiInput v-model="draft.subject" :label="t('support.subject')" :placeholder="t('support.subjectHint')" maxlength="200" required :error="errors.subject" />
    <UiTextarea v-model="draft.body" :label="t('support.body')" :rows="6" :maxlength="5000" dir="auto" required :error="errors.body" />
    <p class="text-caption text-muted">{{ t('support.contextNote') }}</p>
    <ul class="flex flex-wrap gap-1.5">
      <li v-if="from"><UiChip tone="mute"><i18n-t keypath="support.context.page" tag="span"><template #page><bdi dir="ltr">{{ from }}</bdi></template></i18n-t></UiChip></li>
      <li v-if="version"><UiChip tone="mute">{{ t('support.context.version', { version }) }}</UiChip></li>
      <li><UiChip tone="mute"><i18n-t v-if="lastProblem.code" keypath="support.context.error" tag="span"><template #code><bdi dir="ltr">{{ lastProblem.code }}</bdi></template></i18n-t><template v-else>{{ t('support.context.noError') }}</template></UiChip></li>
    </ul>
    <UiButton type="submit" block :loading="busy">{{ t('support.send') }}</UiButton>
  </form>
</template>
