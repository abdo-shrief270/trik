<script setup lang="ts">
import type { ChannelComment } from '../utils/comments'

/**
 * The rows of the comments queue, in their own component so typing a reply beside it never redraws them.
 * New rows slide in (UiListMotion); nothing moves while the pointer is over the list.
 */
defineProps<{ comments: ChannelComment[]; selected: string | null; ruleNames: Record<string, string>; hasMore: boolean; loadingMore: boolean; moreFailed: boolean }>()
defineEmits<{ more: [] }>()
const { t } = useI18n()
</script>

<template>
  <div>
    <UiListMotion tag="ul" :keys="comments.map((c) => c.id ?? '')">
      <li v-for="c in comments" :key="c.id">
        <CommentRow :comment="c" :active="c.id === selected" :rule-name="c.rule_id ? ruleNames[c.rule_id] ?? null : null" />
      </li>
    </UiListMotion>
    <div class="px-3.5 py-3">
      <p v-if="moreFailed" class="mb-2 text-caption text-danger">{{ t('comments.list.moreFailed') }}</p>
      <UiPagination :loaded="comments.length" :has-more="hasMore" :loading="loadingMore" @load-more="$emit('more')" />
    </div>
  </div>
</template>
