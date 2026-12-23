<script setup lang="ts">
import { ruleOutcome, type ChannelComment, type CommentRule } from '../utils/comments'

/**
 * What happened to one comment, top to bottom: the public comment, the rule that matched, the private message and
 * the public reply (each at most once), then a line for what is still missing or went wrong.
 * `rule`: the comment's rule when it still exists; `nameOf`: a teammate's name by id (null: unknown).
 */
const props = defineProps<{ comment: ChannelComment; rule: CommentRule | null; nameOf: (id?: string | null) => string | null }>()
const { t, locale } = useI18n()

const author = computed(() => props.comment.author?.name?.trim() || t('comments.unknownAuthor'))
const outcome = computed(() => ruleOutcome(props.comment.rule_outcome))
const inbox = computed(() => t(`comments.thread.inbox.${props.comment.channel === 'instagram' ? 'instagram' : 'facebook'}`))
const day = computed(() => {
  const d = props.comment.commented_at ? new Date(props.comment.commented_at) : null
  if (!d || Number.isNaN(d.getTime())) return ''
  const key = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
  return dayLabel(key, locale.value, { today: t('comments.today'), yesterday: t('comments.yesterday') })
})
const sender = (reply: { by?: string | null; automatic?: boolean } | null | undefined) => (reply?.automatic ? null : props.nameOf(reply?.by) ?? t('comments.thread.teammate'))
/** The line under the thread: what a person still has to look at. */
const missing = computed(() => {
  const c = props.comment
  const o = outcome.value
  const lines: { key: string; tone: 'muted' | 'danger' }[] = []
  if (o.state === 'blocked' || o.state === 'opted-out') lines.push({ key: o.state === 'blocked' ? 'blocked' : 'optedOut', tone: 'danger' })
  if (!c.private_reply && o.private === 'failed') lines.push({ key: o.privateReason ? `privateFailed.${o.privateReason}` : 'privateFailed.other', tone: 'danger' })
  if (!c.private_reply && o.private === 'repeat') lines.push({ key: 'repeat', tone: 'muted' })
  if (!c.public_reply && o.public === 'failed') lines.push({ key: 'publicFailed', tone: 'danger' })
  if (!c.public_reply && c.status === 'open' && !c.parent_id) lines.push({ key: 'noPublic', tone: 'muted' })
  if (c.status === 'done' && !c.public_reply && !c.private_reply) lines.push({ key: 'doneUnanswered', tone: 'muted' })
  return lines
})
</script>

<template>
  <div class="flex flex-col gap-3 px-4 py-4 md:px-5">
    <p v-if="day" class="text-center text-caption text-muted">{{ day }}</p>

    <!-- the comment -->
    <div class="flex gap-2.5">
      <UiAvatar :id="comment.author?.id ?? comment.id" :name="author" size="sm" />
      <div class="min-w-0 max-w-4/5">
        <p class="mb-1 text-caption"><span class="font-semibold break-words">{{ author }}</span> <span class="text-muted">· {{ clockTime(comment.commented_at, locale) }} · {{ t(comment.parent_id ? 'comments.thread.threadReply' : 'comments.thread.publicComment') }}</span></p>
        <div class="rounded-card border border-line bg-surface px-3 py-2">
          <p dir="auto" class="break-words whitespace-pre-wrap">{{ comment.text?.trim() || t('comments.noText') }}</p>
        </div>
        <p v-if="comment.hidden" class="mt-1 flex items-center gap-1 text-caption text-muted"><UiIcon name="eyeOff" :size="12" />{{ t('comments.thread.hidden') }}</p>
      </div>
    </div>

    <!-- the rule -->
    <p v-if="comment.rule_id" class="flex items-center justify-center gap-1 text-caption text-muted">
      <UiIcon name="bolt" :size="12" class="shrink-0" /><span class="min-w-0 break-words">{{ rule?.name ? t('comments.thread.ruleMatched', { name: rule.name }) : t('comments.thread.ruleGone') }}</span>
    </p>
    <p v-else-if="outcome.state === 'none'" class="text-center text-caption text-muted">{{ t(comment.parent_id ? 'comments.thread.noRuleThread' : 'comments.thread.noRule') }}</p>

    <!-- the one private message -->
    <div v-if="comment.private_reply" class="ui-rise flex gap-2.5">
      <span v-if="comment.private_reply.automatic" class="grid size-8 shrink-0 place-items-center rounded-pill bg-indigo-soft text-indigo-strong" aria-hidden="true"><UiIcon name="bolt" :size="15" /></span>
      <UiAvatar v-else :id="comment.private_reply.by ?? undefined" :name="sender(comment.private_reply) ?? ''" size="sm" />
      <div class="min-w-0 max-w-4/5">
        <p class="mb-1 text-caption">
          <span class="font-semibold">{{ t(comment.private_reply.automatic ? 'comments.thread.privateAuto' : 'comments.thread.private') }}</span>
          <span class="text-muted"> · <template v-if="sender(comment.private_reply)">{{ sender(comment.private_reply) }} · </template>{{ clockTime(comment.private_reply.at, locale) }} · {{ inbox }}</span>
        </p>
        <div class="rounded-card border border-indigo-soft bg-surface-selected px-3 py-2">
          <p dir="auto" class="break-words whitespace-pre-wrap">{{ comment.private_reply.text?.trim() || t('comments.noText') }}</p>
        </div>
        <p class="mt-1 text-caption text-muted">{{ t('comments.thread.privateRule') }}</p>
      </div>
    </div>

    <!-- the one public reply -->
    <div v-if="comment.public_reply" class="ui-rise flex gap-2.5">
      <span v-if="comment.public_reply.automatic" class="grid size-8 shrink-0 place-items-center rounded-pill bg-indigo-soft text-indigo-strong" aria-hidden="true"><UiIcon name="bolt" :size="15" /></span>
      <UiAvatar v-else :id="comment.public_reply.by ?? undefined" :name="sender(comment.public_reply) ?? ''" size="sm" />
      <div class="min-w-0 max-w-4/5">
        <p class="mb-1 text-caption">
          <span class="font-semibold">{{ t(comment.public_reply.automatic ? 'comments.thread.publicAuto' : 'comments.thread.public') }}</span>
          <span class="text-muted"> · <template v-if="sender(comment.public_reply)">{{ sender(comment.public_reply) }} · </template>{{ clockTime(comment.public_reply.at, locale) }} · {{ t('comments.thread.underComment') }}</span>
        </p>
        <div class="rounded-card border border-line bg-surface-page px-3 py-2">
          <p dir="auto" class="break-words whitespace-pre-wrap">{{ comment.public_reply.text?.trim() || t('comments.noText') }}</p>
        </div>
      </div>
    </div>

    <p v-for="line in missing" :key="line.key" class="text-center text-caption" :class="line.tone === 'danger' ? 'text-danger' : 'text-muted'">{{ t(`comments.thread.${line.key}`) }}</p>
    <p v-if="comment.status === 'done' && (comment.public_reply || comment.private_reply)" class="flex items-center justify-center gap-1 text-caption text-muted"><UiIcon name="check" :size="12" />{{ t('comments.thread.done') }}</p>
  </div>
</template>
