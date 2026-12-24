<script setup lang="ts">
/**
 * A modal (or a side drawer with `side`). Built on <dialog>: the browser traps focus, Esc closes it, and the
 * rest of the page is inert. Focus returns to whatever opened it.
 *
 *   <UiModal v-model="open" :title="t('x.title')" size="sm">
 *     …
 *     <template #footer><UiButton variant="ghost" @click="open = false">{{ t('ui.cancel') }}</UiButton> …</template>
 *   </UiModal>
 *
 * `:dismissible="false"` while saving: no close button, Esc and the backdrop do nothing.
 * For filters and pickers on phones use UiSheet; for a yes/no question use `useConfirm()`.
 */
const props = withDefaults(defineProps<{ title: string; side?: boolean; size?: 'sm' | 'md' | 'lg'; dismissible?: boolean }>(), { side: false, size: 'md', dismissible: true })
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const { dialog, onClose, onCancel, onBackdrop } = useDialog(open, () => props.dismissible)
const titleId = useId()
</script>

<template>
  <dialog
    ref="dialog"
    :aria-labelledby="titleId"
    class="max-h-none bg-transparent p-0 text-ink"
    :class="props.side ? 'ui-drawer-end m-0 ms-auto h-dvh w-full max-w-md' : 'ui-dialog m-auto w-[calc(100%-2rem)] max-w-none'"
    @close="onClose"
    @cancel="onCancel"
    @click="onBackdrop"
  >
    <div
      class="flex flex-col bg-surface-raised shadow-3"
      :class="props.side ? 'h-full' : ['max-h-[85dvh] rounded-card', { sm: 'max-w-sm', md: 'max-w-[462px]', lg: 'max-w-3xl' }[props.size], 'mx-auto']"
    >
      <header class="flex items-center justify-between gap-4 px-4 pt-3.5 pb-1">
        <h2 :id="titleId" class="text-title font-semibold">{{ title }}</h2>
        <button v-if="dismissible" type="button" class="relative -me-1.5 grid size-7 shrink-0 place-items-center rounded-control text-muted hit-44 hover:bg-surface-hover hover:text-ink" :aria-label="t('ui.close')" @click="open = false">
          <UiIcon name="x" :size="16" />
        </button>
      </header>
      <!-- relative: absolutely positioned bits in the content (sr-only text) scroll with it, instead of making the dialog itself scroll -->
      <div class="relative flex-1 overflow-y-auto px-4 py-3"><slot /></div>
      <footer v-if="$slots.footer" class="flex flex-wrap justify-end gap-2 border-t border-line px-4 py-3"><slot name="footer" /></footer>
    </div>
  </dialog>
</template>
