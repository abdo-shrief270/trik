<script setup lang="ts">
import type { PropType } from 'vue'

/**
 * Nothing to show, and what to do about it. Four variants:
 *
 * - `default`: icon, title, one sentence, optional buttons (the slot).
 * - `first-run`: the feature has never been used. Say what will appear here, up to 3 numbered `steps`, one primary
 *   action in the slot, and a guide link (`learn-more-href`). An `#illustration` slot replaces the icon.
 * - `filtered`: there is data, but the filters hide it. Put a "Clear filters" button in the slot.
 * - `done`: an emptied queue ("all caught up"): calm, no action needed.
 *
 *   <UiEmptyState variant="first-run" icon="orders" :title="t('board.empty.title')" :body="t('board.empty.body')"
 *     :steps="[t('board.empty.step1'), t('board.empty.step2')]" :learn-more-href="helpUrl('confirmation-board', locale)">
 *     <UiButton to="/settings/stores">{{ t('board.empty.connect') }}</UiButton>
 *   </UiEmptyState>
 */
const props = defineProps({
  icon: { type: String as PropType<IconName>, default: undefined },
  title: { type: String, required: true },
  body: { type: String, default: undefined },
  variant: { type: String as PropType<'default' | 'first-run' | 'filtered' | 'done'>, default: 'default' },
  steps: { type: Array as PropType<string[]>, default: () => [] },
  learnMoreHref: { type: String, default: undefined },
  learnMoreLabel: { type: String, default: undefined },
  compact: { type: Boolean, default: false },
})
const { t } = useI18n()
const glyph = computed<IconName>(() => props.icon ?? ({ default: 'inbox', 'first-run': 'inbox', filtered: 'filter', done: 'checkCircle' } as const)[props.variant])
const tile = computed(() => ({ default: 'bg-indigo-soft text-indigo', 'first-run': 'bg-indigo-soft text-indigo', filtered: 'bg-surface-sunken text-muted', done: 'bg-success-bg text-success' })[props.variant])
</script>

<template>
  <div class="flex flex-col items-center justify-center px-6 text-center" :class="compact ? 'py-8' : 'py-16'">
    <slot name="illustration">
      <span class="grid place-items-center rounded-2xl" :class="[tile, compact ? 'size-11' : 'size-14']"><UiIcon :name="glyph" :size="compact ? 20 : 26" /></span>
    </slot>
    <h2 class="font-bold" :class="compact ? 'mt-3 text-body' : 'mt-5 text-lg'">{{ title }}</h2>
    <p v-if="body" class="mt-2 max-w-md leading-relaxed text-muted">{{ body }}</p>
    <ol v-if="steps.length" class="mt-5 flex w-full max-w-md flex-col gap-2.5 text-start">
      <li v-for="(step, i) in steps.slice(0, 3)" :key="i" class="flex items-start gap-3">
        <span class="grid size-6 shrink-0 place-items-center rounded-chip bg-indigo-soft text-caption font-bold text-indigo-strong tabular-nums" aria-hidden="true">{{ i + 1 }}</span>
        <span class="leading-relaxed">{{ step }}</span>
      </li>
    </ol>
    <div v-if="$slots.default" class="mt-6 flex flex-wrap justify-center gap-2"><slot /></div>
    <a v-if="learnMoreHref" :href="learnMoreHref" target="_blank" rel="noopener" class="mt-4 inline-flex items-center gap-1.5 text-sm font-semibold text-indigo hover:underline max-md:min-h-11">
      <UiIcon name="book" :size="16" />{{ learnMoreLabel ?? t('ui.help.learnMore') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
    </a>
  </div>
</template>
