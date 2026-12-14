<script setup lang="ts">
import type { Conversation } from '../composables/useInbox'
import { windowLeft } from '../utils/inbox'
import { windowOpen, type TemplatePayload } from '../utils/templates'

const props = defineProps<{
  conversation: Conversation
  canReply: boolean
  canTemplates: boolean
  /** The customer's language, for the template picker. */
  language: string
  /** A text send just got 409 window-closed. */
  justClosed?: boolean
  sendTemplate: (template: TemplatePayload, key: string) => Promise<void>
}>()
const emit = defineEmits<{ send: [string] }>()
const { t, locale } = useI18n()

const MAX = 4096
const text = ref('')
const box = ref<HTMLTextAreaElement | null>(null)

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
  nextTick(resize)
}

function onKey(e: KeyboardEvent) {
  // Enter sends, Shift+Enter is a new line. IME composition (e.g. some keyboards) never sends.
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
    e.preventDefault()
    submit()
  }
}

function resize() {
  const el = box.value
  if (!el) return
  el.style.height = 'auto'
  el.style.height = `${Math.min(el.scrollHeight, 200)}px`
}

// The customer wrote while the picker was showing: back to the text box, and say why.
const reopened = ref(false)
watch(open, (isOpen, was) => {
  reopened.value = isOpen && was === false
  if (isOpen) nextTick(resize)
})

watch(() => props.conversation.id, () => {
  text.value = ''
  reopened.value = false
  nextTick(resize)
})
// Phones: the templates open in a sheet, so the conversation stays in view behind the closed-window note.
const md = useBreakpoint('md')
const sheet = ref(false)
watch([open, () => props.conversation.id, md], () => (sheet.value = false))
async function sendFromSheet(template: TemplatePayload, key: string) {
  await props.sendTemplate(template, key)
  sheet.value = false
}
defineExpose({ focus: () => box.value?.focus() })
</script>

<template>
  <div class="border-t border-line bg-surface px-3 pt-3 pb-3 md:px-5 md:pb-4">
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2 text-sm">
      <span class="font-semibold">{{ t('inbox.reply') }}</span>
      <span v-if="!open" class="flex items-center gap-1">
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

    <p v-if="!canReply" class="rounded-card bg-paper px-4 py-3 text-body text-muted">{{ t('inbox.readOnly') }}</p>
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

    <p v-if="canReply && open && reopened" role="status" class="mb-2 flex items-center gap-2 rounded-xl bg-success-bg px-4 py-2 text-sm text-success">
      <UiIcon name="checkCircle" :size="16" />{{ t('inbox.templates.reopened') }}
    </p>
    <form v-if="canReply && open" class="rounded-card border border-line-strong focus-within:border-indigo focus-within:shadow-focus" @submit.prevent="submit">
      <label for="reply" class="sr-only">{{ t('inbox.replyLabel') }}</label>
      <textarea
        id="reply"
        ref="box"
        v-model="text"
        rows="2"
        dir="auto"
        :placeholder="t('inbox.placeholder')"
        :aria-invalid="tooLong || undefined"
        class="block max-h-[200px] w-full resize-none rounded-t-card bg-transparent px-4 pt-3 text-body leading-relaxed outline-none"
        @input="resize"
        @keydown="onKey"
      />
      <div class="flex items-center justify-between gap-3 px-3 pb-2.5">
        <span class="text-xs" :class="tooLong ? 'font-semibold text-danger' : 'text-muted'" aria-live="polite">
          <template v-if="text.length > MAX - 400">{{ text.length }} / {{ MAX }}</template>
          <template v-else>{{ t('inbox.enterHint') }}</template>
        </span>
        <UiButton type="submit" size="sm" :disabled="!text.trim() || tooLong">{{ t('inbox.send') }}</UiButton>
      </div>
    </form>
  </div>
</template>
