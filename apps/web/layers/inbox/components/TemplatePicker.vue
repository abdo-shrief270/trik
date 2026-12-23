<script setup lang="ts">
import type { components } from '~/types/api'
import {
  allFilled, fillBody, idempotencyKeeper, pickableTemplates, templatePayload, templateSendFailure,
  type TemplatePayload, type TemplateSupport,
} from '../utils/templates'

type Template = components['schemas']['Template']

/**
 * Shown in place of the text box once the 24-hour window has closed (W18): the number's approved templates (the
 * customer's language first) beside the chosen one: its values {{1}}…{{n}}, a live preview and what it is billed as.
 * On a phone (`sheet`) the values follow under the list.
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
  /** What the first values start from (the customer's name, the order's number): shown in the fields, to be checked. */
  defaults?: string[]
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
const search = ref('')
const found = computed(() => {
  const q = search.value.trim().toLowerCase()
  return q ? items.value.filter((i) => `${i.template.name} ${excerpt(i.support, i.template)}`.toLowerCase().includes(q)) : items.value
})
const sendable = computed(() => found.value.filter((i) => i.support.ok))
const unsupported = computed(() => found.value.filter((i) => !i.support.ok))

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
  const known = (props.defaults ?? []).slice(0, item.support.count)
  values.value = Array.from({ length: item.support.count }, (_, i) => known[i] ?? '')
  filled.value = known.some(Boolean)
  sendError.value = null
  notice.value = null
  keys.reset()
  nextTick(() => {
    inputs.value[Math.max(0, values.value.findIndex((v) => !v))]?.focus()
    if (props.sheet) form.value?.scrollIntoView({ block: 'nearest' })
  })
}
const filled = ref(false)
const form = ref<HTMLFormElement | null>(null)
const isChosen = (tpl: Template) => chosen.value?.template.name === tpl.name && chosen.value?.template.language === tpl.language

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
const category = (tpl: Template) => {
  const c = String(tpl.category ?? '').toLowerCase()
  return c === 'marketing' || c === 'utility' || c === 'authentication' ? t(`inbox.templates.category.${c}`) : ''
}
const line = (tpl: Template) => [langLabel(tpl.language), category(tpl)].filter(Boolean).join(' · ')
const varLabel = (i: number) => t('inbox.templates.value', { v: `{{${i}}}` })
</script>

