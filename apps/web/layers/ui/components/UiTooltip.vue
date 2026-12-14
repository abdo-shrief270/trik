<script setup lang="ts">
/**
 * A short hint for the control it wraps: shown on hover, on keyboard focus and on a long press (touch); Esc hides it.
 * The text is linked with `aria-describedby`, so screen readers get it without hovering.
 *
 *   <UiTooltip :text="t('board.riskHint')"><UiBadge tone="danger">82</UiBadge></UiTooltip>
 *
 * Never put information only in a tooltip (touch users may miss it): for an explanation use UiHelp.
 * On an icon-only UiButton the label is already the name: pass `:describe="false"` so it is not read twice.
 */
const props = withDefaults(defineProps<{ text: string; side?: 'top' | 'bottom'; describe?: boolean; delay?: number }>(), { side: 'top', describe: true, delay: 350 })
const id = useId()
const open = ref(false)
const root = ref<HTMLElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const { style } = usePopover(root, panel, open, () => props.side)
let timer: ReturnType<typeof setTimeout> | undefined

function show(after = 0) {
  clearTimeout(timer)
  timer = setTimeout(() => { open.value = true }, after)
}
function hide() {
  clearTimeout(timer)
  open.value = false
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && open.value) hide()
}
// long press: show after 500 ms, keep it for a moment after the finger lifts
function onTouchStart() { show(500) }
function onTouchEnd() {
  if (open.value) timer = setTimeout(hide, 2000)
  else clearTimeout(timer)
}

// describe the wrapped control itself (the first focusable element, else the first child)
function target(): Element | null {
  return root.value?.querySelector('a[href], button, input, select, textarea, [tabindex]') ?? root.value?.firstElementChild ?? null
}
onMounted(() => {
  if (props.describe) target()?.setAttribute('aria-describedby', id)
})
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <span
    ref="root"
    class="inline-flex max-w-full"
    @mouseenter="show(delay)"
    @mouseleave="hide"
    @focusin="show()"
    @focusout="hide"
    @keydown="onKey"
    @touchstart.passive="onTouchStart"
    @touchend.passive="onTouchEnd"
    @touchcancel.passive="hide"
  >
    <slot />
    <span
      v-show="open"
      :id="id"
      ref="panel"
      role="tooltip"
      class="pointer-events-none fixed z-toast w-max max-w-64 rounded-control bg-surface-inverse px-2.5 py-1.5 text-start text-caption font-medium whitespace-normal text-white shadow-2"
      :style="style"
    >{{ text }}</span>
  </span>
</template>
