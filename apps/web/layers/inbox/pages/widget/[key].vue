<script setup lang="ts">
import {
  checkWebchatText, isWebchatHostOpen, webchatCharactersLeft, webchatDayKind, webchatDays, webchatParentMessage, webchatParentOrigin, webchatPostTarget, webchatTextLength,
  widgetLang, widgetTheme, WEBCHAT_MAX_LINKS, WEBCHAT_MAX_TEXT, type WebchatDay, type WebchatParentMessage,
} from '../../utils/webchat'

/**
 * The website chat a shop's visitor sees (A15), made to be shown in an iframe: `/widget/<key>?lang=ar|en&theme=dark`.
 * No sign-in, no seller session (plugins/webchat-widget.client.ts), no shell. It talks only to the public website
 * chat API (composables/useWebchat.ts) and shows only what that API gives.
 *
 * The language and the theme come from the address, never from a seller's own settings on this browser: nothing
 * here writes the app's language cookie or theme choice.
 */
definePageMeta({ layout: false, auth: 'public' })

const route = useRoute()
const config = useRuntimeConfig().public
const { t, locale, loadLocaleMessages } = useI18n()

const lang = computed(() => widgetLang(route.query.lang))
const theme = computed(() => widgetTheme(route.query.theme))
// The widget's own language for this page view (the cookie is left alone: `setLocale` would write it).
if (locale.value !== lang.value) {
  await loadLocaleMessages(lang.value)
  locale.value = lang.value
}
onBeforeMount(() => document.documentElement.setAttribute('data-theme', theme.value))

const chat = useWebchat(String(route.params.key ?? ''), lang)
/** The shop, by its own name once the session says it. */
const shopName = computed(() => chat.shop.value?.name ?? null)
useHead({ title: () => shopName.value ?? t('webchat.pageTitle') })
const waiting = useDelayedLoading(() => chat.status.value === 'loading')

// ---------- the embedding page ----------

const embedded = ref(false)
let origin: string | null = null
function tell(message: WebchatParentMessage) {
  if (!embedded.value) return
  const target = webchatPostTarget(message, origin)
  if (target) window.parent.postMessage(message, target)
}
function leave(type: 'minimise' | 'close') {
  chat.away.value = true
  tell(webchatParentMessage(type))
}
function back() {
  if (chat.away.value || chat.unread.value > 0) chat.seen()
}
function onHostMessage(event: MessageEvent) {
  if (event.source !== window.parent || !isWebchatHostOpen(event.data, event.origin, origin)) return
  chat.seen()
  void nextTick(() => field.value?.focus())
}
function onVisible() {
  if (document.visibilityState !== 'hidden' && !chat.away.value) chat.seen()
}
watch(chat.unread, (count) => tell(webchatParentMessage('unread', count)))

// ---------- the conversation ----------

const days = computed(() => webchatDays(chat.messages.value))
const dayLabel = (group: WebchatDay) => {
  const kind = webchatDayKind(group.day)
  // the date is written from the day's first message (a bare YYYY-MM-DD would be read as UTC)
  return kind === 'date' ? formatDate(group.messages[0]?.created_at, lang.value, 'long') : t(`webchat.${kind}`)
}
const time = (iso: string | number) => formatTime(iso, lang.value)

const scroller = ref<HTMLElement | null>(null)
let stick = true
function onScroll() {
  const el = scroller.value
  if (el) stick = el.scrollHeight - el.scrollTop - el.clientHeight < 80
}
function toEnd(force = false) {
  if (!force && !stick) return
  void nextTick(() => {
    const el = scroller.value
    if (el) el.scrollTop = el.scrollHeight
  })
}
watch(() => chat.messages.value, () => toEnd())
watch(() => chat.pending.value.length, (n, old) => toEnd(n > old))
watch(chat.status, (s) => s === 'ready' && toEnd(true))

// One sentence per event for screen readers: a reply from the shop, going offline, being asked to wait.
const announcement = ref('')
watch(chat.lastReply, (m) => {
  if (m) announcement.value = t('webchat.newReply', { text: m.text ?? t('webchat.unsupported') })
})
watch(chat.online, (on) => {
  if (!on) announcement.value = t('webchat.offline')
})

const now = ref(Date.now())
let tick: ReturnType<typeof setInterval> | undefined
const waitLeft = computed(() => Math.max(0, Math.ceil((chat.limitedUntil.value - now.value) / 1000)))
watch(chat.limitedUntil, (until) => {
  clearInterval(tick)
  now.value = Date.now()
  if (until <= now.value) return
  announcement.value = t('webchat.limitedShort')
  tick = setInterval(() => {
    now.value = Date.now()
    if (now.value >= chat.limitedUntil.value) clearInterval(tick)
  }, 1000)
})

