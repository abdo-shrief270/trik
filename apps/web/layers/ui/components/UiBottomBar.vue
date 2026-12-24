<script setup lang="ts">
/**
 * The bottom action bar: the one or two actions of a page or a sheet, pinned above the phone tab bar (and at the
 * foot of the page from `md`). An order page's "Confirm order", a form's "Save changes" with "Discard".
 *
 *   <UiBottomBar :label="t('order.actions')">
 *     <template #note>{{ t('forms.unsaved', { n: 1 }) }}</template>
 *     <UiButton variant="secondary" @click="discard">{{ t('ui.discard') }}</UiButton>
 *     <UiButton :loading="saving" @click="save">{{ t('ui.save') }}</UiButton>
 *   </UiBottomBar>
 *
 * It is sticky at the bottom of its scroller, so put it last inside the page. On a phone the buttons share the
 * width. `#note`: a short line at the start (an unsaved-changes count, a total). `phone-only` hides it from `md`
 * (the same actions already sit in the top bar there).
 */
withDefaults(defineProps<{ label: string; phoneOnly?: boolean }>(), { phoneOnly: false })
</script>

<template>
  <div role="group" :aria-label="label" class="sticky bottom-0 z-sticky mt-auto flex shrink-0 flex-wrap items-center gap-2 border-t border-line bg-surface px-gutter py-2.5" :class="phoneOnly ? 'md:hidden' : ''">
    <p v-if="$slots.note" class="min-w-0 flex-1 text-caption text-muted max-md:basis-full"><slot name="note" /></p>
    <div class="ms-auto flex items-center gap-2 max-md:w-full max-md:[&>*]:flex-1"><slot /></div>
  </div>
</template>
