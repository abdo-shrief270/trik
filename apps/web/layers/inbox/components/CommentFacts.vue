<script setup lang="ts">
import { privateWindow, ruleOutcome, type ChannelComment, type CommentRule } from '../utils/comments'

/** "This comment": the rule, the private message, the public reply, whether the post shows it, and the time left for a private message. */
const props = defineProps<{ comment: ChannelComment; rule: CommentRule | null; now: number; level?: 3 | 4 }>()
const { t, locale } = useI18n()
const outcome = computed(() => ruleOutcome(props.comment.rule_outcome))
const windowLeft = computed(() => privateWindow(props.comment.commented_at, props.now))
const how = (reply: { automatic?: boolean }) => t(reply.automatic ? 'comments.facts.automatic' : 'comments.facts.byPerson')
const left = computed(() => {
  const w = windowLeft.value
  if (w.days >= 1) return t(`comments.facts.daysLeft.${pluralForm(w.days, locale.value)}`, { n: formatNumber(w.days, locale.value) })
  return t(`comments.facts.hoursLeft.${pluralForm(w.hours, locale.value)}`, { n: formatNumber(w.hours, locale.value) })
})
</script>

<template>
  <UiEndPanelSection :title="t('comments.facts.title')" :level="level ?? 3">
    <dl class="-my-1 text-body">
      <div class="flex items-start justify-between gap-3 py-1">
        <dt class="shrink-0 text-muted">{{ t('comments.facts.rule') }}</dt>
        <dd class="min-w-0 text-end break-words">{{ comment.rule_id ? rule?.name ?? t('comments.facts.ruleGone') : outcome.state === 'pending' ? t('comments.facts.ruleNotRun') : t('comments.facts.ruleNone') }}</dd>
      </div>
      <div class="flex items-start justify-between gap-3 py-1">
        <dt class="shrink-0 text-muted">{{ t('comments.facts.private') }}</dt>
        <dd class="text-end">
          <UiChip v-if="comment.private_reply" tone="ok">{{ t('comments.facts.sentAt', { time: clockTime(comment.private_reply.at, locale) }) }} · {{ how(comment.private_reply) }}</UiChip>
          <UiChip v-else-if="outcome.private === 'failed'" tone="bad">{{ t('comments.facts.failed') }}</UiChip>
          <UiChip v-else tone="mute">{{ t('comments.facts.notSent') }}</UiChip>
        </dd>
      </div>
      <div class="flex items-start justify-between gap-3 py-1">
        <dt class="shrink-0 text-muted">{{ t('comments.facts.public') }}</dt>
        <dd class="text-end">
          <UiChip v-if="comment.public_reply" tone="ok">{{ t('comments.facts.sentAt', { time: clockTime(comment.public_reply.at, locale) }) }} · {{ how(comment.public_reply) }}</UiChip>
          <UiChip v-else-if="outcome.public === 'failed'" tone="bad">{{ t('comments.facts.failed') }}</UiChip>
          <UiChip v-else :tone="comment.status === 'open' ? 'warn' : 'mute'">{{ t('comments.facts.notYet') }}</UiChip>
        </dd>
      </div>
      <div class="flex items-start justify-between gap-3 py-1">
        <dt class="shrink-0 text-muted">{{ t('comments.facts.shown') }}</dt>
        <dd class="text-end"><UiChip :tone="comment.hidden ? 'mute' : 'ok'">{{ t(comment.hidden ? 'comments.facts.hidden' : 'comments.facts.visible') }}</UiChip></dd>
      </div>
      <div class="flex items-start justify-between gap-3 py-1">
        <dt class="shrink-0 text-muted">{{ t('comments.facts.window') }}</dt>
        <dd class="text-end">{{ comment.private_reply ? t('comments.facts.windowUsed') : windowLeft.open ? left : t('comments.facts.windowClosed') }}</dd>
      </div>
      <div class="flex items-start justify-between gap-3 py-1">
        <dt class="shrink-0 text-muted">{{ t('comments.facts.commented') }}</dt>
        <dd class="text-end">{{ formatDateTime(comment.commented_at, locale) }}</dd>
      </div>
    </dl>
  </UiEndPanelSection>
</template>
