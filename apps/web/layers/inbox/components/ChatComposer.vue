<script setup lang="ts">
import type { Conversation } from '../composables/useInbox'
import { useQuickReplies, type QuickReply } from '../composables/useInboxTools'
import { windowLeft } from '../utils/inbox'
import { humanAgentOpen, replyOpen, textLimit, windowOpen, type TemplatePayload } from '../utils/templates'
import { giveBack, replyDrafts } from '../utils/drafts'
import { ATTACH_ACCEPT, CAPTION_MAX, type MediaFile } from '../utils/attachments'
import { applyMention, applyQuickReply, filterPeople, filterQuickReplies, mentionIds, mentionQuery, slashQuery, type Person } from '../utils/tools'

/**
 * The reply box (W1, W18, W19): "Reply" or an internal note, with quick replies (/), mentions (@), a file, the
 * suggested reply, a payment link and a new order in one row of tools. Once the 24-hour window has closed on
 * WhatsApp the approved templates take its place. What is typed is kept per conversation while the page is open.
 *
 * On a phone (W1B-M) it is one row: "+" (every tool, the note, what a reply costs), the box and Send. A line above it
 * shows only when it matters: someone else is typing, the window is about to close or has closed, a note is written.
 */
export interface Collision { text: string; by: string | null; preview: string | null; file?: MediaFile | null }

const props = defineProps<{
  conversation: Conversation
  canReply: boolean
  /** May write internal notes (inbox.notes.create). */
  canNote?: boolean
  canTemplates: boolean
  /** The customer's language, for the template picker and quick replies. */
  language: string
  /** A text send just got 409 window-closed. */
  justClosed?: boolean
  sendTemplate: (template: TemplatePayload, key: string) => Promise<void>
  /** Saves a note; false when it failed (the text stays in the box). */
  saveNote?: (body: string, mentions: string[]) => Promise<boolean>
  /** The team, for `@` mentions. */
  people?: Person[]
  /** Teammates in this conversation right now (their names). */
  presence?: { typing: string[]; viewing: string[] }
  /** A reply met 409 conversation-changed: someone else answered first. */
  collision?: Collision | null
  canCreateOrder?: boolean
  /** The order a payment link can be made for (null: none, or this person may not). */
  canPaymentLink?: boolean
  /** Products of the catalogue can be sent here (features, permission, WhatsApp). */
  canProducts?: boolean
  /** May ask for a suggested reply (`ai.assist.use`). */
  canAssist?: boolean
  /** The conversation is this person's already: nothing to take over. */
  mine?: boolean
  /** What a template's values start from (the customer, the order). */
  templateValues?: string[]
}>()
const emit = defineEmits<{
  send: [text: string, file: MediaFile | null]
  typing: [boolean]
  sendAnyway: [text: string, file: MediaFile | null]
  review: []
  windowClosed: []
  createOrder: []
  paymentLink: []
  products: []
  takeOver: []
}>()
const { optIn } = useFeatures()
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()

const channel = computed(() => props.conversation.channel ?? 'whatsapp')
const NOTE_MAX = 4000
const text = ref('')
const box = ref<HTMLTextAreaElement | null>(null)

// Reply to the customer, or a note for the team. The mode is per conversation and always starts at "Reply".
const mode = ref<'reply' | 'note'>('reply')
const modes = computed(() => [{ value: 'reply', label: t('inbox.reply') }, { value: 'note', label: t('inbox.noteTab') }] as const)
const noting = computed(() => !!props.canNote && (mode.value === 'note' || !props.canReply))
const noteText = ref('')
const noteBox = ref<HTMLTextAreaElement | null>(null)
const savingNote = ref(false)
const picked = ref<string[]>([])

// The window countdown ticks every 30 s: an open window flips to the template picker within 30 s of closing.
// closes_at is an instant (ISO with offset), so the browser's time zone never changes the countdown.
const now = ref(Date.now())
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => (now.value = Date.now()), 30_000)))
onBeforeUnmount(() => clearInterval(timer))

const open = computed(() => replyOpen(channel.value, props.conversation.window, now.value))
/** Messenger and Instagram after the 24 hours: still possible, as a person. */
const asAgent = computed(() => open.value && !windowOpen(props.conversation.window, now.value) && humanAgentOpen(props.conversation.window, now.value))
const left = computed(() => windowLeft(props.conversation.window?.closes_at, now.value))
/** Two hours or less: worth a line of its own on a phone. */
const closingSoon = computed(() => open.value && !!left.value && left.value.hours < 2)
const disabled = computed(() => !props.canReply || !open.value)