// ---------- the composer ----------

const field = ref<HTMLTextAreaElement | null>(null)
const draft = ref('')
/** The honeypot: a field no person sees or fills. It is sent as it is; the API drops the message of whoever filled it. */
const website = ref('')
const problem = computed(() => checkWebchatText(draft.value))
const left = computed(() => webchatCharactersLeft(draft.value))
const hint = computed(() => {
  if (problem.value === 'too-long') return { bad: true, text: t('webchat.tooLong', { max: formatNumber(WEBCHAT_MAX_TEXT, lang.value), over: formatNumber(webchatTextLength(draft.value) - WEBCHAT_MAX_TEXT, lang.value) }) }
  if (problem.value === 'too-many-links') return { bad: true, text: t('webchat.tooManyLinks', { max: formatNumber(WEBCHAT_MAX_LINKS, lang.value) }) }
  if (left.value !== null) return { bad: false, text: t('webchat.left', { n: formatNumber(left.value, lang.value) }, left.value) }
  return null
})
const canSend = computed(() => chat.status.value === 'ready' && problem.value === null && chat.online.value && waitLeft.value === 0)

function grow() {
  const el = field.value
  if (!el) return
  el.style.height = 'auto'
  el.style.height = `${Math.min(el.scrollHeight, 120)}px`
}
watch(draft, () => void nextTick(grow))

function submit() {
  // the keyboard stays in the field, whether it was sent with Enter or with the button
  field.value?.focus()
  if (!canSend.value || !chat.send(draft.value, website.value)) return
  draft.value = ''
}
function onEnter(event: KeyboardEvent) {
  if (event.shiftKey || event.isComposing) return
  event.preventDefault()
  submit()
}
/** A "not sent" message goes back into the field to be changed (what is typed there is kept, after it). */
function edit(localId: string) {
  const text = chat.discard(localId)
  if (text === null) return
  draft.value = draft.value.trim() ? `${text}\n${draft.value}` : text
  void nextTick(() => field.value?.focus())
}

// ---------- continue in WhatsApp ----------

const handoff = reactive({ working: false, url: null as string | null, error: null as 'unavailable' | 'limited' | 'network' | null })
async function continueInWhatsApp() {
  if (handoff.working) return
  handoff.working = true
  handoff.error = null
  const result = await chat.handoff()
  handoff.working = false
  if (!result.ok) {
    handoff.error = result.reason
    return
  }
  // the link stays on the card: a browser that blocks the new tab still leaves the visitor one press away
  handoff.url = result.url
  window.open(result.url, '_blank', 'noopener,noreferrer')
}

const privacyUrl = computed(() => `${config.siteUrl}${lang.value === 'en' ? '/en' : ''}/privacy`)
const stateKind = { unavailable: 'hidden', blocked: 'hidden', unreachable: 'unavailable', offline: 'offline', busy: 'soon', error: 'unavailable' } as const
const canRetryOpen = computed(() => chat.status.value === 'unreachable' || chat.status.value === 'error')

onMounted(() => {
  embedded.value = window.parent !== window
  origin = embedded.value ? webchatParentOrigin(document.referrer, window.location.ancestorOrigins) : null
  window.addEventListener('message', onHostMessage)
  document.addEventListener('visibilitychange', onVisible)
})
onBeforeUnmount(() => {
  clearInterval(tick)
  window.removeEventListener('message', onHostMessage)
  document.removeEventListener('visibilitychange', onVisible)
})
</script>

