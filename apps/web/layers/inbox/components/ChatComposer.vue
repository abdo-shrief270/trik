<script setup lang="ts">
import type { Conversation } from '../composables/useInbox'
import { useQuickReplies, type QuickReply } from '../composables/useInboxTools'
import { windowLeft } from '../utils/inbox'
import { windowOpen, type TemplatePayload } from '../utils/templates'
import { applyMention, applyQuickReply, filterPeople, filterQuickReplies, mentionIds, mentionQuery, slashQuery, type Person } from '../utils/tools'

export interface Collision { text: string; by: string | null; preview: string | null }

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
}>()
const emit = defineEmits<{ send: [string]; typing: [boolean]; sendAnyway: [string]; review: []; windowClosed: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()

const MAX = 4096
const NOTE_MAX = 4000
const text = ref('')
const box = ref<HTMLTextAreaElement | null>(null)

// Reply to the customer, or a note for the team. The mode is per conversation and always starts at "Reply".
const mode = ref<'reply' | 'note'>('reply')
const modes = computed(() => [{ value: 'reply', label: t('inbox.reply') }, { value: 'note', label: t('inbox.notes.mode') }])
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

const open = computed(() => windowOpen(props.conversation.window, now.value))
const left = computed(() => windowLeft(props.conversation.window?.closes_at, now.value))
const free = computed(() => props.conversation.window?.free_until && Date.parse(props.conversation.window.free_until) > now.value)
const disabled = computed(() => !props.canReply || !open.value)
const tooLong = computed(() => text.value.length > MAX)

function submit() {
  const value = text.value.trim()
  if (!value || disabled.value || tooLong.value) return
  emit('send', value)
  text.value = ''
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
    el.style.height = `${Math.min(el.scrollHeight, 200)}px`
  }
}

// The customer wrote while the picker was showing: back to the text box, and say why.
const reopened = ref(false)
watch(open, (isOpen, was) => {
  reopened.value = isOpen && was === false
  if (isOpen) nextTick(resize)
})