// A file (feature `media`, WhatsApp only): uploaded when it is picked; the text goes with it as its caption.
const attachment = useAttachment()
const picking = ref<HTMLInputElement | null>(null)
const canAttach = computed(() => optIn('media') && channel.value === 'whatsapp')
function onFile(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file) void attachment.pick(file).then(() => box.value?.focus())
}
/** WhatsApp gives a voice note or a sticker no caption: the text then follows as its own message. */
const captioned = computed(() => !!attachment.file.value && !['audio', 'sticker'].includes(attachment.file.value.sent_as))
const max = computed(() => (captioned.value ? CAPTION_MAX : textLimit(channel.value)))
const tooLong = computed(() => text.value.length > max.value)
const ready = computed(() => !disabled.value && !tooLong.value && !attachment.uploading.value && (attachment.active.value ? !!attachment.file.value : !!text.value.trim()))

// The suggested reply (feature `ai_assist`): the assistant reads WhatsApp chats only.
const assist = useReplyAssist(() => props.conversation.id)
const canSuggest = computed(() => !!props.canAssist && optIn('ai_assist') && channel.value === 'whatsapp')
let suggested = ''
function useSuggestion(value: string) {
  // in place of the suggestion before it; what the person typed themselves stays, above it
  text.value = text.value.trim() === suggested ? value : giveBack(text.value.trimEnd(), value)
  suggested = value.trim()
  assist.close()
  nextTick(() => {
    resize()
    box.value?.focus()
  })
}

/** What goes out: one message, or the file first and then its words when they cannot be its caption. */
const parts = (value: string, file: MediaFile | null): [string, MediaFile | null][] => (file && value && !captioned.value ? [['', file], [value, null]] : [[value, file]])

function submit() {
  const value = text.value.trim()
  if (!ready.value) return
  const file = attachment.file.value
  for (const [words, media] of parts(value, file)) emit('send', words, media)
  text.value = ''
  attachment.clear()
  missing.value = []
  stopTyping()
  nextTick(resize)
}

async function submitNote() {
  const body = noteText.value.trim()
  if (!body || body.length > NOTE_MAX || savingNote.value || !props.saveNote) return
  savingNote.value = true
  try {
    if (await props.saveNote(body, mentionIds(body, props.people ?? [], picked.value))) {
      noteText.value = ''
      picked.value = []
      nextTick(resize)
    }
  } finally {
    savingNote.value = false
  }
}

// ---------- the pickers: `/` quick replies in a reply, `@` team members in a note ----------
const pickerId = useId()
const quick = useQuickReplies()
const slash = ref<{ start: number; query: string } | null>(null)
const at = ref<{ start: number; query: string } | null>(null)
const active = ref(0)
const rendering = ref(false)
/** Variables the inserted quick reply had no value for (the customer has no order, no tracking link…). */
const missing = ref<string[]>([])

const replies = computed(() => (slash.value ? filterQuickReplies(quick.list.value, slash.value.query) : []))
const people = computed(() => (at.value ? filterPeople(props.people ?? [], at.value.query, session.user?.id) : []))
const picker = computed<'quick' | 'people' | null>(() => (slash.value && !noting.value ? 'quick' : at.value && noting.value && people.value.length ? 'people' : null))
const count = computed(() => (picker.value === 'quick' ? replies.value.length : picker.value === 'people' ? people.value.length : 0))
watch([() => slash.value?.query, () => at.value?.query], () => (active.value = 0))

function track() {
  const el = noting.value ? noteBox.value : box.value
  if (!el) return
  const caret = el.selectionStart ?? el.value.length
  if (noting.value) {
    at.value = mentionQuery(el.value, caret)
    slash.value = null
  } else {
    at.value = null
    slash.value = slashQuery(el.value, caret)
    if (slash.value) void quick.load()
  }
}
/** The quick replies button: a / at the caret, which opens the same list as typing it. */
async function openQuick() {
  const el = box.value
  if (!el) return
  const at = el.selectionStart ?? text.value.length
  const before = text.value.slice(0, at)
  const slashed = `${before}${!before || /\s$/.test(before) ? '' : ' '}/`
  text.value = slashed + text.value.slice(at)
  await nextTick()
  el.focus()
  el.setSelectionRange(slashed.length, slashed.length)
  track()
}
function closePicker() {
  slash.value = null
  at.value = null
}