<template>
  <div :data-theme="theme" :dir="lang === 'ar' ? 'rtl' : 'ltr'" :lang="lang" class="flex h-dvh min-w-0 flex-col bg-surface-page text-ink" @pointerdown="back" @keydown="back">
    <header class="flex shrink-0 items-center gap-2.5 border-b border-line bg-surface px-3.5 py-3">
      <OutsidePicture :src="chat.shop.value?.logo" class="size-9 shrink-0 rounded-control border border-line bg-surface">
        <UiAvatar v-if="shopName" :id="shopName" :name="shopName" square size="md" aria-hidden="true" />
        <span v-else class="grid size-9 shrink-0 place-items-center rounded-control bg-indigo-soft text-indigo-strong" aria-hidden="true"><UiIcon name="chat" :size="18" /></span>
      </OutsidePicture>
      <h1 class="min-w-0 flex-1 truncate font-semibold" data-webchat-shop><bdi>{{ shopName ?? t('webchat.title') }}</bdi></h1>
      <template v-if="embedded">
        <UiButton icon="chevronDown" :label="t('webchat.minimise')" variant="ghost" size="sm" @click="leave('minimise')" />
        <UiButton icon="x" :label="t('webchat.close')" variant="ghost" size="sm" @click="leave('close')" />
      </template>
    </header>

    <main ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto overscroll-contain" :aria-busy="chat.status.value === 'loading'" @scroll.passive="onScroll">
      <UiSkeletonRows v-if="chat.status.value === 'loading'" v-show="waiting" shape="chat" :rows="4" />

      <div v-else-if="chat.status.value !== 'ready'" class="flex min-h-full items-center justify-center" data-webchat-state>
        <UiProblemState :kind="stateKind[chat.status.value]" centered :title="t(`webchat.state.${chat.status.value}.title`)" :body="t(`webchat.state.${chat.status.value}.body`)">
          <UiButton v-if="canRetryOpen" variant="secondary" @click="chat.open()">{{ t('webchat.retry') }}</UiButton>
        </UiProblemState>
      </div>

      <div v-else class="flex min-h-full flex-col gap-2.5 p-3.5">
        <!-- A log, but silent by itself: only the shop's replies are announced (the status line below), not the visitor's own messages. -->
        <div role="log" aria-live="off" :aria-label="t('webchat.log')" class="flex flex-col gap-2.5">
          <div v-if="chat.greeting.value" class="flex justify-start" data-webchat-greeting>
            <div class="max-w-4/5 min-w-0">
              <p class="rounded-3xl rounded-es-chip border border-line bg-surface px-3 py-2 wrap-anywhere whitespace-pre-wrap" dir="auto"><span class="sr-only">{{ shopName ?? t('webchat.shop') }}: </span>{{ chat.greeting.value }}</p>
              <p v-if="shopName" class="mt-0.5 truncate text-caption text-muted"><bdi>{{ shopName }}</bdi></p>
            </div>
          </div>
          <p v-else-if="days.length === 0 && chat.pending.value.length === 0" class="py-6 text-center text-muted">{{ t('webchat.empty') }}</p>

          <template v-for="group in days" :key="group.day">
            <p class="text-center text-caption text-muted">{{ dayLabel(group) }}</p>
            <div v-for="m in group.messages" :key="m.id" class="flex" :class="m.from === 'visitor' ? 'justify-end' : 'justify-start'">
              <UiAvatar v-if="m.agent" :id="m.agent" :name="m.agent" size="xs" class="me-1.5 mb-5 shrink-0 self-end" aria-hidden="true" />
              <div class="max-w-4/5 min-w-0">
                <p
                  class="rounded-3xl border px-3 py-2 wrap-anywhere whitespace-pre-wrap"
                  :class="[m.from === 'visitor' ? 'rounded-ee-chip border-transparent bg-indigo text-white' : 'rounded-es-chip border-line bg-surface', m.text === null ? 'italic' : '']"
                  dir="auto"
                ><span class="sr-only">{{ m.from === 'visitor' ? t('webchat.you') : m.agent ?? shopName ?? t('webchat.shop') }}: </span>{{ m.text ?? t('webchat.unsupported') }}</p>
                <p class="mt-0.5 text-caption text-muted" :class="m.from === 'visitor' ? 'text-end' : 'text-start'"><template v-if="m.from === 'business' && (m.agent || shopName)"><bdi aria-hidden="true">{{ m.agent ?? shopName }}</bdi> · </template><time :datetime="m.created_at">{{ time(m.created_at) }}</time><span v-if="m.id === chat.seenId.value" data-webchat-seen> · {{ t('webchat.seen') }}</span></p>
              </div>
            </div>
          </template>

          <p v-if="chat.renewed.value" class="text-center text-caption text-muted">{{ t('webchat.renewed') }}</p>

          <div v-for="p in chat.pending.value" :key="p.localId" class="flex justify-end" :data-webchat-pending="p.state">
            <div class="max-w-4/5 min-w-0">
              <p class="rounded-3xl rounded-ee-chip border border-transparent bg-indigo px-3 py-2 wrap-anywhere whitespace-pre-wrap text-white" :class="p.state === 'sending' ? 'opacity-70' : ''" dir="auto"><span class="sr-only">{{ t('webchat.you') }}: </span>{{ p.text }}</p>
              <p v-if="p.state === 'sending'" class="mt-0.5 text-end text-caption text-muted">{{ t('webchat.sending') }}</p>
              <div v-else class="mt-1 flex flex-wrap items-center justify-end gap-x-2 gap-y-1">
                <p class="flex items-center gap-1 text-caption text-danger"><UiIcon name="alert" :size="14" />{{ t('webchat.notSent') }} · {{ t(`webchat.reason.${p.reason ?? 'refused'}`) }}</p>
                <span class="flex gap-1.5">
                  <UiButton v-if="p.reason !== 'links' && p.reason !== 'too-long'" size="sm" variant="secondary" :disabled="!chat.online.value || waitLeft > 0" @click="chat.retry(p.localId)">{{ t('webchat.retry') }}</UiButton>
                  <UiButton size="sm" variant="ghost" @click="edit(p.localId)">{{ t('webchat.edit') }}</UiButton>
                </span>
              </div>
            </div>
          </div>
        </div>

        <section v-if="chat.whatsapp.value" class="mt-auto rounded-card border border-line bg-surface px-3 py-2.5" :aria-label="t('webchat.whatsapp.title')" data-webchat-handoff>
          <div class="flex items-center gap-2.5">
            <UiIcon name="chat" :size="20" class="shrink-0 text-success" />
            <div class="min-w-0 flex-1">
              <p class="font-medium">{{ t('webchat.whatsapp.title') }}</p>
              <p class="text-caption text-muted">{{ handoff.url ? t('webchat.whatsapp.ready') : t('webchat.whatsapp.body') }}</p>
            </div>
            <a
              v-if="handoff.url" :href="handoff.url" target="_blank" rel="noopener noreferrer"
              class="hit-44 relative inline-flex h-7 shrink-0 items-center gap-1.5 rounded-control border border-outline bg-surface px-2.5 text-caption font-medium whitespace-nowrap text-ink hover:bg-surface-hover"
            >{{ t('webchat.whatsapp.open') }}<UiIcon name="externalLink" :size="14" /></a>
            <UiButton v-else size="sm" variant="secondary" class="shrink-0" :loading="handoff.working" :disabled="!chat.online.value" @click="continueInWhatsApp">{{ t('webchat.whatsapp.action') }}</UiButton>
          </div>
          <p v-if="handoff.error" class="mt-1.5 text-caption text-danger" role="alert">{{ t(`webchat.whatsapp.${handoff.error}`) }}</p>
        </section>
      </div>
    </main>

    <!-- The one live region: a stable sentence per event, never the countdown. -->
    <p class="sr-only" role="status" aria-live="polite">{{ announcement }}</p>

    <footer class="shrink-0 border-t border-line bg-surface px-3 pt-2.5 pb-2">
      <template v-if="chat.status.value === 'ready'">
        <p v-if="!chat.online.value" class="mb-2 flex items-center gap-1.5 text-caption text-muted" data-webchat-offline><UiIcon name="offline" :size="14" />{{ t('webchat.offline') }}</p>
        <p v-else-if="waitLeft > 0" class="mb-2 flex items-center gap-1.5 text-caption text-muted" data-webchat-limited><UiIcon name="clock" :size="14" />{{ t('webchat.limited', { n: formatNumber(waitLeft, lang) }) }}</p>
        <form class="flex items-end gap-2" @submit.prevent="submit">
          <div class="hidden" aria-hidden="true">
            <label>Website<input v-model="website" type="text" name="website" tabindex="-1" autocomplete="off"></label>
          </div>
          <label class="flex min-w-0 flex-1 items-center rounded-3xl border bg-surface px-3 py-2 focus-within:border-indigo" :class="hint?.bad ? 'border-danger' : 'border-line-strong'">
            <span class="sr-only">{{ t('webchat.field') }}</span>
            <textarea
              ref="field" v-model="draft" rows="1" dir="auto" enterkeyhint="send" :placeholder="t('webchat.placeholder')" :aria-invalid="hint?.bad ? 'true' : undefined"
              :aria-describedby="hint ? 'webchat-hint' : undefined" class="block max-h-30 w-full min-w-0 resize-none bg-transparent outline-none placeholder:text-muted" @keydown.enter="onEnter"
            />
          </label>
          <button type="submit" :aria-label="t('webchat.send')" :title="t('webchat.send')" :aria-disabled="!canSend" class="hit-44 relative grid size-10 shrink-0 place-items-center rounded-pill bg-indigo text-white transition-colors duration-fast hover:bg-indigo-strong aria-disabled:opacity-55">
            <UiIcon name="send" :size="16" />
          </button>
        </form>
        <p v-if="hint" id="webchat-hint" class="mt-1 px-3 text-caption" :class="hint.bad ? 'text-danger' : 'text-muted'">{{ hint.text }}</p>
      </template>
      <p class="mt-2 flex items-center justify-center gap-1.5 text-caption text-muted">
        {{ t('webchat.by') }} <BrandMark tone="tile" :size="16" /> <span lang="en">{{ t('brand.name') }}</span> · <a :href="privacyUrl" target="_blank" rel="noopener noreferrer" class="underline">{{ t('webchat.privacy') }}</a>
      </p>
    </footer>
  </div>
</template>
