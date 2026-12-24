<script setup lang="ts">
import type { PropType } from 'vue'

/**
 * Nothing to show, and what to do about it (M2). The text sits where the first row would be, at the reading start:
 * the title says what is true, the body says when it fills, then one action. Four variants:
 *
 * - `default`: title, one sentence, optional buttons (the slot).
 * - `first-run`: the feature has never been used. Say what will appear here, up to 3 numbered `steps`, one primary
 *   action in the slot, and a guide link (`learn-more-href`).
 * - `filtered`: there is data, but the filters hide it. Put a "Clear filters" button in the slot. Never a drawing.
 * - `done`: an emptied queue ("Done for today"): calm, no action needed.
 *
 *   <UiEmptyState variant="first-run" art="parcel" :title="t('orders.empty.title')" :body="t('orders.empty.body')"
 *     :learn-more-href="helpUrl('orders', locale)">
 *     <UiButton to="/settings/stores">{{ t('orders.empty.connect') }}</UiButton>
 *   </UiEmptyState>
 *
 * `art` adds the 3D drawing (UiTrik3D, with its flat fallback): `mark` only when work is finished (`done`), `parcel`
 * only before the first order (`first-run`). One per screen, never in a table or the inbox list. `art-size` in px
 * (default 96; 56 when `compact`). `icon` shows a small glyph before the title. `centered` is for a whole empty pane
 * (an empty chat). The `#illustration` slot replaces the drawing.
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
  art: { type: String as PropType<'mark' | 'parcel'>, default: undefined },
  artSize: { type: Number, default: undefined },
  centered: { type: Boolean, default: false },
})
const { t } = useI18n()
// a filter state is not an achievement: it never gets a drawing
const drawing = computed(() => (props.variant === 'filtered' ? undefined : props.art))
</script>

<template>
  <div class="flex flex-col px-4" :class="[compact ? 'py-5' : 'py-8', centered ? 'items-center justify-center text-center' : 'items-start text-start']">
    <slot name="illustration">
      <UiTrik3D v-if="drawing" :scene="drawing === 'mark' ? (variant === 'done' ? 'success' : 'mark') : (variant === 'first-run' ? 'empty' : 'parcel')" :size="artSize ?? (compact ? 56 : 96)" class="mb-3" />
    </slot>
    <h2 class="flex items-center gap-1.5 font-semibold" :class="compact ? 'text-body' : 'text-title'">
      <UiIcon v-if="icon" :name="icon" :size="16" class="text-muted" />{{ title }}
    </h2>
    <p v-if="body" class="mt-1 max-w-md text-muted" :class="compact ? 'text-caption' : ''">{{ body }}</p>
    <ol v-if="steps.length" class="mt-3 flex w-full max-w-md flex-col gap-2 text-start">
      <li v-for="(step, i) in steps.slice(0, 3)" :key="i" class="flex items-start gap-2.5">
        <span class="mt-px grid size-5 shrink-0 place-items-center rounded-pill bg-indigo-soft text-micro font-bold text-indigo-strong tabular-nums" aria-hidden="true">{{ i + 1 }}</span>
        <span>{{ step }}</span>
      </li>
    </ol>
    <div v-if="$slots.default" class="mt-3 flex flex-wrap gap-2" :class="centered ? 'justify-center' : ''"><slot /></div>
    <a v-if="learnMoreHref" :href="learnMoreHref" target="_blank" rel="noopener" class="mt-3 inline-flex items-center gap-1.5 text-caption font-medium text-indigo hover:underline max-md:min-h-11">
      <UiIcon name="book" :size="14" />{{ learnMoreLabel ?? t('ui.help.learnMore') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
    </a>
  </div>
</template>
