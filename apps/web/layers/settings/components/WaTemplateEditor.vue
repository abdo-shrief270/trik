<script setup lang="ts">
import { numberName, type WaNumber } from '../utils/whatsappSetup'
import {
  BUTTON_TYPES,
  LIMITS,
  TEMPLATE_LANGUAGES,
  checkTemplate,
  draftFromTemplate,
  emptyButton,
  emptyDraft,
  fitExamples,
  isDraft,
  issueFor,
  nextVariable,
  previewTemplate,
  problemsFrom,
  statusKey,
  templateStatusTone,
  suggestionText,
  templateRequest,
  templateVariables,
  variableCount,
  type ButtonType,
  type EditorDraft,
  type EditorSide,
  type ManagedTemplate,
  type TemplateIssue,
} from '../utils/whatsappTemplates'

/**
 * The template editor (#52): category, language, an optional header (text, or a picture, video or document
 * placeholder), the message with its numbered values and an example for each, a footer and buttons (quick reply, an
 * https link, a phone number), beside a live preview. The checks WhatsApp makes run while typing; a draft can be
 * saved with mistakes, sending for approval cannot.
 */
const props = defineProps<{ template: ManagedTemplate | null; numbers: WaNumber[]; numberId: string }>()
const emit = defineEmits<{ saved: [template: ManagedTemplate, submitted: boolean]; cancel: []; remove: [template: ManagedTemplate]; side: [EditorSide] }>()
const { t, te, locale } = useI18n()

const existing = computed(() => props.template)
/** WhatsApp has seen it: the name, language and number are fixed; it can only be sent again. */
const sentBefore = computed(() => !!existing.value && !isDraft(existing.value))
const draft = reactive<EditorDraft>(existing.value ? draftFromTemplate(existing.value) : emptyDraft(props.numberId || props.numbers[0]?.id || '', locale.value === 'en' ? 'en' : 'ar'))
watch(() => variableCount(draft.body), (n) => (draft.examples = fitExamples(draft.examples, n)), { immediate: true })

const check = computed(() => checkTemplate(draft))
const served = ref<TemplateIssue[]>([])
const tried = ref<'draft' | 'submit' | null>(null)
/** What stops a draft from being saved: it needs a home, a valid name and some text. */
const draftBlockers = computed(() => check.value.errors.filter((e) => ['number-missing', 'name-invalid', 'body-missing', 'body-too-long'].includes(e.code)))
const shownErrors = computed(() => [...(tried.value === 'draft' ? draftBlockers.value : tried.value === 'submit' ? check.value.errors : []), ...served.value])
const issueText = (i: TemplateIssue) => (te(`whatsapp.manager.issues.${i.code}`) ? t(`whatsapp.manager.issues.${i.code}`, { max: formatNumber(LIMITS.body, locale.value) }) : t('whatsapp.manager.issues.other'))
const fieldError = (field: string) => {
  const i = issueFor(shownErrors.value, field)
  return i ? issueText(i) : undefined
}
const preview = computed(() => previewTemplate(draft))
const texts = (list: TemplateIssue[]) => [...new Set(list.map(issueText))]
watchEffect(() => emit('side', { preview: preview.value, errors: texts(check.value.errors), warnings: texts(check.value.warnings) }))
// what was typed and not saved is never lost silently
const written = ref(JSON.stringify(draft))
const dirty = computed(() => JSON.stringify(draft) !== written.value)
// opened by a link before the numbers arrived: a new template gets its number then
watch(() => props.numbers.length, () => {
  if (draft.number_id || existing.value) return
  const clean = !dirty.value
  draft.number_id = props.numberId || props.numbers[0]?.id || ''
  if (clean) written.value = JSON.stringify(draft)
})
useUnsavedGuard(() => dirty.value && !done)
let done = false
defineExpose({ dirty })
const bodyLength = computed(() => [...draft.body].length)

// literal {{n}} can't sit in the copy (vue-i18n reads braces): built here
const v = (n: number) => `{{${n}}}`
const VARS = '{{1}}, {{2}}…'
const bodyBox = ref<HTMLElement | null>(null)
async function addVariable() {
  const el = bodyBox.value?.querySelector('textarea')
  const token = nextVariable(draft.body)
  const at = el && document.activeElement === el ? el.selectionStart : draft.body.length
  const before = draft.body.slice(0, at)
  draft.body = `${before}${before && !/\s$/.test(before) ? ' ' : ''}${token} ${draft.body.slice(at).replace(/^\s/, '')}`
  await nextTick()
  el?.focus()
}

