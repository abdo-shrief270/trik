<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * The top of a page: an optional back link, the page's one `h1`, a subtitle, actions at the reading end, and a
 * link to the page's guide. On phones the actions wrap under the title.
 *
 *   <UiPageHeader :title="t('orders.all')" :subtitle="t('orders.sub')" back-to="/" :back-label="t('nav.home')" :help-href="helpUrl('orders', locale)">
 *     <template #actions><UiButton to="/orders/new"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton></template>
 *   </UiPageHeader>
 *
 * Slots: `actions`, `badge` (next to the title), default (under the header: tabs or filters).
 */
defineProps({
  title: { type: String, required: true },
  subtitle: { type: String, default: undefined },
  backTo: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  backLabel: { type: String, default: undefined },
  helpHref: { type: String, default: undefined },
  helpLabel: { type: String, default: undefined },
})
const { t } = useI18n()
</script>

<template>
  <header class="mb-6 lg:mb-8">
    <NuxtLink v-if="backTo" :to="backTo" class="relative mb-3 inline-flex items-center gap-1.5 text-sm font-semibold text-indigo hit-44 hover:underline">
      <UiIcon name="arrowStart" :size="16" />{{ backLabel ?? t('ui.back') }}
    </NuxtLink>
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="font-display text-h1 font-bold tracking-[-0.02em] lg:text-h1-lg">{{ title }}</h1>
          <slot name="badge" />
        </div>
        <p v-if="subtitle" class="mt-1.5 max-w-2xl leading-relaxed text-muted">{{ subtitle }}</p>
      </div>
      <div v-if="$slots.actions || helpHref" class="flex flex-wrap items-center gap-2">
        <a v-if="helpHref" :href="helpHref" target="_blank" rel="noopener" class="relative inline-flex h-9 items-center gap-1.5 rounded-control px-2 text-sm font-semibold text-muted hit-44 hover:bg-ink/5 hover:text-ink">
          <UiIcon name="book" :size="16" />{{ helpLabel ?? t('ui.help.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
        </a>
        <slot name="actions" />
      </div>
    </div>
    <div v-if="$slots.default" class="mt-5"><slot /></div>
  </header>
</template>
