<script setup lang="ts">
import { commentDrafts } from '../utils/drafts'
import { COMMENT_TEXT_MAX, pickMode, replyModes, replyText, suggestedReplies, type ChannelComment, type CommentRule, type ReplyMode } from '../utils/comments'

/**
 * The reply box of a comment: a public reply (everyone reading the post sees it) or a private message (to the
 * author's Instagram or Messenger inbox). Meta allows one of each per comment, and the private one only within 7
 * days: a mode that is used up or closed is struck through and says why.
 *
 * `send` resolves to true when the answer went out (the box is then emptied); the page shows a refusal in `notice`.
 * The text of each comment and mode is kept while the page is open, so switching comments loses nothing.
 */
const props = defineProps<{
  comment: ChannelComment
  rule: CommentRule | null
  /** "@lailafashion" or the Page's name, when the accounts can be listed. */
  account: string | null
  now: number
  sending: boolean
  notice: { tone: 'warning' | 'danger'; text: string } | null
  send: (mode: ReplyMode, text: string) => Promise<boolean>
}>()
const { t, locale } = useI18n()
const session = useSessionStore()

const modes = computed(() => replyModes(props.comment, props.now))
const wanted = ref<ReplyMode>('public')
const mode = computed(() => pickMode(modes.value, wanted.value))
const text = ref('')
const key = computed(() => `${props.comment.id}:${mode.value}`)
// kept by person, comment and kind of answer: a phone goes back to the queue between two comments
const draftKey = (k: string) => `${session.user?.id}:${k}`
function keep(k: string) {
  if (text.value.trim()) commentDrafts.set(draftKey(k), text.value)
  else commentDrafts.delete(draftKey(k))
}
text.value = commentDrafts.get(draftKey(key.value)) ?? ''
watch(key, (now, before) => {
  keep(before)
  text.value = commentDrafts.get(draftKey(now)) ?? ''
})
onBeforeUnmount(() => keep(key.value))
watch(() => props.comment.id, () => (wanted.value = 'public'))

const suggestions = computed(() => (mode.value ? suggestedReplies(props.rule, mode.value) : []))
const length = computed(() => [...text.value.trim()].length)
const ready = computed(() => replyText(text.value) !== null)
const area = ref<HTMLTextAreaElement | null>(null)
const tabs = computed(() => (['public', 'private'] as const).map((m) => ({ id: m, state: modes.value[m] })))

async function submit() {
  const body = replyText(text.value)
  const m = mode.value
  if (!body || !m || props.sending) return
  const at = key.value
  if (await props.send(m, body)) {
    if (key.value === at) text.value = ''
    commentDrafts.delete(draftKey(at))
  }
}
function onEnter(e: KeyboardEvent) {
  // Enter sends where there is a real keyboard; on a touch keyboard it stays a new line
  if (e.shiftKey || e.isComposing || !window.matchMedia('(pointer: fine)').matches) return
  e.preventDefault()
  void submit()
}
function use(reply: string) {
  text.value = reply
  void nextTick(() => area.value?.focus())
}
defineExpose({ focus: () => (area.value ? (area.value.focus(), true) : false) })
</script>

<template>
  <div class="shrink-0 border-t border-line bg-surface px-3 pt-2.5 pb-3 md:px-4">
    <div class="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1">
      <div role="tablist" :aria-label="t('comments.composer.modes')" class="flex gap-4">
        <button
          v-for="tab in tabs"
          :key="tab.id"
          type="button"
          role="tab"
          :aria-selected="mode === tab.id"
          :disabled="tab.state !== 'open'"
          class="relative border-b-2 pb-0.5 text-caption hit-44 disabled:cursor-not-allowed"
          :class="mode === tab.id ? 'border-indigo font-semibold text-indigo' : tab.state === 'open' ? 'border-transparent text-muted hover:text-ink' : 'border-transparent text-muted'"
          @click="wanted = tab.id"
        >
          <span :class="tab.state === 'open' ? '' : 'line-through'">{{ t(`comments.composer.${tab.id}`) }}</span>
          <span v-if="tab.state !== 'open'" class="ms-1">· {{ t(`comments.composer.${tab.id}State.${tab.state}`) }}</span>
        </button>
      </div>
      <p v-if="mode" class="ms-auto text-caption text-muted max-md:hidden">{{ t(`comments.composer.${mode}Hint`) }}</p>
    </div>

    <p v-if="!mode" class="rounded-control bg-surface-sunken px-3 py-2 text-caption text-soft">{{ t('comments.composer.nothingLeft') }}</p>
    <template v-else>
      <div v-if="suggestions.length" class="relative mb-2 flex items-center gap-1.5 text-caption max-md:overflow-x-auto md:flex-wrap">
        <span class="shrink-0 text-muted">{{ t('comments.composer.fromRule') }}</span>
        <button
          v-for="(reply, i) in suggestions"
          :key="i"
          type="button"
          class="relative max-w-64 shrink-0 truncate rounded-pill border px-2.5 py-0.5 hit-44 transition-colors duration-fast"
          :class="text.trim() === reply ? 'border-indigo-soft bg-indigo-soft font-medium text-indigo-strong' : 'border-outline bg-surface text-ink hover:bg-surface-hover'"
          dir="auto"
          :aria-pressed="text.trim() === reply"
          @click="use(reply)"
        >{{ reply }}</button>
      </div>
      <UiAlert v-if="notice" :tone="notice.tone" live="polite" class="mb-2">{{ notice.text }}</UiAlert>
      <div class="rounded-card border border-line-strong focus-within:border-indigo focus-within:shadow-focus">
        <textarea
          id="comment-reply"
          ref="area"
          v-model="text"
          rows="2"
          dir="auto"
          :maxlength="COMMENT_TEXT_MAX"
          :aria-label="t(`comments.composer.${mode}`)"
          :placeholder="t(`comments.composer.${mode}Placeholder`)"
          class="block max-h-40 min-h-11 w-full resize-none rounded-card bg-transparent px-3 py-2.5 text-ink outline-none placeholder:text-muted"
          @keydown.enter="onEnter"
        />
        <div class="flex items-center gap-2 border-t border-line-soft px-2 py-1.5">
          <p class="min-w-0 flex-1 truncate ps-1 text-caption text-muted">
            <template v-if="account">{{ t('comments.composer.as') }} <bdi>{{ account }}</bdi></template>
            <template v-else>{{ t(`comments.composer.${mode}Hint`) }}</template>
          </p>
          <span v-if="length > COMMENT_TEXT_MAX - 200" class="shrink-0 text-caption text-muted tabular-nums">{{ formatNumber(length, locale) }} / {{ formatNumber(COMMENT_TEXT_MAX, locale) }}</span>
          <UiButton size="sm" :loading="sending" :disabled="!ready" data-comment-send @click="submit">{{ t(`comments.composer.${mode}Send`) }}</UiButton>
        </div>
      </div>
      <p v-if="account" class="mt-1.5 text-caption text-muted md:hidden">{{ t(`comments.composer.${mode}Hint`) }}</p>
    </template>
  </div>
</template>
