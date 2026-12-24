<script setup lang="ts">
import { RULE_LIMITS, ruleAction, type ChannelAccount, type CommentRule } from '../utils/comments'

/**
 * "Comment rules": the rules in the order they are tried, each with what it matches and what it sends. Whoever has
 * `channels.comments.rules` turns them on and off, edits, reorders (Move up / Move down) and deletes; everyone else reads.
 * `matched`: the rule that answered the open comment.
 */
const props = defineProps<{
  rules: CommentRule[]
  loading: boolean
  failed: boolean
  canManage: boolean
  matched: string | null
  accounts: ChannelAccount[]
  /** The rule being saved (its switch or its place), so one change runs at a time. */
  busy: string | null
  level?: 3 | 4
}>()
defineEmits<{ create: []; edit: [rule: CommentRule]; toggle: [rule: CommentRule, active: boolean]; move: [rule: CommentRule, delta: 1 | -1]; remove: [rule: CommentRule]; retry: [] }>()
const { t, locale } = useI18n()
const waiting = useDelayedLoading(() => props.loading && !props.rules.length)
const sep = computed(() => (locale.value === 'ar' ? '، ' : ', '))
const full = computed(() => props.rules.length >= RULE_LIMITS.rules)

function matches(r: CommentRule): string {
  const words = r.keywords ?? []
  const shown = words.slice(0, 3).join(sep.value)
  const what = words.length ? t('comments.rules.words', { words: words.length > 3 ? `${shown} +${formatNumber(words.length - 3, locale.value)}` : shown }) : t('comments.rules.everyComment')
  const posts = r.post_ids ?? []
  const where = posts.length ? t(`comments.rules.posts.${pluralForm(posts.length, locale.value)}`, { n: formatNumber(posts.length, locale.value) }) : t('comments.rules.everyPost')
  const account = r.account_id ? props.accounts.find((a) => a.id === r.account_id) : null
  const on = r.account_id ? account?.name ?? t('comments.rules.oneAccount') : null
  return [what, where, on].filter(Boolean).join(' · ')
}
</script>

<template>
  <UiEndPanelSection :title="t('comments.rules.title')" :level="level ?? 3">
    <template #end>
      <span v-if="rules.length" class="tabular-nums">{{ t('comments.rules.count', { n: formatNumber(rules.length, locale), max: formatNumber(RULE_LIMITS.rules, locale) }) }}</span>
      <UiButton v-if="canManage" size="sm" variant="secondary" :disabled="full" data-new-rule @click="$emit('create')"><UiIcon name="plus" :size="14" />{{ t('comments.rules.new') }}</UiButton>
    </template>
    <p class="text-caption text-muted">{{ t('comments.rules.hint') }}</p>
    <p v-if="canManage && full" class="mt-1 text-caption text-warning">{{ t('comments.rules.full', { max: formatNumber(RULE_LIMITS.rules, locale) }) }}</p>

    <UiSkeletonRows v-if="waiting" class="mt-2" shape="lines" :rows="3" aria-busy="true" />
    <UiErrorState v-else-if="failed && !rules.length" compact class="mt-2" :message="t('comments.rules.failed')" :retrying="loading" @retry="$emit('retry')" />
    <p v-else-if="!rules.length && !loading" class="mt-2 text-caption text-soft">{{ t(canManage ? 'comments.rules.empty' : 'comments.rules.emptyRead') }}</p>
    <ol v-else class="mt-1">
      <li v-for="(r, i) in rules" :key="r.id" class="flex items-start gap-2 border-b border-line-soft py-2 last:border-0 last:pb-0">
        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-x-1.5">
            <span class="min-w-0 font-semibold break-words"><span class="tabular-nums">{{ formatNumber(i + 1, locale) }}.</span> {{ r.name }}</span>
            <UiChip v-if="matched && r.id === matched" tone="info">{{ t('comments.rules.matched') }}</UiChip>
            <UiChip v-if="!canManage" :tone="r.active ? 'ok' : 'mute'">{{ t(r.active ? 'comments.rules.on' : 'comments.rules.off') }}</UiChip>
          </p>
          <p class="text-caption break-words text-muted">{{ matches(r) }}</p>
          <p class="text-caption">{{ t(`comments.rules.sends.${ruleAction(r)}`) }}</p>
        </div>
        <template v-if="canManage">
          <UiSwitch
            class="mt-0.5 shrink-0"
            hide-label
            :label="t('comments.rules.switch', { name: r.name })"
            :model-value="r.active !== false"
            :disabled="busy !== null"
            :loading="busy === r.id"
            @update:model-value="$emit('toggle', r, $event)"
          />
          <UiMenu :label="t('comments.rules.actions', { name: r.name })" placement="end" width="w-48">
            <template #trigger="{ toggle, attrs }">
              <UiButton icon="dots" :label="t('comments.rules.actions', { name: r.name })" variant="ghost" size="sm" v-bind="attrs" :data-rule-menu="r.id" @click="toggle" />
            </template>
            <template #default="{ close }">
              <UiMenuItem icon="edit" @click="close(); $emit('edit', r)">{{ t('comments.rules.edit') }}</UiMenuItem>
              <UiMenuItem icon="arrowUp" :disabled="i === 0 || busy !== null" @click="close(); $emit('move', r, -1)">{{ t('comments.rules.up') }}</UiMenuItem>
              <UiMenuItem icon="arrowDown" :disabled="i === rules.length - 1 || busy !== null" @click="close(); $emit('move', r, 1)">{{ t('comments.rules.down') }}</UiMenuItem>
              <UiMenuDivider />
              <UiMenuItem icon="trash" tone="danger" @click="close(); $emit('remove', r)">{{ t('comments.rules.delete') }}</UiMenuItem>
            </template>
          </UiMenu>
        </template>
      </li>
    </ol>
  </UiEndPanelSection>
</template>