watch(() => props.conversation.id, () => {
  text.value = ''
  noteText.value = ''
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
  if (!text.value.trim()) text.value = c.text
  nextTick(resize)
})
function sendAnyway() {
  // what is in the box now (it may have been edited since), not the text that was first refused
  const value = text.value.trim()
  if (!value || tooLong.value) return
  text.value = ''
  stopTyping()
  emit('sendAnyway', value)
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

const names = (list: string[]) => list.join(locale.value === 'ar' ? '، ' : ', ')
async function focusNote() {
  if (!props.canNote) return false
  mode.value = 'note'
  await nextTick()
  noteBox.value?.focus()
}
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
  <div class="border-t border-line bg-surface px-3 pt-3 pb-3 md:px-5 md:pb-4">
    <!-- Who else is here: a teammate writing a reply is the thing to know before writing one -->
    <p v-if="presence?.typing.length" class="mb-2 flex items-center gap-2 text-sm font-medium text-indigo-strong" data-presence="typing">
      <span class="inline-flex gap-0.5" aria-hidden="true"><span v-for="i in 3" :key="i" class="size-1.5 rounded-chip bg-indigo" /></span>
      {{ t(presence.typing.length > 1 ? 'inbox.presence.typingMany' : 'inbox.presence.typing', { names: names(presence.typing) }) }}
    </p>
    <p v-else-if="presence?.viewing.length" class="mb-2 flex items-center gap-2 text-sm text-muted" data-presence="viewing">
      <UiIcon name="eye" :size="15" />{{ t(presence.viewing.length > 1 ? 'inbox.presence.viewingMany' : 'inbox.presence.viewing', { names: names(presence.viewing) }) }}
    </p>

    <div class="mb-2 flex flex-wrap items-center justify-between gap-2 text-sm">
      <span class="flex items-center gap-1">
        <UiSegmented v-if="canNote && canReply" v-model="mode" data-mode-toggle size="sm" :label="t('inbox.notes.modeLabel')" :options="modes" />
        <span v-else class="font-semibold">{{ noting ? t('inbox.notes.mode') : t('inbox.reply') }}</span>
        <UiHelp v-if="canNote" :title="t('help.notes.title')" :text="t('help.notes.body')" :href="helpUrl('inbox-notes', locale)" side="top" />
      </span>
      <span v-if="noting" class="flex items-center gap-1.5 font-medium text-warning"><UiIcon name="eyeOff" :size="15" />{{ t('inbox.notes.teamOnly') }}</span>
      <span v-else-if="!open" class="flex items-center gap-1">
        <UiBadge tone="warning"><UiIcon name="clock" :size="13" />{{ t('inbox.windowClosedShort') }}</UiBadge>
        <UiHelp :title="t('help.window.title')" :text="t('help.window.body')" :href="helpUrl('message-window', locale)" side="top" />
      </span>
      <span v-else-if="left" class="flex items-center gap-1 text-muted">
        <UiIcon name="clock" :size="15" />
        {{ t('inbox.windowLeft', { h: left.hours, m: String(left.minutes).padStart(2, '0') }) }}
        <UiHelp :title="t('help.window.title')" :text="t('help.window.body')" :href="helpUrl('message-window', locale)" side="top" />
        <UiBadge v-if="free" tone="success">{{ t('inbox.freeEntry') }}</UiBadge>
      </span>
    </div>

    <!-- A note for the team: amber, never lime, and it says who sees it -->
    <form v-if="noting" class="relative rounded-card border border-warning/40 bg-warning-bg focus-within:border-warning" @submit.prevent="submitNote">
      <ComposerPicker v-if="picker === 'people'" :id="pickerId" :label="t('inbox.mentions.pick')" :items="people" :active="active" @pick="pickPerson" @hover="active = $event">
        <template #default="{ item }">
          <UiAvatar :id="item.id" :name="item.name" size="sm" /><span class="truncate" dir="auto">{{ item.name }}</span>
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
        class="block max-h-[200px] w-full resize-none rounded-t-card bg-transparent px-4 pt-3 text-body leading-relaxed outline-none placeholder:text-warning/70"
        @input="onInput"
        @click="track"
        @keyup.left="track"
        @keyup.right="track"
        @blur="closePicker"
        @keydown="onKey"
      />
      <div class="flex items-center justify-between gap-3 px-3 pb-2.5">
        <span class="text-xs" :class="noteText.length > NOTE_MAX ? 'font-semibold text-danger' : 'text-warning'">
          <template v-if="noteText.length > NOTE_MAX - 400">{{ noteText.length }} / {{ NOTE_MAX }}</template>
          <template v-else>{{ t('inbox.notes.hint') }}</template>
        </span>
        <UiButton type="submit" size="sm" variant="secondary" :loading="savingNote" :disabled="!noteText.trim() || noteText.length > NOTE_MAX">{{ t('inbox.notes.save') }}</UiButton>
      </div>
    </form>

    <p v-else-if="!canReply" class="rounded-card bg-paper px-4 py-3 text-body text-muted">{{ t('inbox.readOnly') }}</p>
    <template v-else-if="!open">
      <TemplatePicker
        v-if="md"
        :number-id="conversation.number_id ?? null"
        :language="language"
        :can-templates="canTemplates"
        :just-closed="justClosed"
        :send="sendTemplate"
      />
      <template v-else>
        <p v-if="justClosed" role="alert" class="flex items-start gap-2 rounded-card bg-warning-bg px-3 py-2.5 text-sm text-warning">
          <UiIcon name="alert" :size="16" class="mt-0.5 shrink-0" />{{ t('inbox.templates.justClosed') }}
        </p>
        <p v-else class="text-sm leading-relaxed text-muted">{{ t('inbox.windowClosedBrief') }}</p>
        <UiButton block class="mt-3" aria-haspopup="dialog" @click="sheet = true">{{ t('inbox.templates.open') }}</UiButton>
        <UiSheet v-model="sheet" :title="t('inbox.templates.sheetTitle')">
          <TemplatePicker
            sheet
            :number-id="conversation.number_id ?? null"
            :language="language"
            :can-templates="canTemplates"
            :send="sendFromSheet"
          />
        </UiSheet>
      </template>
    </template>

    <template v-if="!noting && canReply && open">
      <p v-if="reopened" role="status" class="mb-2 flex items-center gap-2 rounded-xl bg-success-bg px-4 py-2 text-sm text-success">
        <UiIcon name="checkCircle" :size="16" />{{ t('inbox.templates.reopened') }}
      </p>
      <!-- 409 conversation-changed: the newer reply, and the choice -->
      <div v-if="collision" role="alert" class="mb-2 rounded-card border border-warning/30 bg-warning-bg px-4 py-3 text-sm" data-collision>
        <p class="flex items-start gap-2 font-semibold text-warning"><UiIcon name="alert" :size="16" class="mt-0.5 shrink-0" />{{ collision.by ? t('inbox.collision.title', { name: collision.by }) : t('inbox.collision.titleAuto') }}</p>
        <p v-if="collision.preview" class="mt-1.5 line-clamp-3 border-s-2 border-warning/40 ps-3 break-words text-ink" dir="auto">{{ collision.preview }}</p>
        <p class="mt-1.5 text-muted">{{ t('inbox.collision.body') }}</p>
        <div class="mt-2.5 flex flex-wrap gap-2">
          <UiButton size="sm" @click="emit('review')">{{ t('inbox.collision.review') }}</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="!text.trim() || tooLong" @click="sendAnyway">{{ t('inbox.collision.sendAnyway') }}</UiButton>
        </div>
      </div>
      <form class="relative rounded-card border border-line-strong focus-within:border-indigo focus-within:shadow-focus" @submit.prevent="submit">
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
            <span class="shrink-0 rounded-md bg-surface-sunken px-1.5 py-0.5 text-sm font-semibold" dir="ltr">/{{ item.shortcut }}</span>
            <span class="min-w-0 flex-1 truncate" dir="auto">{{ item.title }}</span>
            <span class="shrink-0 text-xs text-muted">{{ t(item.shared ? 'inbox.quick.shared' : 'inbox.quick.personal') }}</span>
          </template>
        </ComposerPicker>
        <label for="reply" class="sr-only">{{ t('inbox.replyLabel') }}</label>
        <textarea
          id="reply"
          ref="box"
          v-model="text"
          rows="2"
          dir="auto"
            aria-autocomplete="list"
          :aria-controls="picker === 'quick' && replies.length ? pickerId : undefined"
          :aria-activedescendant="picker === 'quick' && replies.length ? `${pickerId}-${active}` : undefined"
          :placeholder="t('inbox.placeholder')"
          :aria-invalid="tooLong || undefined"
          class="block max-h-[200px] w-full resize-none rounded-t-card bg-transparent px-4 pt-3 text-body leading-relaxed outline-none"
          @input="onInput"
          @click="track"
          @keyup.left="track"
          @keyup.right="track"
          @blur="closePicker(); stopTyping()"
          @keydown="onKey"
        />
        <p v-if="missing.length" class="mx-3 mb-2 flex items-start gap-2 rounded-control bg-warning-bg px-3 py-2 text-sm text-warning" data-quick-missing>
          <UiIcon name="alert" :size="15" class="mt-0.5 shrink-0" />
          <span>{{ t('inbox.quick.missing', { list: names(missing.map((v) => t(`inbox.quick.vars.${v}`, v))) }) }}</span>
        </p>
        <div class="flex items-center justify-between gap-3 px-3 pb-2.5">
          <span class="text-xs" :class="tooLong ? 'font-semibold text-danger' : 'text-muted'" aria-live="polite">
            <template v-if="text.length > MAX - 400">{{ text.length }} / {{ MAX }}</template>
            <template v-else>{{ t('inbox.enterHint') }}</template>
          </span>
          <UiButton type="submit" size="sm" :disabled="!text.trim() || tooLong">{{ t('inbox.send') }}</UiButton>
        </div>
      </form>
    </template>
  </div>
</template>