const headerHasValue = computed(() => draft.headerFormat === 'text' && templateVariables(draft.headerText).length > 0)
const countOf = (type: ButtonType) => draft.buttons.filter((b) => b.type === type).length
const canAdd = (type: ButtonType) => draft.buttons.length < LIMITS.buttons && (type === 'quick_reply' || countOf(type) < (type === 'url' ? LIMITS.urlButtons : LIMITS.phoneButtons))
const addButton = (type: ButtonType) => draft.buttons.push(emptyButton(type))

const numberOptions = computed(() => props.numbers.map((n) => ({ value: n.id ?? '', label: n.test ? `${numberName(n)} (${t('whatsapp.list.test')})` : numberName(n) })))
const languageOptions = computed(() => [...new Set([...TEMPLATE_LANGUAGES, draft.language])].map((l) => ({ value: l, label: te(`whatsapp.manager.languages.${l}`) ? t(`whatsapp.manager.languages.${l}`) : l })))
const categoryOptions = computed(() => (['utility', 'marketing', ...(draft.category === 'authentication' ? (['authentication'] as const) : [])] as const).map((c) => ({ value: c, label: t(`whatsapp.manager.categories.${c}`) })))
const headerOptions = computed(() => (['none', 'text', 'image', 'video', 'document'] as const).map((f) => ({ value: f, label: t(`whatsapp.manager.header.${f}`) })))
const buttonTypeOptions = computed(() => BUTTON_TYPES.map((b) => ({ value: b, label: t(`whatsapp.manager.buttons.types.${b}`) })))
const onTest = computed(() => !!props.numbers.find((n) => n.id === draft.number_id)?.test)

const saving = ref<'draft' | 'submit' | null>(null)
const formError = ref('')
const summary = ref<HTMLElement | null>(null)
const ERRORS = new Set(['template-exists', 'template-not-editable', 'template-edit-unsupported', 'template-refused', 'templates-unavailable', 'number-disconnected', 'capability-unsupported'])
async function save(submit: boolean) {
  if (saving.value) return
  tried.value = submit ? 'submit' : 'draft'
  served.value = []
  formError.value = ''
  if ((submit ? check.value.errors : draftBlockers.value).length) {
    await nextTick()
    summary.value?.focus()
    return
  }
  saving.value = submit ? 'submit' : 'draft'
  try {
    const body = templateRequest(draft, submit)
    const { data } = existing.value
      ? await call(useApi().PATCH('/whatsapp/templates/{template}', {
          params: { ...inWorkspace(), path: { template: existing.value.id } },
          // a template WhatsApp has seen keeps its name and language
          body: sentBefore.value ? { category: body.category, header: body.header, body: body.body, examples: body.examples, footer: body.footer, buttons: body.buttons, submit } : body,
        }))
      : await call(useApi().POST('/whatsapp/templates', { params: inWorkspaceOnce(), body }))
    done = true
    emit('saved', data, submit)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'template-invalid') served.value = problemsFrom(e.problem.extra).errors
    else if (e instanceof ApiError && e.status === 422 && e.problem.errors) served.value = Object.keys(e.problem.errors).map((field) => ({ code: field === 'name' ? 'name-invalid' : 'other', field }))
    else formError.value = t(e instanceof ApiError && ERRORS.has(e.code) ? `whatsapp.manager.errors.${e.code}` : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
    await nextTick()
    summary.value?.focus()
  } finally {
    saving.value = null
  }
}
</script>