async function pickReply(r: QuickReply) {
  const hit = slash.value
  if (!hit || rendering.value) return
  rendering.value = true
  try {
    const res = await quick.render(props.conversation.id!, r.id, props.language === 'en' ? 'en' : 'ar')
    const el = box.value
    const caret = el?.selectionStart ?? hit.start + hit.query.length + 1
    const next = applyQuickReply(text.value, hit.start, Math.max(caret, hit.start), res.text)
    text.value = next.text
    missing.value = res.missing
    closePicker()
    await nextTick()
    resize()
    el?.focus()
    el?.setSelectionRange(next.caret, next.caret)
  } catch (e) {
    closePicker()
    if (e instanceof ApiError && e.code === 'window-closed') {
      text.value = ''
      emit('windowClosed')
    } else toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    rendering.value = false
  }
}

async function pickPerson(p: Person) {
  const hit = at.value
  const el = noteBox.value
  if (!hit || !el) return
  const next = applyMention(noteText.value, hit.start, el.selectionStart ?? noteText.value.length, p.name)
  noteText.value = next.text
  if (!picked.value.includes(p.id)) picked.value = [...picked.value, p.id]
  closePicker()
  await nextTick()
  resize()
  el.focus()
  el.setSelectionRange(next.caret, next.caret)
}

function onKey(e: KeyboardEvent) {
  if (picker.value && !e.isComposing) {
    if (e.key === 'Escape') {
      // Esc closes the list, not the chat
      e.preventDefault()
      e.stopPropagation()
      return closePicker()
    }
    if (count.value && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
      e.preventDefault()
      active.value = (active.value + (e.key === 'ArrowDown' ? 1 : count.value - 1)) % count.value
      return
    }
    if (count.value && (e.key === 'Enter' || e.key === 'Tab') && !e.shiftKey) {
      e.preventDefault()
      if (picker.value === 'quick') void pickReply(replies.value[active.value]!)
      else void pickPerson(people.value[active.value]!)
      return
    }
  }
  // Enter sends, Shift+Enter is a new line. IME composition (e.g. some keyboards) never sends.
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
    e.preventDefault()
    if (noting.value) void submitNote()
    else submit()
  }
}

// ---------- "is typing" for the team (never for notes: a note is not a reply about to go out) ----------
let idle: ReturnType<typeof setTimeout> | undefined
function stopTyping() {
  clearTimeout(idle)
  emit('typing', false)
}
function onInput() {
  resize()
  track()
  if (noting.value) return
  emit('typing', !!text.value.trim())
  clearTimeout(idle)
  idle = setTimeout(stopTyping, 6_000)
}
onBeforeUnmount(() => clearTimeout(idle))

function resize() {
  for (const el of [box.value, noteBox.value]) {
    if (!el) continue
    el.style.height = 'auto'
    // an empty box keeps its rows: a long placeholder does not make it taller
    if (el.value) el.style.height = `${Math.min(el.scrollHeight, 200)}px`
  }
}

// The customer wrote while the picker was showing: back to the text box, and say why.
const reopened = ref(false)
watch(open, (isOpen, was) => {
  reopened.value = isOpen && was === false
  if (isOpen) nextTick(resize)
})

// What was typed stays with its conversation (and the person) while the tab is open: switching chats, or looking at
// another page, loses nothing. In memory only, never stored.
const draftKey = (id: string | undefined) => `${session.user?.id}:${id}`
function keepDraft(id: string | undefined) {
  if (!id) return
  const file = attachment.file.value
  if (text.value.trim() || noteText.value.trim() || file) replyDrafts.set(draftKey(id), { text: text.value, note: noteText.value, file })
  else replyDrafts.delete(draftKey(id))
}
function restoreDraft(id: string | undefined) {
  const kept = id ? replyDrafts.get(draftKey(id)) : undefined
  text.value = kept?.text ?? ''
  noteText.value = kept?.note ?? ''
  attachment.clear()
  if (kept?.file) attachment.restore(kept.file)
}
restoreDraft(props.conversation.id)
onMounted(resize)
onBeforeUnmount(() => keepDraft(props.conversation.id))
watch(() => props.conversation.id, (id, before) => {
  keepDraft(before)
  restoreDraft(id)
  picked.value = []
  missing.value = []
  mode.value = 'reply'
  reopened.value = false
  closePicker()
  nextTick(resize)
})
watch(mode, () => {
  closePicker()
  stopTyping()
  nextTick(resize)
})
// Someone else answered first: the reply comes back into the box, to send anyway or to change.
watch(() => props.collision, (c) => {
  if (!c) return
  mode.value = 'reply'
  // before what was typed since, never lost
  text.value = giveBack(c.text, text.value)
  if (c.file && !attachment.active.value) attachment.restore(c.file)
  nextTick(resize)
})
function sendAnyway() {
  // what is in the box now (it may have been edited since), not the text that was first refused
  const value = text.value.trim()
  if (!ready.value) return
  const file = attachment.file.value
  const out = parts(value, file)
  text.value = ''
  attachment.clear()
  stopTyping()
  for (const [words, media] of out) emit('sendAnyway', words, media)
  nextTick(resize)
}

