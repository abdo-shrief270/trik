<script setup lang="ts">
/**
 * A sheet for filters, pickers and "More" menus. On phones it rises from the bottom (rounded top, at most 85% of the
 * screen, safe-area padding); from `md` up it is a drawer at the reading end, or a centred dialog with
 * `desktop="modal"`. Same <dialog> behaviour as UiModal: focus trap, Esc, backdrop click, focus returns.
 *
 *   <UiButton variant="secondary" @click="filters = true"><UiIcon name="filter" :size="16" />{{ t('x.filters') }}</UiButton>
 *   <UiSheet v-model="filters" :title="t('x.filters')">
 *     …
 *     <template #footer><UiButton block @click="filters = false">{{ t('x.show', { n }) }}</UiButton></template>
 *   </UiSheet>
 *
 * `flush` removes the body's padding (content that brings its own: an end panel).
 * Slots: default, `footer`, and `header` (replaces the title text: an avatar and a name; keep `title` set, it stays
 * the dialog's accessible name when the slot has no heading of its own).
 */
const props = withDefaults(defineProps<{ title: string; desktop?: 'drawer' | 'modal'; dismissible?: boolean; flush?: boolean }>(), { desktop: 'drawer', dismissible: true, flush: false })
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const { dialog, onClose, onCancel, onBackdrop } = useDialog(open, () => props.dismissible)
const titleId = useId()
</script>

<template>
  <dialog
    ref="dialog"
    :aria-labelledby="$slots.header ? undefined : titleId"
    :aria-label="$slots.header ? title : undefined"
    class="ui-sheet m-0 mt-auto max-h-none w-full max-w-none bg-transparent p-0 text-ink"
    :data-desktop="props.desktop"
    :class="props.desktop === 'drawer' ? 'md:ms-auto md:mt-0 md:h-dvh md:max-w-md' : 'md:m-auto md:w-[calc(100%-2rem)] md:max-w-[462px]'"
    @close="onClose"
    @cancel="onCancel"
    @click="onBackdrop"
  >
    <div
      class="flex max-h-[85dvh] flex-col rounded-t-sheet bg-surface-raised pb-[env(safe-area-inset-bottom)] shadow-3"
      :class="props.desktop === 'drawer' ? 'md:h-full md:max-h-none md:rounded-none' : 'md:rounded-card'"
    >
      <span class="mx-auto mt-2 h-1 w-10 shrink-0 rounded-pill bg-line md:hidden" aria-hidden="true" />
      <header class="flex items-center justify-between gap-4 border-b border-line px-4 py-2.5">
        <slot name="header"><h2 :id="titleId" class="text-title font-semibold">{{ title }}</h2></slot>
        <button v-if="dismissible" type="button" class="relative -me-1.5 grid size-7 shrink-0 place-items-center rounded-control text-muted hit-44 hover:bg-surface-hover hover:text-ink" :aria-label="t('ui.close')" @click="open = false">
          <UiIcon name="x" :size="16" />
        </button>
      </header>
      <!-- relative: absolutely positioned bits in the content (sr-only text) scroll with it, instead of making the dialog itself scroll -->
      <div class="relative flex-1 overflow-y-auto" :class="flush ? '' : 'px-4 py-3'"><slot /></div>
      <footer v-if="$slots.footer" class="flex flex-wrap justify-end gap-2 border-t border-line px-4 py-3"><slot name="footer" /></footer>
    </div>
  </dialog>
</template>