<template>
  <section aria-labelledby="wa-editor-title" data-template-editor>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <button type="button" class="mb-1 inline-flex min-h-11 items-center gap-1.5 text-caption text-indigo hover:underline desk:hidden" @click="emit('cancel')">
          <UiIcon name="arrowStart" :size="16" />{{ t('whatsapp.manager.back') }}
        </button>
        <h3 id="wa-editor-title" class="flex flex-wrap items-center gap-2 text-title font-semibold">
          {{ t(existing ? (sentBefore ? 'whatsapp.manager.editSent' : 'whatsapp.manager.editDraft') : 'whatsapp.templates.newTitle') }}
          <UiChip v-if="existing" :tone="CHIP[templateStatusTone(existing.status)] ?? 'mute'">{{ t(`whatsapp.manager.status.${statusKey(existing.status)}`) }}</UiChip>
          <UiChip v-if="onTest" tone="info">{{ t('whatsapp.list.test') }}</UiChip>
        </h3>
      </div>
    </header>

    <UiAlert v-if="existing?.status === 'rejected' && (existing.rejection?.reason || suggestionText(existing, locale))" class="mt-4" tone="danger" :title="t('whatsapp.manager.rejected.title')">
      <span v-if="existing.rejection?.reason" class="block">{{ t('whatsapp.manager.rejected.reason') }} <span dir="ltr" class="font-mono text-caption">{{ existing.rejection.reason }}</span></span>
      <span class="block" dir="auto">{{ suggestionText(existing, locale) }}</span>
    </UiAlert>
    <UiAlert v-else-if="sentBefore" class="mt-4" tone="info">{{ t('whatsapp.manager.sentNote') }}</UiAlert>
    <UiAlert v-if="onTest" class="mt-4" tone="info">{{ t('whatsapp.manager.testNote') }}</UiAlert>

    <form id="wa-template-editor" class="mt-4 min-w-0 space-y-5" novalidate @submit.prevent="save(true)">
        <div v-if="shownErrors.length || formError" ref="summary" tabindex="-1" role="alert" class="rounded-control bg-danger-bg px-4 py-3 text-body text-danger outline-none" data-editor-errors>
          <p class="font-semibold">{{ formError || t(tried === 'draft' ? 'whatsapp.manager.errors.draft' : 'whatsapp.manager.errors.fix') }}</p>
          <ul v-if="shownErrors.length" class="mt-1 list-disc space-y-0.5 ps-5">
            <li v-for="(e, i) in shownErrors" :key="i">{{ issueText(e) }}</li>
          </ul>
        </div>

        <fieldset class="grid gap-4 sm:grid-cols-2">
          <legend class="sr-only">{{ t('whatsapp.manager.sections.basics') }}</legend>
          <UiSelect v-if="numbers.length > 1" v-model="draft.number_id" class="sm:col-span-2" :label="t('whatsapp.templates.number')" :options="numberOptions" :disabled="!!existing" :error="fieldError('number_id')" />
          <UiInput v-model="draft.name" class="sm:col-span-2" dir="ltr" autocomplete="off" :label="t('whatsapp.templates.name')" :hint="sentBefore ? t('whatsapp.manager.nameFixed') : t('whatsapp.templates.nameRule')" :readonly="sentBefore" :error="fieldError('name')" />
          <UiSelect v-model="draft.language" :label="t('whatsapp.templates.language')" :options="languageOptions" :disabled="sentBefore" />
          <UiSelect v-model="draft.category" :label="t('whatsapp.templates.category')" :options="categoryOptions" :hint="t(`whatsapp.manager.categoryHint.${draft.category}`)" />
        </fieldset>

        <fieldset class="space-y-4">
          <legend class="sr-only">{{ t('whatsapp.manager.sections.header') }}</legend>
          <UiSelect v-model="draft.headerFormat" :label="t('whatsapp.manager.header.label')" :options="headerOptions" />
          <template v-if="draft.headerFormat === 'text'">
            <UiInput v-model="draft.headerText" dir="auto" :label="t('whatsapp.manager.header.text')" :hint="t('whatsapp.manager.header.textHint', { v: v(1) })" :error="fieldError('header.text')" />
            <UiInput v-if="headerHasValue" v-model="draft.headerExample" dir="auto" :label="t('whatsapp.templates.example', { v: v(1) })" :error="fieldError('header.example')" />
          </template>
          <UiInput v-else-if="draft.headerFormat !== 'none'" v-model="draft.headerExample" dir="ltr" type="url" inputmode="url" :label="t('whatsapp.manager.header.sample')" :hint="t('whatsapp.manager.header.sampleHint')" placeholder="https://" />
        </fieldset>

        <fieldset class="space-y-4">
          <legend class="sr-only">{{ t('whatsapp.manager.sections.body') }}</legend>
          <div ref="bodyBox">
            <UiTextarea v-model="draft.body" dir="auto" :rows="6" :label="t('whatsapp.templates.body')" :hint="t('whatsapp.templates.bodyHint', { vars: VARS })" :error="fieldError('body')" />
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <UiButton variant="secondary" size="sm" data-add-variable @click="addVariable"><UiIcon name="plus" :size="14" />{{ t('whatsapp.manager.addValue', { v: nextVariable(draft.body) }) }}</UiButton>
            <span class="text-caption" :class="bodyLength > LIMITS.body ? 'font-semibold text-danger' : 'text-muted'" dir="ltr">{{ formatNumber(bodyLength, locale) }} / {{ formatNumber(LIMITS.body, locale) }}</span>
          </div>
          <div v-if="draft.examples.length">
            <p class="text-caption font-medium">{{ t('whatsapp.manager.examples') }}</p>
            <p class="text-caption text-muted">{{ t('whatsapp.manager.examplesHint') }}</p>
            <div class="mt-2 grid gap-3 sm:grid-cols-2">
              <UiInput v-for="(_, i) in draft.examples" :key="i" v-model="draft.examples[i]" dir="auto" :label="t('whatsapp.templates.example', { v: v(i + 1) })" :error="tried === 'submit' && !draft.examples[i]?.trim() ? t('forms.required') : undefined" />
            </div>
          </div>
          <UiInput v-model="draft.footer" dir="auto" :label="t('whatsapp.templates.footer')" :hint="t('whatsapp.manager.footerHint')" :error="fieldError('footer')" />
        </fieldset>

        <fieldset>
          <legend class="text-caption font-semibold">{{ t('whatsapp.manager.sections.buttons') }}</legend>
          <p class="mt-0.5 text-caption text-muted">{{ t('whatsapp.manager.buttons.hint') }}</p>
          <p v-if="fieldError('buttons') && issueFor(shownErrors, 'buttons')?.code === 'too-many-buttons'" class="mt-1 text-caption text-danger">{{ t('whatsapp.manager.issues.too-many-buttons') }}</p>
          <ul v-if="draft.buttons.length" class="mt-3 space-y-3">
            <li v-for="(b, i) in draft.buttons" :key="i" class="rounded-control border border-line p-3" data-editor-button>
              <div class="grid gap-3 sm:grid-cols-2">
                <UiSelect v-model="b.type" :label="t('whatsapp.manager.buttons.type', { n: formatNumber(i + 1, locale) })" :options="buttonTypeOptions" />
                <UiInput v-model="b.text" dir="auto" :label="t('whatsapp.manager.buttons.text')" :error="issueFor(shownErrors, `buttons.${i}`)?.code === 'button-invalid' ? t('whatsapp.manager.issues.button-invalid') : undefined" />
                <UiInput v-if="b.type === 'url'" v-model="b.url" class="sm:col-span-2" dir="ltr" type="url" inputmode="url" placeholder="https://" :label="t('whatsapp.manager.buttons.url')" :hint="t('whatsapp.manager.buttons.urlHint', { v: v(1) })" :error="fieldError(`buttons.${i}.url`)" />
                <UiInput v-if="b.type === 'url' && templateVariables(b.url).length" v-model="b.example" class="sm:col-span-2" dir="ltr" :label="t('whatsapp.manager.buttons.urlExample', { v: v(1) })" :error="fieldError(`buttons.${i}.example`)" />
                <UiInput v-if="b.type === 'phone_number'" v-model="b.phone_number" class="sm:col-span-2" dir="ltr" type="tel" inputmode="tel" placeholder="+201012345678" :label="t('whatsapp.manager.buttons.phone')" :error="fieldError(`buttons.${i}.phone_number`)" />
              </div>
              <UiButton class="mt-2" variant="ghost" size="sm" :aria-label="t('whatsapp.manager.buttons.removeOne', { n: formatNumber(i + 1, locale) })" @click="draft.buttons.splice(i, 1)"><UiIcon name="trash" :size="14" />{{ t('whatsapp.manager.buttons.remove') }}</UiButton>
            </li>
          </ul>
          <div class="mt-3 flex flex-wrap gap-2">
            <UiButton v-for="type in BUTTON_TYPES" :key="type" variant="secondary" size="sm" :disabled="!canAdd(type)" :data-add-button="type" @click="addButton(type)">
              <UiIcon name="plus" :size="14" />{{ t(`whatsapp.manager.buttons.add.${type}`) }}
            </UiButton>
          </div>
        </fieldset>
      </form>

    <footer class="mt-5 flex flex-wrap items-center gap-2 border-t border-line pt-3.5">
      <UiButton type="submit" form="wa-template-editor" :loading="saving === 'submit'" :disabled="saving === 'draft'" data-submit-template>{{ t(sentBefore ? 'whatsapp.manager.resubmit' : 'whatsapp.templates.submit') }}</UiButton>
      <UiButton v-if="!sentBefore" variant="secondary" :loading="saving === 'draft'" :disabled="saving === 'submit'" data-save-draft @click="save(false)">{{ t('whatsapp.manager.saveDraft') }}</UiButton>
      <UiButton variant="ghost" :disabled="!!saving" @click="emit('cancel')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="existing" class="ms-auto" variant="danger-quiet" :disabled="!!saving" @click="emit('remove', existing)"><UiIcon name="trash" :size="16" />{{ t('whatsapp.manager.delete') }}</UiButton>
    </footer>
  </section>
</template>
