<script setup lang="ts">
import type { components } from '~/types/api'
import {
  allFilled, fillBody, idempotencyKeeper, pickableTemplates, templatePayload, templateSendFailure,
  type TemplatePayload, type TemplateSupport,
} from '../utils/templates'

type Template = components['schemas']['Template']

/**
 * Shown in place of the text box once the 24-hour window has closed: the number's approved templates (the
 * customer's language first), then a form for the body's {{1}}…{{n}} with a live preview.
 */
const props = defineProps<{
  numberId: string | null
  /** The customer's language ('ar', 'en'…): its templates come first. */
  language: string
  canTemplates: boolean
  /** The window closed while the page was open (a text send got 409 window-closed). */
  justClosed?: boolean
  /** Inside a sheet (phones): the list isn't height-limited, the sheet scrolls. */
  sheet?: boolean
  send: (template: TemplatePayload, key: string) => Promise<void>
}>()
const { t } = useI18n()
const toast = useToast()

// ---- the number's templates (cached a few minutes per number: switching chats shouldn't ask WhatsApp again)
const CACHE_MS = 5 * 60_000
const cache = useState<Record<string, { at: number; data: Template[] }>>('inbox-templates', () => ({}))
const templates = ref<Template[]>([])
const state = ref<'loading' | 'ready' | 'error' | 'forbidden' | 'no-number'>('loading')
const loadError = ref<ApiError | null>(null)

async function load(force = false) {
  const number = props.numberId
  if (!props.canTemplates) return void (state.value = 'forbidden')
  if (!number) return void (state.value = 'no-number')
  const hit = cache.value[number]
  if (!force && hit && Date.now() - hit.at < CACHE_MS) {
    templates.value = hit.data
    state.value = 'ready'
    return
  }
  state.value = 'loading'
  loadError.value = null
  try {
    const res = await withRetry(() => call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number } } })))
    if (props.numberId !== number) return
    const data = res.data ?? []
    cache.value = { ...cache.value, [number]: { at: Date.now(), data } }
    templates.value = data
    state.value = 'ready'
  } catch (e) {
    if (props.numberId !== number) return
    if (e instanceof ApiError && e.status === 403) return void (state.value = 'forbidden')
    loadError.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    state.value = 'error'
  }
}
const items = computed(() => pickableTemplates(templates.value, props.language))
const sendable = computed(() => items.value.filter((i) => i.support.ok))
const unsupported = computed(() => items.value.filter((i) => !i.support.ok))

// ---- the chosen template and its values
const chosen = ref<{ template: Template; support: Extract<TemplateSupport, { ok: true }> } | null>(null)
const values = ref<string[]>([])
const sending = ref(false)
const sendError = ref<string | null>(null)
/** Shown above the list after a send found it stale (template-not-approved): the list was fetched again. */
const notice = ref<string | null>(null)
const keys = idempotencyKeeper()
const inputs = ref<{ focus: () => void }[]>([])

watch(() => [props.numberId, props.canTemplates], () => {
  chosen.value = null
  notice.value = null
  void load()
}, { immediate: true })

function choose(item: { template: Template; support: TemplateSupport }) {
  if (!item.support.ok) return
  chosen.value = { template: item.template, support: item.support }
  values.value = Array.from({ length: item.support.count }, () => '')
  sendError.value = null
  notice.value = null
  keys.reset()
  nextTick(() => inputs.value[0]?.focus())
}
function back() {
  chosen.value = null
  sendError.value = null
}

const ready = computed(() => !!chosen.value && allFilled(values.value, chosen.value.support.count))
const preview = computed(() => (chosen.value ? fillBody(chosen.value.support.body, values.value) : ''))

function explain(e: unknown): string {
  if (!(e instanceof ApiError)) return t('errors.generic')
  const failure = templateSendFailure(e.problem)
  if (failure) return t(failure.key, failure.params ?? {})
  const specific = `inbox.errors.${e.code}`
  return t(specific) !== specific ? t(specific) : t(problemMessageKey(e.problem))
}

