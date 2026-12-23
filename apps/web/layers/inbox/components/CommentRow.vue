<script setup lang="ts">
import { commentChips, postTitle, shortPostId, type ChannelComment } from '../utils/comments'

/**
 * One comment in the queue: who, where, when, the words, and what has happened to it so far (chips).
 * A link that keeps the list's filters and opens the comment (`?c=`).
 */
const props = defineProps<{ comment: ChannelComment; active: boolean; ruleName: string | null }>()
const { t, locale } = useI18n()
const route = useRoute()
const name = computed(() => props.comment.author?.name?.trim() || t('comments.unknownAuthor'))
const chips = computed(() => commentChips(props.comment, props.ruleName))
const channel = computed(() => t(`comments.channel.${props.comment.channel === 'instagram' ? 'instagram' : 'facebook'}`))
</script>

<template>
  <NuxtLink
    :to="{ query: { ...route.query, c: comment.id } }"
    :data-comment="comment.id"
    :aria-current="active ? 'true' : undefined"
    class="relative flex gap-2.5 border-b border-line px-3.5 py-2.75 text-ink transition-colors duration-fast"
    :class="active ? 'bg-surface-selected' : 'hover:bg-surface-hover'"
  >
    <span v-if="active" class="absolute inset-y-0 start-0 w-0.75 bg-indigo" aria-hidden="true" />
    <UiAvatar :id="comment.author?.id ?? comment.id" :name="name" size="md" />
    <span class="block min-w-0 flex-1">
      <span class="flex items-center gap-1.5">
        <span class="min-w-0 truncate font-semibold">{{ name }}</span>
        <UiIcon name="chat" :size="14" :label="channel" class="shrink-0" :class="comment.channel === 'instagram' ? 'text-tag-pink' : 'text-tag-blue'" />
        <span class="ms-auto shrink-0 ps-1 text-caption text-muted">{{ shortTime(comment.commented_at, locale) }}</span>
      </span>
      <span class="mt-px block truncate text-caption" dir="auto">{{ comment.text?.trim() || t('comments.noText') }}</span>
      <span v-if="comment.post_id" class="block truncate text-caption text-muted">{{ t('comments.onPost') }} <bdi v-if="postTitle(comment.post)">{{ postTitle(comment.post) }}</bdi><bdi v-else dir="ltr">{{ shortPostId(comment.post_id) }}</bdi></span>
      <span v-if="chips.length" class="mt-1.5 flex flex-wrap gap-1.5">
        <UiChip v-for="chip in chips" :key="chip.id" :tone="chip.tone" class="max-w-full"><span class="truncate">{{ t(`comments.chips.${chip.key}`, chip.params ?? {}) }}</span></UiChip>
      </span>
    </span>
  </NuxtLink>
</template>
