<script setup lang="ts">
import { safeUrl } from '../../orders/utils/ops'
import { postTitle, shortPostId, type CommentPost } from '../utils/comments'

/** The post a comment is on (W16): its picture, caption and day, as far as Meta said them, and how many comments it has. */
const props = defineProps<{ post: CommentPost }>()
const { t, locale } = useI18n()
const title = computed(() => postTitle(props.post))
const link = computed(() => safeUrl(props.post.permalink_url))
/** The rest of the caption, when the title is only its first line. */
const more = computed(() => {
  const caption = props.post.caption?.trim().replace(/\s+/g, ' ') ?? ''
  return title.value && caption !== title.value ? caption : ''
})
const n = (x: number) => formatNumber(x, locale.value)
</script>

<template>
  <div class="flex shrink-0 items-center gap-3 border-b border-line bg-surface-page px-3.5 py-2.5" data-comment-post>
    <OutsidePicture :src="post.picture_url" class="size-11 shrink-0 rounded-control border border-line">
      <span class="grid size-11 shrink-0 place-items-center rounded-control bg-surface-sunken text-muted" aria-hidden="true"><UiIcon name="note" :size="18" /></span>
    </OutsidePicture>
    <div class="min-w-0 flex-1">
      <p class="truncate font-medium"><bdi v-if="title">{{ title }}</bdi><template v-else>{{ t('comments.filters.post') }} <bdi dir="ltr">{{ shortPostId(post.id) }}</bdi></template></p>
      <p v-if="post.posted_at || more" class="truncate text-caption text-muted"><template v-if="post.posted_at">{{ t('comments.post.posted', { day: formatDate(post.posted_at, locale, 'short') }) }}</template><template v-if="post.posted_at && more"> · </template><bdi v-if="more">{{ more }}</bdi></p>
    </div>
    <p class="shrink-0 text-end text-caption text-muted tabular-nums">
      <span class="block">{{ t(`comments.post.comments.${pluralForm(post.comments, locale)}`, { n: n(post.comments) }) }}</span>
      <span class="block">{{ t('comments.openCount', { n: n(post.open) }) }}</span>
    </p>
    <a v-if="link" :href="link" target="_blank" rel="noopener noreferrer" class="relative shrink-0 text-caption font-medium text-indigo hit-44 hover:underline">{{ t('comments.post.view') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
  </div>
</template>