async function submit() {
  const c = chosen.value
  if (!c || !ready.value || sending.value) return
  const payload = templatePayload(c.template, c.support.count, values.value)
  sending.value = true
  sendError.value = null
  try {
    // the same template and values keep the same key: "Try again" can never send it twice
    await props.send(payload, keys.keyFor(payload))
    keys.reset()
    chosen.value = null
    toast.success(t('inbox.templates.sent'))
  } catch (e) {
    if (e instanceof ApiError && templateSendFailure(e.problem)?.refresh) {
      // the template is gone or no longer approved: back to a fresh list, saying why
      keys.reset()
      chosen.value = null
      notice.value = explain(e)
      void load(true)
    } else {
      sendError.value = explain(e)
    }
  } finally {
    sending.value = false
  }
}

const langLabel = (l?: string) => (l ?? '').replace('_', '-')
const reason = (s: TemplateSupport) => (s.ok ? '' : t(`inbox.templates.unsupported.${s.reason}`))
const excerpt = (s: TemplateSupport, tpl: Template) => (s.ok ? s.body : (tpl.components?.find((c) => String(c.type).toUpperCase() === 'BODY')?.text as string | undefined) ?? '')
const varLabel = (i: number) => t('inbox.templates.value', { v: `{{${i}}}` })
</script>