// Phones: the templates open in a sheet, so the conversation stays in view behind the closed-window note.
const md = useBreakpoint('md')
const sheet = ref(false)
watch([open, () => props.conversation.id, md], () => (sheet.value = false))
async function sendFromSheet(template: TemplatePayload, key: string) {
  await props.sendTemplate(template, key)
  sheet.value = false
}

// Phones: "+" holds every tool. It closes first, so the box (or a file picker, a dialog) can take over.
const more = ref(false)
watch([md, () => props.conversation.id], () => (more.value = false))
async function use(tool: () => unknown) {
  more.value = false
  await nextTick()
  tool()
}
const names = (list: string[]) => list.join(locale.value === 'ar' ? '، ' : ', ')
async function focusNote() {
  if (!props.canNote) return false
  mode.value = 'note'
  await nextTick()
  noteBox.value?.focus()
}
/** The rows of the "+" sheet: the same tools, checks and feature flags as the row from 768 px. */
const phoneTools = computed(() => [
  ...(open.value ? [{ id: 'quick', icon: 'note' as const, label: t('inbox.tools.quick'), run: openQuick, attrs: { 'data-quick': '' } }] : []),
  ...(open.value && canAttach.value ? [{ id: 'attach', icon: 'clip' as const, label: t('inbox.tools.attach'), run: () => picking.value?.click(), disabled: attachment.uploading.value, attrs: { 'data-attach': '' } }] : []),
  ...(open.value && canSuggest.value ? [{ id: 'suggest', icon: 'sparkle' as const, label: t('inbox.tools.suggest'), run: () => assist.suggest(), attrs: { 'data-suggest': '' } }] : []),
  ...(props.canProducts && open.value ? [{ id: 'products', icon: 'box' as const, label: t('inbox.tools.products'), run: () => emit('products'), attrs: { 'data-products': '' } }] : []),
  ...(props.canPaymentLink && open.value ? [{ id: 'payment', icon: 'card' as const, label: t('inbox.tools.payment'), run: () => emit('paymentLink'), attrs: { 'data-payment': '' } }] : []),
  ...(props.canCreateOrder ? [{ id: 'order', icon: 'orders' as const, label: t('ops.chatOrder.action'), run: () => emit('createOrder'), attrs: { 'data-create-order': '' } }] : []),
  ...(props.canNote ? [{ id: 'note', icon: 'eyeOff' as const, label: t('inbox.noteTab'), hint: t('inbox.notes.teamOnly'), run: focusNote, attrs: { 'data-mode': 'note' } }] : []),
] as { id: string; icon: IconName; label: string; hint?: string; disabled?: boolean; run: () => unknown; attrs: Record<string, string> }[])
defineExpose({
  focus: async () => {
    if (props.canReply) mode.value = 'reply'
    await nextTick()
    ;(noting.value ? noteBox.value : box.value)?.focus()
  },
  focusNote,
})
</script>

