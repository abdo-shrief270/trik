<script setup lang="ts">
/**
 * A "?" button that explains a term in place: 2-3 sentences and an optional "Learn more" link to a guide.
 * Opens on click, Enter and Space (never on hover alone); Esc or a click outside closes it and focus returns to
 * the button. The panel is a small non-modal dialog, so screen readers announce its title and text.
 *
 *   <UiHelp :title="t('help.window.title')" :href="helpUrl('message-templates', locale)">{{ t('help.window.body') }}</UiHelp>
 *
 * Put it right after the term it explains (a label, a column header, a stat's label).
 */
const props = withDefaults(defineProps<{ title: string; text?: string; href?: string; linkLabel?: string; side?: 'top' | 'bottom' }>(), {
  text: undefined,
  href: undefined,
  linkLabel: undefined,
  side: 'bottom',
})
const { t } = useI18n()
const id = useId()
const open = ref(false)
const root = ref<HTMLElement | null>(null)
const button = ref<HTMLButtonElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const { style } = usePopover(button, panel, open, () => props.side)

async function toggle() {
  open.value = !open.value
  if (open.value) {
    await nextTick()
    panel.value?.focus()
  }
}
function close(refocus: boolean) {
  if (!open.value) return
  open.value = false
  if (refocus) button.value?.focus()
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && open.value) {
    e.stopPropagation() // inside a <dialog>, Esc closes the help first, not the dialog
    e.preventDefault()
    close(true)
  }
}
function onDocPointer(e: Event) {
  if (root.value && !root.value.contains(e.target as Node)) close(false)
}
function onFocusOut(e: FocusEvent) {
  const to = e.relatedTarget as Node | null
  if (to && root.value && !root.value.contains(to)) close(false)
}
onMounted(() => document.addEventListener('pointerdown', onDocPointer))
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocPointer))
</script>

<template>
  <span ref="root" class="relative inline-flex align-middle" @keydown="onKey" @focusout="onFocusOut">
    <button
      ref="button"
      type="button"
      class="relative grid size-5 place-items-center rounded-pill text-muted transition-colors duration-fast hit-44 hover:bg-surface-hover hover:text-ink aria-expanded:bg-indigo-soft aria-expanded:text-indigo-strong"
      :aria-label="t('ui.help.about', { topic: title })"
      :aria-expanded="open"
      :aria-controls="open ? id : undefined"
      @click="toggle"
    >
      <UiIcon name="help" :size="16" />
    </button>
    <div
      v-if="open"
      :id="id"
      ref="panel"
      role="dialog"
      :aria-label="title"
      tabindex="-1"
      class="fixed z-menu w-72 max-w-[calc(100vw-1rem)] rounded-card border border-line bg-surface-raised p-3 text-start text-caption font-normal whitespace-normal text-ink shadow-2 outline-none"
      :style="style"
    >
      <p class="text-body font-semibold">{{ title }}</p>
      <div class="mt-1 text-muted"><slot>{{ text }}</slot></div>
      <a v-if="href" :href="href" target="_blank" rel="noopener" class="mt-2 inline-flex items-center gap-1.5 font-medium text-indigo hover:underline max-md:min-h-11">
        {{ linkLabel ?? t('ui.help.learnMore') }}<UiIcon name="externalLink" :size="12" /><span class="sr-only">{{ t('ui.newTab') }}</span>
      </a>
    </div>
  </span>
</template>