<template>
  <div class="space-y-3">
    <p v-if="justClosed" role="alert" class="flex items-start gap-2 rounded-xl bg-warning-bg px-4 py-3 text-body text-warning">
      <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />{{ t('inbox.templates.justClosed') }}
    </p>
    <p v-else class="flex items-start gap-2 text-sm text-muted">
      <UiIcon name="info" :size="16" class="mt-0.5 shrink-0" />{{ t('inbox.windowClosed') }}
    </p>

    <!-- states before a list -->
    <p v-if="state === 'forbidden'" class="rounded-xl bg-paper px-4 py-3 text-body text-muted">{{ t('inbox.templates.noPermission') }}</p>
    <p v-else-if="state === 'no-number'" class="rounded-xl bg-paper px-4 py-3 text-body text-muted">{{ t('inbox.errors.no-number') }}</p>
    <div v-else-if="state === 'loading'" class="space-y-2" aria-busy="true" :aria-label="t('inbox.templates.loading')">
      <UiSkeleton v-for="i in 3" :key="i" class="h-14 w-full" />
    </div>
    <div v-else-if="state === 'error'" role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-danger-bg px-4 py-3 text-body text-danger">
      <span>{{ t('inbox.templates.loadFailed') }} <span class="text-muted">{{ loadError ? explain(loadError) : '' }}</span></span>
      <UiButton variant="secondary" size="sm" @click="load(true)">{{ t('inbox.tryAgain') }}</UiButton>
    </div>

    <!-- the list -->
    <template v-else-if="!chosen">
      <p v-if="notice" role="alert" class="flex items-start gap-2 rounded-xl bg-warning-bg px-4 py-3 text-body text-warning">
        <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />{{ notice }}
      </p>
      <div v-if="!items.length" class="rounded-xl border border-dashed border-line px-4 py-5 text-center">
        <p class="font-semibold">{{ t('inbox.templates.emptyTitle') }}</p>
        <p class="mt-1 text-sm text-muted">{{ t('inbox.templates.emptyBody') }}</p>
        <UiButton to="/settings/whatsapp" variant="secondary" size="sm" class="mt-3">{{ t('inbox.templates.manage') }}</UiButton>
      </div>
      <template v-else>
        <div class="flex items-center justify-between gap-2">
          <h3 id="tpl-list" class="text-sm font-semibold">{{ t('inbox.templates.pick') }}</h3>
          <button type="button" class="text-sm font-semibold text-indigo hover:underline" @click="load(true)">{{ t('inbox.templates.refresh') }}</button>
        </div>
        <ul class="space-y-2" :class="sheet ? '' : 'max-h-[38vh] overflow-y-auto'" aria-labelledby="tpl-list">
          <li v-for="item in sendable" :key="`${item.template.name}:${item.template.language}`">
            <button
              type="button"
              class="w-full rounded-xl border border-line bg-white px-4 py-2.5 text-start hover:border-indigo focus-visible:border-indigo focus-visible:outline-none"
              @click="choose(item)"
            >
              <span class="flex items-center gap-2">
                <span class="truncate font-semibold" dir="ltr">{{ item.template.name }}</span>
                <UiBadge tone="neutral"><span dir="ltr">{{ langLabel(item.template.language) }}</span></UiBadge>
              </span>
              <span class="mt-0.5 line-clamp-2 text-sm text-muted" dir="auto">{{ excerpt(item.support, item.template) }}</span>
            </button>
          </li>
          <li v-for="item in unsupported" :key="`u:${item.template.name}:${item.template.language}`" class="rounded-xl border border-line bg-paper px-4 py-2.5 opacity-80">
            <span class="flex flex-wrap items-center gap-2">
              <span class="truncate font-semibold text-muted" dir="ltr">{{ item.template.name }}</span>
              <UiBadge tone="neutral"><span dir="ltr">{{ langLabel(item.template.language) }}</span></UiBadge>
              <UiBadge tone="warning">{{ t('inbox.templates.notSupported') }}</UiBadge>
            </span>
            <span class="mt-0.5 block text-sm text-muted">{{ reason(item.support) }}</span>
          </li>
        </ul>
        <p v-if="!sendable.length" class="text-sm text-muted">{{ t('inbox.templates.noneSendable') }}</p>
      </template>
    </template>

    <!-- the chosen template: values and preview -->
    <form v-else class="space-y-3" :aria-label="t('inbox.templates.formLabel')" @submit.prevent="submit">
      <div class="flex items-center gap-2">
        <UiButton variant="ghost" size="sm" :aria-label="t('inbox.templates.back')" @click="back">
          <UiIcon name="arrowStart" :size="16" />{{ t('inbox.templates.back') }}
        </UiButton>
        <span class="truncate font-semibold" dir="ltr">{{ chosen.template.name }}</span>
        <UiBadge tone="neutral"><span dir="ltr">{{ langLabel(chosen.template.language) }}</span></UiBadge>
      </div>

      <div class="grid gap-3 md:grid-cols-2">
        <div v-if="chosen.support.count" class="space-y-2.5">
          <UiInput
            v-for="i in chosen.support.count"
            ref="inputs"
            :key="i"
            v-model="values[i - 1]"
            :label="varLabel(i)"
            dir="auto"
            required
          />
        </div>
        <p v-else class="text-sm text-muted">{{ t('inbox.templates.noValues') }}</p>

        <div>
          <p class="mb-1.5 text-sm font-semibold">{{ t('inbox.templates.preview') }}</p>
          <div class="rounded-2xl rounded-ee-md bg-indigo-soft px-4 py-2.5 text-body leading-relaxed" aria-live="polite">
            <p v-if="chosen.support.header" class="mb-1 font-bold" dir="auto">{{ chosen.support.header }}</p>
            <p class="break-words whitespace-pre-wrap" dir="auto">{{ preview }}</p>
            <p v-if="chosen.support.footer" class="mt-1 text-xs text-muted" dir="auto">{{ chosen.support.footer }}</p>
            <div v-if="chosen.support.buttons.length" class="mt-2.5 flex flex-wrap gap-1.5">
              <span v-for="b in chosen.support.buttons" :key="b" class="rounded-lg border border-indigo/25 bg-white px-3 py-1 text-sm font-semibold text-indigo-strong" dir="auto">{{ b }}</span>
            </div>
          </div>
        </div>
      </div>

      <p v-if="sendError" role="alert" class="flex items-start gap-2 rounded-xl bg-danger-bg px-4 py-3 text-body text-danger">
        <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />{{ sendError }}
      </p>
      <div class="flex items-center justify-end gap-3">
        <span v-if="!ready && chosen.support.count" class="text-xs text-muted">{{ t('inbox.templates.fillAll') }}</span>
        <UiButton type="submit" size="sm" :disabled="!ready" :loading="sending">
          {{ sendError ? t('inbox.tryAgain') : t('inbox.templates.send') }}
        </UiButton>
      </div>
    </form>
  </div>
</template>
