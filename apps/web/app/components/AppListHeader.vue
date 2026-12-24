<script setup lang="ts">
/**
 * The header of a work list (inbox, board, orders): a title, a badge, actions at the reading end, a link to the
 * guide, and a strip under it (quick filters on phones). Like UiPageHeader, but the title's tag is the page's
 * choice: these screens have a filter column from `lg` whose title is the `h1`, so here it is an `h2` there and the
 * `h1` below `lg`.
 */
withDefaults(defineProps<{ title: string; tag?: 'h1' | 'h2'; helpHref?: string }>(), { tag: 'h1', helpHref: undefined })
const { t } = useI18n()
</script>

<template>
  <header class="mb-4">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
      <div class="flex min-w-0 flex-wrap items-center gap-3">
        <component :is="tag" class="font-display text-h1 font-bold tracking-[-0.01em]">{{ title }}</component>
        <slot name="badge" />
      </div>
      <div v-if="$slots.actions || helpHref" class="flex flex-wrap items-center gap-2">
        <a v-if="helpHref" :href="helpHref" target="_blank" rel="noopener" class="relative inline-flex h-7 items-center gap-1.5 rounded-control px-2 text-caption font-medium text-muted hit-44 hover:bg-surface-hover hover:text-ink max-md:hidden">
          <UiIcon name="book" :size="14" />{{ t('ui.help.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
        </a>
        <slot name="actions" />
      </div>
    </div>
    <div v-if="$slots.default" class="mt-3"><slot /></div>
  </header>
</template>
