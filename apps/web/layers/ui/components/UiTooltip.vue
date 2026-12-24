<script setup lang="ts">
/**
 * A short hint for the control it wraps: shown on hover, on keyboard focus and on a long press (touch); Esc hides it.
 * The text is added to the target's `aria-describedby` (what is already there stays), so screen readers get it
 * without hovering.
 *
 * Keyboard: the target is the first focusable element inside (a button, a link, a field). When there is none (a
 * badge, a number) the tooltip makes its first element focusable (`tabindex="0"`), so the hint can be reached
 * with Tab. Prefer wrapping a real control when one is there.
 *
 *   <UiTooltip :text="t('board.riskHint')"><UiBadge tone="danger">82</UiBadge></UiTooltip>
 *
 * Never put information only in a tooltip (touch users may miss it): for an explanation use UiHelp.
 * On an icon-only UiButton the label is already the name: pass `:describe="false"` so it is not read twice.
 * `side`: `top` (default), `bottom`, or beside the control at the reading `start` / `end` (the rail uses `end`).
 * `keys` shows the control's shortcut as a key cap after the text ("Snooze  S").
 */
const props = withDefaults(defineProps<{ text: string; side?: 'top' | 'bottom' | 'start' | 'end'; describe?: boolean; delay?: number; keys?: string }>(), { side: 'top', describe: true, delay: 400, keys: undefined })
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

// The wrapped control: the first focusable element; else the first child, which we make focusable ourselves.
const OURS = 'data-tooltip-tabindex'
function target(): Element | null {
  const el = root.value
  if (!el) return null
  const kids = [...el.children].filter((c) => c !== panel.value)
  const focusable = kids.map((c) => (c.matches(FOCUSABLE) ? c : c.querySelector(FOCUSABLE))).find(Boolean)
  if (focusable) return focusable
  const first = kids[0] ?? null
  if (first && !first.hasAttribute('tabindex')) {
    first.setAttribute('tabindex', '0')
    first.setAttribute(OURS, '')
  }
  return first
}
// Merge into aria-describedby (a field's hint or error id may already be there); again after each render, as a
// re-render of the slot may write the attribute back without ours.
function link() {
  const el = target()
  if (!el || !props.describe) return
  const merged = addIdRef(el.getAttribute('aria-describedby'), id)
  if (el.getAttribute('aria-describedby') !== merged) el.setAttribute('aria-describedby', merged)
}
onMounted(link)
onUpdated(link)
onBeforeUnmount(() => {
  clearTimeout(timer)
  const el = root.value?.querySelector(`[aria-describedby~="${id}"]`)
  const rest = removeIdRef(el?.getAttribute('aria-describedby'), id)
  if (rest) el?.setAttribute('aria-describedby', rest)
  else el?.removeAttribute('aria-describedby')
  root.value?.querySelector(`[${OURS}]`)?.removeAttribute('tabindex')
})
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
      class="pointer-events-none fixed z-toast inline-flex w-max max-w-80 items-center gap-1.5 rounded-chip bg-surface-inverse px-2 py-1 text-start text-caption font-medium whitespace-normal text-white shadow-2"
      :style="style"
    >{{ text }}<kbd v-if="keys" class="rounded-chip border border-white/25 px-1 font-sans text-micro" dir="ltr" aria-hidden="true">{{ keys }}</kbd></span>
  </span>
</template>