<template>
  <div class="space-y-2.5">
    <p :role="justClosed ? 'alert' : undefined" class="flex items-start gap-2 rounded-card border border-warning/30 bg-warning-bg px-3 py-2 text-caption text-warning">
      <UiIcon :name="justClosed ? 'alert' : 'info'" :size="16" class="mt-px shrink-0" />{{ t(justClosed ? 'inbox.templates.justClosed' : 'inbox.windowClosed') }}
    </p>

    <!-- states before a list -->
    <p v-if="state === 'forbidden'" class="rounded-card bg-surface-sunken px-3 py-2.5 text-muted">{{ t('inbox.templates.noPermission') }}</p>
    <p v-else-if="state === 'no-number'" class="rounded-card bg-surface-sunken px-3 py-2.5 text-muted">{{ t('inbox.errors.no-number') }}</p>
    <div v-else-if="state === 'loading'" class="space-y-2" aria-busy="true" :aria-label="t('inbox.templates.loading')">
      <UiSkeleton v-for="i in 3" :key="i" class="h-12 w-full" />
    </div>
    <div v-else-if="state === 'error'" role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-card bg-danger-bg px-3 py-2.5 text-danger">
      <span>{{ t('inbox.templates.loadFailed') }} {{ loadError ? explain(loadError) : '' }}</span>
      <UiButton variant="secondary" size="sm" @click="load(true)">{{ t('inbox.tryAgain') }}</UiButton>
    </div>
    <div v-else-if="!items.length" class="rounded-card border border-dashed border-line px-4 py-4 text-center">
      <p class="font-semibold">{{ t('inbox.templates.emptyTitle') }}</p>
      <p class="mt-1 text-caption text-muted">{{ t('inbox.templates.emptyBody') }}</p>
      <UiButton to="/settings/whatsapp" variant="secondary" size="sm" class="mt-3">{{ t('inbox.templates.manage') }}</UiButton>
    </div>

    <div v-else class="grid gap-3" :class="sheet ? '' : 'md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]'">
      <!-- the list -->
      <div class="min-w-0">
        <p v-if="notice" role="alert" class="mb-2 flex items-start gap-2 rounded-control bg-warning-bg px-2.5 py-1.5 text-caption text-warning">
          <UiIcon name="alert" :size="15" class="mt-0.5 shrink-0" />{{ notice }}
        </p>
        <div class="mb-1.5 flex items-center justify-between gap-2">
          <h3 id="tpl-list" class="text-caption font-semibold">{{ t('inbox.templates.pick') }}</h3>
          <button type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" @click="load(true)">{{ t('inbox.templates.refresh') }}</button>
        </div>
        <UiSearchField v-if="items.length > 6" v-model="search" class="mb-2" :label="t('inbox.templates.search')" :placeholder="t('inbox.templates.search')" />
        <ul class="relative space-y-1.5" :class="sheet ? '' : 'max-h-[34dvh] overflow-y-auto'" aria-labelledby="tpl-list">
          <li v-for="item in sendable" :key="`${item.template.name}:${item.template.language}`">
            <button
              type="button"
              class="w-full rounded-control border px-2.5 py-1.5 text-start transition-colors duration-fast max-md:min-h-12"
              :class="isChosen(item.template) ? 'border-indigo bg-surface-selected' : 'border-line bg-surface hover:bg-surface-hover'"
              :aria-pressed="isChosen(item.template)"
              :title="excerpt(item.support, item.template)"
              data-template
              @click="choose(item)"
            >
              <span class="block truncate font-medium rtl:text-end" dir="ltr">{{ item.template.name }}</span>
              <span class="block truncate text-caption text-muted">{{ line(item.template) }}</span>
            </button>
          </li>
          <li v-for="item in unsupported" :key="`u:${item.template.name}:${item.template.language}`" class="rounded-control border border-line bg-surface-page px-2.5 py-1.5 text-muted" :title="reason(item.support)">
            <span class="block truncate font-medium rtl:text-end" dir="ltr">{{ item.template.name }}</span>
            <span class="block text-caption">{{ line(item.template) }} · {{ reason(item.support) }}</span>
          </li>
        </ul>
        <p v-if="!found.length" class="text-caption text-muted">{{ t('inbox.templates.noMatch') }}</p>
        <p v-else-if="!sendable.length" class="mt-1.5 text-caption text-muted">{{ t('inbox.templates.noneSendable') }}</p>
      </div>

      <!-- the chosen template: values and preview -->
      <p v-if="!chosen && !sheet" class="grid place-items-center rounded-card border border-dashed border-line px-4 py-6 text-center text-caption text-muted">{{ t('inbox.templates.pickHint') }}</p>
      <form v-else-if="chosen" ref="form" class="relative min-w-0 space-y-2.5 rounded-card border border-line p-3" :class="sheet ? '' : 'max-h-[40dvh] overflow-y-auto'" :aria-label="t('inbox.templates.formLabel')" data-template-form @submit.prevent="submit">
        <div v-if="chosen.support.count" class="grid grid-cols-2 gap-2" :class="chosen.support.count > 2 ? 'md:grid-cols-3' : ''">
          <UiInput v-for="i in chosen.support.count" ref="inputs" :key="i" v-model="values[i - 1]" :label="varLabel(i)" dir="auto" required />
        </div>
        <p class="text-caption text-muted">{{ chosen.support.count ? `${filled ? t('inbox.templates.filled') : ''} ${ready ? '' : t('inbox.templates.fillAll')}`.trim() : t('inbox.templates.noValues') }}</p>
        <div>
          <p class="mb-1 text-caption text-muted">{{ t('inbox.templates.preview') }}</p>
          <div class="rounded-card border border-indigo/20 bg-surface-selected px-3 py-2 leading-relaxed">
            <p v-if="chosen.support.header" class="mb-1 font-semibold" dir="auto">{{ chosen.support.header }}</p>
            <p class="break-words whitespace-pre-wrap" dir="auto">{{ preview }}</p>
            <p v-if="chosen.support.footer" class="mt-1 text-caption text-muted" dir="auto">{{ chosen.support.footer }}</p>
            <div v-if="chosen.support.buttons.length" class="mt-2 flex flex-wrap gap-1.5">
              <span v-for="b in chosen.support.buttons" :key="b" class="rounded-control border border-outline bg-surface px-2.5 py-0.5 text-caption font-medium" dir="auto">{{ b }}</span>
            </div>
          </div>
        </div>
        <p v-if="sendError" role="alert" class="flex items-start gap-2 rounded-control bg-danger-bg px-2.5 py-1.5 text-caption text-danger">
          <UiIcon name="alert" :size="15" class="mt-0.5 shrink-0" />{{ sendError }}
        </p>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-caption text-muted">{{ category(chosen.template) ? t('inbox.templates.billedAs', { category: category(chosen.template) }) : '' }}</span>
          <UiButton type="submit" :size="sheet ? 'md' : 'sm'" class="ms-auto" :disabled="!ready" :loading="sending" data-send-template><UiIcon name="send" :size="14" />{{ t(sendError ? 'inbox.tryAgain' : 'inbox.templates.send') }}</UiButton>
        </div>
      </form>
    </div>
  </div>
</template>
