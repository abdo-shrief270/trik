<script setup lang="ts">
import type { FeatureEffect } from '~/utils/features'

/**
 * One control action (#423, #424; H20): says what will happen and to how many, asks for a reason (always), and what
 * the action needs on top: a typed name for the drastic ones, a new email, the runbook's two identity checks, a Cairo
 * date, or one value (days, an amount, a code, a percent). When the last authenticator code is older than ten minutes
 * the dialog asks for a fresh one itself, so a dangerous action is one step; if the API still wants a code, adminCall
 * asks and retries, so an action never handles step-up. A dialog on a computer, a sheet on a phone.
 * `target` names whose account it is on. With `preview` (a feature's change) it says how many workspaces the change
 * touches, and saves only what is on screen (useFeaturePreview).
 */
export interface ActionField {
  confirmText?: string
  email?: boolean
  identityChecks?: boolean
  /** the action takes no reason (approving someone else's request: theirs is on record) */
  noReason?: boolean
  /** one more value the action needs; `valid` decides when it can be sent, `invalid` says what is wrong with it */
  value?: { label: string; hint?: string; suffix?: string; inputmode?: 'numeric' | 'decimal' | 'text'; initial?: string; valid: (text: string) => boolean; invalid?: string }
  /** a date and time, typed as Cairo time; sent to `run` as an instant (`at`) */
  date?: { label: string; hint?: string; initial?: string }
}

export interface ActionInput { reason: string; with_needs?: boolean; value?: string; at?: string; email?: string; identity_checks?: { email_code: boolean; whatsapp_code: boolean } }

/** Everything a page passes to open one. */
export interface ActionRequest {
  title: string; description: string; danger?: boolean; fields?: ActionField
  /** the button's words when the title is a question */
  submit?: string
  /** the workspace, account or code it is done to */
  target?: string
  /** a feature's change: what it would do to how many workspaces, asked before it can be sent */
  preview?: (input: { value?: string; at?: string; with_needs: boolean }) => Promise<{ data: FeatureEffect }>
  /** a need in the way is said, but can't be turned on in the same request */
  tellNeeds?: boolean
  /** `run` sends one Idempotency-Key: when no answer came, the same request can be sent again and is done once */
  resend?: boolean
  /** what it touches, counted: "47 open conversations" */
  impact?: { n: string; label: string }[]
  run: (input: ActionInput) => Promise<void>
}

const props = defineProps<ActionRequest & {
  /** our own words for a refusal (an i18n'd sentence), or null to show the server's detail */
  explain?: (problem: ApiProblem) => string | null
}>()
/** `stale`: things may no longer be as the page shows them (409, gone, or no answer): read them again. */
const emit = defineEmits<{ close: []; done: []; stale: [] }>()
const open = ref(true)
watch(open, (v) => { if (!v) emit('close') })

const { t } = useI18n()
const session = useAdminSession()
const stepUp = useStepUp()
const formId = useId()
const askCode = ref(!stepUp.fresh())
const code = ref('')
const reason = ref('')
const confirm = ref('')
const email = ref('')
const value = ref(props.fields?.value?.initial ?? '')
const at = ref(props.fields?.date?.initial ?? '')
// an Arabic keyboard types Arabic-Indic digits
const typed = computed(() => toWesternDigits(value.value))
const valueError = computed(() => (props.fields?.value && value.value.trim() !== '' && !props.fields.value.valid(typed.value) ? props.fields.value.invalid : undefined))
const atIso = computed(() => fromCairoInput(at.value))
const atError = computed(() => (atIso.value && Date.parse(atIso.value) < Date.now() ? t('ff.problems.atPast') : undefined))
const emailCode = ref(false)
const whatsappCode = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)
/** sent, and no answer came: sending it again could do it twice (a credit, a trial), so this box is over */
const unsure = ref(false)
/** what was sent when no answer came, for an action that may be sent again (`resend`): exactly this goes, nothing in the box can change */
const unanswered = shallowRef<ActionInput | null>(null)

const withNeeds = ref(false)
const asked = computed(() => ({ ...(props.fields?.value ? { value: typed.value } : {}), ...(props.fields?.date ? { at: atIso.value ?? undefined } : {}), with_needs: withNeeds.value }))
const complete = computed(() => (!props.fields?.value || props.fields.value.valid(typed.value)) && (!props.fields?.date || (!!atIso.value && !atError.value)))
const effect = useFeaturePreview(() => (props.preview && complete.value ? JSON.stringify(asked.value) : null), () => props.preview!(asked.value), (p) => props.explain?.(p) ?? null)

const ready = computed(() =>
  (props.fields?.noReason || reason.value.trim().length >= 3)
  && (!props.fields?.confirmText || sameName(confirm.value, props.fields.confirmText))
  && (!props.fields?.value || props.fields.value.valid(typed.value))
  && (!props.fields?.date || (!!atIso.value && !atError.value))
  && (!props.fields?.email || /.+@.+\..+/.test(email.value))
  && (!props.fields?.identityChecks || (emailCode.value && whatsappCode.value))
  && !unsure.value
  && (!askCode.value || code.value.length === 6)
  && (!props.preview || (effect.ready.value && (props.tellNeeds || !effect.effect.value?.needs?.length || withNeeds.value))),
)