<template>
  <div class="shrink-0 border-t border-line bg-surface px-3 pt-2 pb-2.5 md:px-3.5 md:pb-3" data-composer>
    <!-- Who else is here: a teammate writing a reply is the thing to know before writing one -->
    <div v-if="presence?.typing.length" class="mb-2 flex items-center gap-2 rounded-control bg-warning-bg px-2.5 py-1.5 text-caption text-warning" data-presence="typing">
      <span class="ui-typing shrink-0" aria-hidden="true"><span /><span /><span /></span>
      <p class="min-w-0 flex-1"><span class="font-semibold">{{ t(presence.typing.length > 1 ? 'inbox.presence.typingMany' : 'inbox.presence.typing', { names: names(presence.typing) }) }}</span><span v-if="canReply && !mine">{{ ` ${t('inbox.typingWait')}` }}</span></p>
      <button v-if="canReply && !mine" type="button" class="relative shrink-0 font-medium text-indigo hit-44 hover:underline" data-take-over @click="emit('takeOver')">{{ t('inbox.takeOver') }}</button>
    </div>
    <p v-else-if="md && presence?.viewing.length" class="mb-1.5 flex items-center gap-1.5 text-caption text-muted" data-presence="viewing">
      <UiIcon name="eye" :size="14" />{{ t(presence.viewing.length > 1 ? 'inbox.presence.viewingMany' : 'inbox.presence.viewing', { names: names(presence.viewing) }) }}
    </p>

    <SuggestedReply v-if="canSuggest && assist.open.value && !noting && canReply && open" :assist="assist" @use="useSuggestion" />

    <div v-if="md" class="mb-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-caption">
      <span class="flex items-center gap-1">
        <span v-if="canNote && canReply" role="group" :aria-label="t('inbox.notes.modeLabel')" class="flex gap-4" data-mode-toggle>
          <button v-for="m in modes" :key="m.value" type="button" :aria-pressed="mode === m.value" class="relative border-b-2 pb-0.5 text-body hit-44" :class="mode === m.value ? 'border-indigo font-semibold text-indigo' : 'border-transparent text-muted hover:text-ink'" :data-mode="m.value" @click="mode = m.value">{{ m.label }}</button>
        </span>
        <span v-else class="font-semibold">{{ noting ? t('inbox.noteTab') : t('inbox.reply') }}</span>
        <UiHelp v-if="canNote" :title="t('help.notes.title')" :text="t('help.notes.body')" :href="helpUrl('inbox-notes', locale)" side="top" />
      </span>
      <span v-if="noting" class="flex items-center gap-1.5 font-medium text-warning"><UiIcon name="eyeOff" :size="14" />{{ t('inbox.notes.teamOnly') }}</span>
      <span v-else-if="!open || left" class="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-muted">
        <template v-if="open && left"><UiIcon name="clock" :size="14" />{{ t('inbox.windowLeft', { h: left.hours, m: String(left.minutes).padStart(2, '0') }) }}</template>
        <!-- what a reply costs right now (#135): free for how long, billed, or a template -->
        <FreeReplyChip v-if="channel === 'whatsapp'" compact :window="conversation.window" :now="now" :number-id="open ? conversation.number_id : undefined" />
        <UiHelp :title="t('help.window.title')" :text="t('help.window.body')" :href="helpUrl('message-window', locale)" side="top" />
      </span>
    </div>

    <!-- a phone: a note says so in its own bar, with the way back to the customer; else only a window about to close -->
    <div v-else-if="noting" class="mb-1.5 flex items-center justify-between gap-3 text-caption" data-note-bar>
      <p class="flex min-w-0 items-center gap-1.5 text-warning"><UiIcon name="eyeOff" :size="14" class="shrink-0" /><span class="truncate"><span class="font-semibold">{{ t('inbox.noteTab') }}</span> · {{ t('inbox.notes.teamOnly') }}</span></p>
      <button v-if="canReply" type="button" class="relative shrink-0 font-medium text-indigo hit-44" data-mode="reply" @click="mode = 'reply'">{{ t('inbox.notes.backToReply') }}</button>
    </div>
    <p v-else-if="closingSoon && left" class="mb-1.5 flex items-center gap-1.5 text-caption text-warning" data-closing-soon><UiIcon name="clock" :size="14" />{{ t('inbox.windowLeft', { h: left.hours, m: String(left.minutes).padStart(2, '0') }) }}</p>

    <!-- A note for the team: amber, never lime, and it says who sees it -->
    <form v-if="noting" class="relative rounded-card border border-warning/40 bg-warning-bg focus-within:border-warning" @submit.prevent="submitNote">
      <ComposerPicker v-if="picker === 'people'" :id="pickerId" :label="t('inbox.mentions.pick')" :items="people" :active="active" @pick="pickPerson" @hover="active = $event">
        <template #default="{ item }">
          <UiAvatar :id="item.id" :name="item.name" size="xs" /><span class="truncate" dir="auto">{{ item.name }}</span>
        </template>
      </ComposerPicker>
      <label for="note" class="sr-only">{{ t('inbox.notes.boxLabel') }}</label>
      <textarea
        id="note"
        ref="noteBox"
        v-model="noteText"
        rows="2"
        dir="auto"
        aria-autocomplete="list"
        :aria-controls="picker === 'people' ? pickerId : undefined"
        :aria-activedescendant="picker === 'people' ? `${pickerId}-${active}` : undefined"
        :placeholder="t('inbox.notes.placeholder')"
        :aria-invalid="noteText.length > NOTE_MAX || undefined"
        class="block max-h-[200px] w-full resize-none rounded-t-card bg-transparent px-3 pt-2.5 leading-relaxed outline-none placeholder:text-warning max-md:text-base"
        @input="onInput"
        @click="track"
        @keyup.left="track"
        @keyup.right="track"
        @blur="closePicker"
        @keydown="onKey"
      />
      <div class="flex items-center justify-between gap-3 px-2.5 pb-2">
        <span class="text-caption" :class="noteText.length > NOTE_MAX ? 'font-semibold text-danger' : 'text-warning'">
          <template v-if="noteText.length > NOTE_MAX - 400">{{ noteText.length }} / {{ NOTE_MAX }}</template>
          <template v-else>{{ t('inbox.notes.hint') }}</template>
        </span>
        <UiButton type="submit" size="sm" variant="secondary" :loading="savingNote" :disabled="!noteText.trim() || noteText.length > NOTE_MAX">{{ t('inbox.notes.save') }}</UiButton>
      </div>
    </form>

    <p v-else-if="!canReply" class="rounded-card bg-surface-sunken px-3 py-2.5 text-muted">{{ t('inbox.readOnly') }}</p>
    <!-- Messenger, Instagram and the website chat have no templates: say when the chat reopens -->
    <div v-else-if="!open && channel !== 'whatsapp'" class="flex items-center gap-2" data-channel-closed>
      <UiButton v-if="!md && (canNote || canCreateOrder)" size="lg" variant="ghost" icon="plus" class="-ms-1.5" aria-haspopup="dialog" :label="t('inbox.tools.more')" data-more-tools @click="more = true" />
      <p class="flex min-w-0 flex-1 items-start gap-2 rounded-card bg-warning-bg px-3 py-2.5 text-warning"><UiIcon name="info" :size="16" class="mt-0.5 shrink-0" />{{ t('inbox.humanAgent.closed', { channel: t(`inbox.channel.${channel}`) }) }}</p>
    </div>
    <template v-else-if="!open">
      <TemplatePicker
        v-if="md"
        :number-id="conversation.number_id ?? null"
        :language="language"
        :can-templates="canTemplates"
        :just-closed="justClosed"
        :defaults="templateValues"
        :send="sendTemplate"
      />
      <template v-else>
        <p :role="justClosed ? 'alert' : undefined" class="flex items-start gap-2 rounded-card bg-warning-bg px-3 py-2.5 text-caption text-warning">
          <UiIcon name="lock" :size="16" class="mt-0.5 shrink-0" />{{ t(justClosed ? 'inbox.templates.justClosed' : 'inbox.windowClosedBrief') }}
        </p>
        <div class="mt-2.5 flex gap-2">
          <UiButton v-if="canNote || canCreateOrder" size="lg" variant="secondary" icon="plus" aria-haspopup="dialog" :label="t('inbox.tools.more')" data-more-tools @click="more = true" />
          <UiButton size="lg" class="flex-1" aria-haspopup="dialog" data-open-templates @click="sheet = true">{{ t('inbox.templates.open') }}</UiButton>
        </div>
        <UiSheet v-model="sheet" :title="t('inbox.templates.sheetTitle')">
          <TemplatePicker
            sheet
            :number-id="conversation.number_id ?? null"
            :language="language"
            :can-templates="canTemplates"
            :defaults="templateValues"
            :send="sendFromSheet"
          />
        </UiSheet>
      </template>
    </template>

    <template v-if="!noting && canReply && open">
      <p v-if="reopened" role="status" class="mb-2 flex items-center gap-2 rounded-control bg-success-bg px-3 py-1.5 text-caption text-success">
        <UiIcon name="checkCircle" :size="15" />{{ t('inbox.templates.reopened') }}
      </p>
      <p v-if="asAgent" class="mb-2 flex items-start gap-2 rounded-control bg-warning-bg px-3 py-1.5 text-caption text-warning"><UiIcon name="clock" :size="14" class="mt-0.5 shrink-0" />{{ t('inbox.humanAgent.note', { until: formatDateTime(conversation.window?.human_agent_until, locale) }) }}</p>
      <!-- 409 conversation-changed: the newer reply, and the choice -->
      <div v-if="collision" role="alert" class="mb-2 rounded-card border border-warning/30 bg-warning-bg px-3 py-2.5 text-caption" data-collision>
        <p class="flex items-start gap-2 font-semibold text-warning"><UiIcon name="alert" :size="15" class="mt-0.5 shrink-0" />{{ collision.by ? t('inbox.collision.title', { name: collision.by }) : t('inbox.collision.titleAuto') }}</p>
        <p v-if="collision.preview" class="mt-1.5 line-clamp-3 border-s-2 border-warning/40 ps-3 break-words text-ink" dir="auto">{{ collision.preview }}</p>
        <p class="mt-1.5 text-soft">{{ t('inbox.collision.body') }}</p>
        <div class="mt-2 flex flex-wrap gap-2">
          <UiButton size="sm" @click="emit('review')">{{ t('inbox.collision.review') }}</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="!ready" @click="sendAnyway">{{ t('inbox.collision.sendAnyway') }}</UiButton>
        </div>
      </div>
      <form class="relative md:rounded-card md:border md:border-line-strong md:focus-within:border-indigo md:focus-within:shadow-focus" @submit.prevent="submit">
        <ComposerPicker
          v-if="picker === 'quick'"
          :id="pickerId"
          :label="t('inbox.quick.pick')"
          :items="replies"
          :active="active"
          :loading="quick.loading.value || rendering"
          :empty="quick.error.value ? t('inbox.quick.loadFailed') : quick.list.value.length ? t('inbox.quick.none') : t('inbox.quick.empty')"
          @pick="pickReply"
          @hover="active = $event"
        >
          <template #default="{ item }">
            <span class="shrink-0 rounded-chip bg-surface-sunken px-1.5 py-0.5 text-caption font-semibold" dir="ltr">/{{ item.shortcut }}</span>
            <span class="min-w-0 flex-1 truncate" dir="auto">{{ item.title }}</span>
            <span class="shrink-0 text-caption text-muted">{{ t(item.shared ? 'inbox.quick.shared' : 'inbox.quick.personal') }}</span>
          </template>
        </ComposerPicker>
        <!-- the file that goes with the message -->
        <div v-if="attachment.active.value" class="flex items-center gap-2 rounded-control bg-surface-sunken px-2.5 py-1.5 text-caption max-md:mb-2 md:mx-2.5 md:mt-2.5" data-attached>
          <UiSpinner v-if="attachment.uploading.value" :size="14" /><UiIcon v-else name="clip" :size="14" class="shrink-0" :class="attachment.error.value ? 'text-danger' : 'text-muted'" />
          <span class="min-w-0 flex-1"><bdi class="block truncate font-medium">{{ attachment.name.value }}</bdi><span role="status" :class="attachment.error.value ? 'text-danger' : 'text-muted'">{{ attachment.error.value || t(attachment.uploading.value ? 'inbox.attach.uploading' : captioned ? 'inbox.attach.caption' : 'inbox.attach.ready') }}</span></span>
          <UiButton icon="x" variant="ghost" size="sm" :label="t('inbox.attach.remove')" @click="attachment.clear()" />
        </div>
        <div class="flex items-end gap-2 max-md:gap-1.5">
          <UiButton v-if="!md" size="lg" variant="ghost" icon="plus" class="-ms-1.5" aria-haspopup="dialog" :label="t('inbox.tools.more')" data-more-tools @click="more = true" />
          <label for="reply" class="sr-only">{{ t('inbox.replyLabel') }}</label>
          <textarea
            id="reply"
            ref="box"
            v-model="text"
            :rows="md ? 2 : 1"
            dir="auto"
            aria-autocomplete="list"
            :aria-controls="picker === 'quick' && replies.length ? pickerId : undefined"
            :aria-activedescendant="picker === 'quick' && replies.length ? `${pickerId}-${active}` : undefined"
            :placeholder="t('inbox.placeholder')"
            :aria-invalid="tooLong || undefined"
            :title="t('inbox.enterHint')"
            class="block max-h-[200px] min-w-0 flex-1 resize-none bg-transparent px-3 pt-2.5 leading-relaxed outline-none placeholder:text-muted max-md:min-h-11 max-md:rounded-3xl max-md:border max-md:border-line-strong max-md:pt-2 max-md:pb-2 max-md:text-base max-md:focus:border-indigo max-md:placeholder:overflow-hidden max-md:placeholder:text-body max-md:placeholder:text-ellipsis max-md:placeholder:whitespace-nowrap"
            @input="onInput"
            @click="track"
            @keyup.left="track"
            @keyup.right="track"
            @blur="closePicker(); stopTyping()"
            @keydown="onKey"
          />
          <button v-if="!md" type="submit" class="grid size-11 shrink-0 place-items-center rounded-pill bg-indigo text-white disabled:opacity-55" :aria-label="t('inbox.send')" :disabled="!ready" data-send><UiIcon name="send" :size="18" /></button>
        </div>
        <p v-if="missing.length" class="mx-2.5 mb-1.5 flex items-start gap-2 rounded-control bg-warning-bg px-2.5 py-1.5 text-caption text-warning max-md:mx-0 max-md:mt-2" data-quick-missing>
          <UiIcon name="alert" :size="14" class="mt-0.5 shrink-0" />
          <span>{{ t('inbox.quick.missing', { list: names(missing.map((v) => t(`inbox.quick.vars.${v}`, v))) }) }}</span>
        </p>
        <input v-if="canAttach" ref="picking" type="file" class="hidden" tabindex="-1" aria-hidden="true" :accept="ATTACH_ACCEPT" @change="onFile">
        <p v-if="!md && text.length > max - 400" class="pt-1 text-end text-caption tabular-nums" :class="tooLong ? 'font-semibold text-danger' : 'text-muted'" dir="ltr">{{ text.length }} / {{ max }}</p>
        <div v-if="md" class="flex items-center gap-1 border-t border-line-soft px-2 py-1.5" role="group" :aria-label="t('inbox.tools.label')">
          <UiButton icon="note" variant="ghost" size="sm" :label="t('inbox.tools.quick')" data-quick @mousedown.prevent @click="openQuick" />
          <UiButton v-if="canAttach" icon="clip" variant="ghost" size="sm" :label="t('inbox.tools.attach')" :disabled="attachment.uploading.value" data-attach @click="picking?.click()" />
          <UiButton v-if="canSuggest" icon="sparkle" variant="ghost" size="sm" :label="t('inbox.tools.suggest')" :aria-pressed="assist.open.value" data-suggest @click="assist.open.value ? assist.close() : assist.suggest()" />
          <UiButton v-if="canProducts" icon="box" variant="ghost" size="sm" :label="t('inbox.tools.products')" aria-haspopup="dialog" data-products @click="emit('products')" />
          <UiButton v-if="canPaymentLink" variant="ghost" size="sm" :aria-label="t('inbox.tools.payment')" :title="t('inbox.tools.payment')" aria-haspopup="dialog" data-payment @click="emit('paymentLink')"><UiIcon name="card" :size="14" /><span class="max-desk:hidden">{{ t('inbox.tools.payment') }}</span></UiButton>
          <UiButton v-if="canCreateOrder" variant="ghost" size="sm" data-create-order @click="emit('createOrder')"><UiIcon name="orders" :size="14" />{{ t('inbox.tools.order') }}</UiButton>
          <span v-if="text.length > max - 400" class="ms-auto text-caption tabular-nums" :class="tooLong ? 'font-semibold text-danger' : 'text-muted'" dir="ltr">{{ text.length }} / {{ max }}</span>
          <UiButton type="submit" size="sm" :class="text.length > max - 400 ? '' : 'ms-auto'" :disabled="!ready" data-send>{{ t('inbox.send') }}</UiButton>
        </div>
      </form>
    </template>

    <!-- a phone: everything the one row has no place for -->
    <UiSheet v-if="!md && canReply" v-model="more" :title="t('inbox.tools.label')">
      <div class="-mx-2 -my-1" data-tools-sheet>
        <p v-if="presence?.viewing.length" class="flex items-center gap-2.5 px-2.5 py-1.5 text-caption text-muted"><UiIcon name="eye" :size="16" />{{ t(presence.viewing.length > 1 ? 'inbox.presence.viewingMany' : 'inbox.presence.viewing', { names: names(presence.viewing) }) }}</p>
        <ul>
          <li v-for="tool in phoneTools" :key="tool.id">
            <button type="button" class="flex min-h-12 w-full items-center gap-3 rounded-control px-2.5 text-start hover:bg-surface-hover" :disabled="tool.disabled" v-bind="tool.attrs" @click="use(tool.run)">
              <UiIcon :name="tool.icon" :size="20" class="shrink-0" :class="tool.id === 'note' ? 'text-warning' : 'text-muted'" /><span class="min-w-0 flex-1">{{ tool.label }}<span v-if="tool.hint" class="block text-caption text-muted">{{ tool.hint }}</span></span>
            </button>
          </li>
        </ul>
        <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-line px-2.5 pt-3 pb-1 text-caption text-muted">
          <template v-if="open && left"><UiIcon name="clock" :size="14" />{{ t('inbox.windowLeft', { h: left.hours, m: String(left.minutes).padStart(2, '0') }) }}</template>
          <FreeReplyChip v-if="channel === 'whatsapp'" compact :window="conversation.window" :now="now" :number-id="open ? conversation.number_id : undefined" />
          <UiHelp :title="t('help.window.title')" :text="t('help.window.body')" :href="helpUrl('message-window', locale)" side="top" />
        </div>
      </div>
    </UiSheet>
  </div>
</template>