async function send() {
  if (!ready.value || busy.value) return
  busy.value = true
  error.value = null
  try {
    if (askCode.value) {
      try {
        await stepUp.confirm(code.value)
        askCode.value = false
        code.value = ''
      } catch (e) {
        code.value = ''
        error.value = e instanceof ApiError && e.status === 422 ? t('stepUp.wrong') : t('errors.generic')
        return
      }
    }
    if (props.preview) {
      try {
        if (!(await effect.confirm())) {
          error.value = t('ff.effect.moved')
          return
        }
      } catch (e) {
        error.value = (e instanceof ApiError ? props.explain?.(e.problem) ?? e.problem.detail : null) ?? t('ff.effect.failed')
        return
      }
    }
    const input: ActionInput = unanswered.value ?? {
      reason: reason.value.trim(),
      ...(props.fields?.value ? { value: typed.value } : {}),
      ...(props.preview && withNeeds.value ? { with_needs: true } : {}),
      ...(props.fields?.date ? { at: atIso.value! } : {}),
      ...(props.fields?.email ? { email: email.value.trim() } : {}),
      ...(props.fields?.identityChecks ? { identity_checks: { email_code: emailCode.value, whatsapp_code: whatsappCode.value } } : {}),
    }
    try {
      await props.run(input)
    } catch (e) {
      const noAnswer = e instanceof ApiError && (e.status === 0 || e.status >= 500 || e.code === 'idempotency-in-progress')
      // asked again and turned away at the door (too many requests, no fresh code): still nothing is known about the first one
      const turnedAway = unanswered.value !== null && e instanceof ApiError && [401, 403, 429].includes(e.status)
      unanswered.value = props.resend && (noAnswer || turnedAway) ? input : null
      throw e
    }
    emit('done')
  } catch (e) {
    // no answer, or a broken one: it may have been done, so "try again" would be the wrong advice
    if (unanswered.value) error.value = t('actions.sendAgain')
    // the first one did go through, but its answer wasn't kept
    else if (e instanceof ApiError && e.code === 'idempotency-replay-unavailable') {
      error.value = t('actions.wentThrough')
      unsure.value = true
    }
    else if (e instanceof ApiError && (e.status === 0 || e.status >= 500)) {
      error.value = t('actions.unsure')
      unsure.value = true
    }
    else error.value = e instanceof ApiError ? (props.explain?.(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
    if (unsure.value || unanswered.value || (e instanceof ApiError && [404, 409].includes(e.status))) emit('stale')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UiSheet v-model="open" :title="plainText(title)" desktop="modal" :dismissible="!busy">
    <form :id="formId" class="flex flex-col gap-3.5" @submit.prevent="send">
      <p v-if="target" data-test="action-target"><span class="text-muted">{{ t('actions.target') }}</span> <bdi class="font-semibold break-words">{{ plainText(target) }}</bdi></p>
      <p class="text-muted">{{ plainText(description) }}</p>
      <ul v-if="impact?.length" class="grid grid-cols-2 gap-2 sm:grid-cols-3">
        <li v-for="i in impact" :key="i.label" class="rounded-card border border-line px-3 py-2"><span class="block font-semibold tabular-nums"><bdi>{{ i.n }}</bdi></span><span class="text-caption text-muted">{{ i.label }}</span></li>
      </ul>
      <slot />
      <UiInput v-if="fields?.value" v-model="value" :disabled="!!unanswered" :label="fields.value.label" :hint="fields.value.hint" :suffix="fields.value.suffix" :inputmode="fields.value.inputmode" :error="valueError" dir="ltr" autocomplete="off" />
      <HqDateTimeField v-if="fields?.date" v-model="at" :label="fields.date.label" :hint="fields.date.hint ?? t('when.cairo')" :error="atError" />
      <UiInput v-if="fields?.email" v-model="email" :label="t('actions.newEmail')" type="email" dir="ltr" />
      <template v-if="preview">
        <p v-if="!complete" class="text-caption text-muted">{{ t('ff.effect.first') }}</p>
        <template v-else>
          <FeatureImpact :effect="effect.effect.value" :busy="effect.busy.value" :failed="effect.failed.value" :reason="effect.why.value" @again="effect.again()" />
          <FeatureNeeds v-model="withNeeds" :effect="effect.effect.value" :tell="tellNeeds" />
        </template>
      </template>
      <fieldset v-if="fields?.identityChecks" class="rounded-card border border-line bg-surface-page p-3">
        <legend class="px-1 font-semibold">{{ t('actions.identity') }}</legend>
        <UiCheckbox v-model="emailCode" :label="t('actions.emailCode')" />
        <UiCheckbox v-model="whatsappCode" class="mt-2" :label="t('actions.whatsappCode')" />
      </fieldset>
      <UiInput v-if="!fields?.noReason" v-model="reason" :disabled="!!unanswered" :label="t('actions.reason')" :hint="t('actions.reasonHint')" maxlength="500" />
      <UiInput v-if="fields?.confirmText" v-model="confirm" :label="t('actions.typeName', { name: plainText(fields.confirmText) })" autocomplete="off" />
      <div v-if="askCode" class="rounded-card border border-line bg-surface-page p-3.5">
        <p class="flex items-center gap-2 font-semibold"><UiIcon name="shield" :size="16" />{{ t('stepUp.title') }}</p>
        <p class="mt-0.5 mb-2.5 text-caption text-muted">{{ t('stepUp.body') }}</p>
        <HqOtp v-model="code" :label="t('signIn.code')" hide-label />
      </div>
      <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
    </form>
    <template #footer>
      <div class="flex w-full flex-wrap items-center justify-end gap-2">
        <p class="min-w-0 flex-1 text-caption text-muted max-md:basis-full">{{ t('actions.recordedAs', { name: session.staff.value?.name ?? '' }) }}</p>
        <UiButton variant="secondary" :disabled="busy" @click="emit('close')">{{ t('workspace.cancel') }}</UiButton>
        <UiButton type="submit" :form="formId" :variant="danger ? 'danger' : 'primary'" :loading="busy" :disabled="!ready">{{ unanswered ? t('actions.again') : submit ?? title }}</UiButton>
      </div>
    </template>
  </UiSheet>
</template>
