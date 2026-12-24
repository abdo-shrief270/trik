<script setup lang="ts">
/**
 * A dropdown: the trigger slot gets `toggle` and the ARIA props; items are any [role="menuitem"] (or menuitemradio / menuitemcheckbox) in the panel.
 * Arrow keys move, Home/End jump, Esc closes and returns focus, a click outside closes it.
 * `placement`: `start` / `end` open below the trigger, `up-start` / `up-end` above it; `side` opens beside it going
 * down, `side-up` beside it going up (a trigger at the bottom of the rail).
 *
 * A menu that would be clipped by a box that scrolls (a table, a panel) or by the window's edge is lifted out: same place,
 * fixed to the window and moved inside it, and it follows its trigger while the page scrolls.
 *
 * Items are best written as UiMenuItem (icon, label, key cap, danger tone); any [role="menuitem"] works.
 *
 *   <UiMenu :label="t('x.actions')" placement="end">
 *     <template #trigger="{ toggle, attrs }"><UiButton icon="more" :label="t('x.actions')" variant="ghost" v-bind="attrs" @click="toggle" /></template>
 *     <template #default="{ close }"><UiMenuItem icon="edit" @click="close(); edit()">{{ t('x.edit') }}</UiMenuItem></template>
 *   </UiMenu>
 */
const props = withDefaults(defineProps<{ label: string; placement?: 'start' | 'end' | 'side' | 'side-up' | 'up-start' | 'up-end'; width?: string }>(), { placement: 'start', width: 'w-64' })
const open = ref(false)
const root = ref<HTMLElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const id = useId()
const triggerAttrs = computed(() => ({ 'aria-haspopup': 'menu' as const, 'aria-expanded': open.value, 'aria-controls': id }))

function items(): HTMLElement[] {
  return [...(panel.value?.querySelectorAll<HTMLElement>('[role^="menuitem"]:not([disabled])') ?? [])] // and menuitemradio, menuitemcheckbox
}

/** Fixed coordinates while the panel is lifted out of a box that would clip it; null: it sits under its trigger. */
const lifted = ref<{ top: string; left: string } | null>(null)
function wouldBeClipped(el: HTMLElement): boolean {
  const r = el.getBoundingClientRect()
  // Past the window's own edge, or nearly: it is measured while it grows in (ui-pop), a few pixels smaller than it will be.
  const near = 16
  if (r.left < near || r.right > document.documentElement.clientWidth - near || r.top < 0 || r.bottom > window.innerHeight - near) return true
  for (let box = root.value?.parentElement; box && box !== document.body; box = box.parentElement) {
    const { overflowX, overflowY } = getComputedStyle(box)
    if (overflowX === 'visible' && overflowY === 'visible') continue
    const b = box.getBoundingClientRect()
    if (r.left < b.left - 1 || r.right > b.right + 1 || r.top < b.top - 1 || r.bottom > b.bottom + 1) return true
  }
  return false
}
function lift() {
  const trigger = root.value?.querySelector<HTMLElement>('[aria-haspopup]') ?? root.value
  if (!trigger || !panel.value) return
  const at = placeMenu(trigger.getBoundingClientRect(), { width: panel.value.offsetWidth, height: panel.value.offsetHeight }, { width: document.documentElement.clientWidth, height: window.innerHeight }, props.placement, getComputedStyle(trigger).direction === 'rtl')
  lifted.value = { top: `${at.top}px`, left: `${at.left}px` }
}
const follow = () => { if (lifted.value) lift() }
watch(open, (on) => {
  if (!on) return
  lifted.value = null
  window.addEventListener('scroll', follow, true)
  window.addEventListener('resize', follow)
})
watch(open, (on) => { if (!on) unfollow() })
function unfollow() {
  window.removeEventListener('scroll', follow, true)
  window.removeEventListener('resize', follow)
}
onBeforeUnmount(unfollow)

async function toggle() {
  open.value = !open.value
  if (open.value) {
    await nextTick()
    if (panel.value && wouldBeClipped(panel.value)) lift()
    // always inside the panel, so the arrows and Esc reach it even when there is nothing to pick
    const target = items()[0] ?? panel.value
    target?.focus({ preventScroll: !!lifted.value })
  }
}

function close(refocus = true) {
  open.value = false
  if (refocus) root.value?.querySelector<HTMLElement>('[aria-haspopup]')?.focus()
}

function onKey(e: KeyboardEvent) {
  const list = items()
  const i = list.indexOf(document.activeElement as HTMLElement)
  if (e.key === 'Escape') { e.preventDefault(); close() }
  else if (e.key === 'Tab') close(false)
  else {
    const to = rovingIndex(e.key, i, list.length, { orientation: 'vertical' })
    if (to < 0) return
    e.preventDefault()
    list[to]?.focus()
  }
}

function onDocClick(e: MouseEvent) {
  if (open.value && root.value && !root.value.contains(e.target as Node)) close(false)
}
onMounted(() => document.addEventListener('click', onDocClick))
onBeforeUnmount(() => document.removeEventListener('click', onDocClick))

defineExpose({ close })
</script>

<template>
  <!-- raised while open: a trigger inside a row or a card with a layer of its own would open its menu under the next one -->
  <div ref="root" class="relative" :style="open ? { zIndex: 'var(--trik-z-menu)' } : undefined">
    <slot name="trigger" :toggle="toggle" :open="open" :attrs="triggerAttrs" />
    <Transition name="ui-pop">
      <div
        v-if="open"
        :id="id"
        ref="panel"
        role="menu"
        tabindex="-1"
        :aria-label="props.label"
        class="ui-menu outline-none z-menu rounded-card border border-line bg-surface-raised p-1.5 text-ink shadow-2"
        :style="lifted ? { inset: 'auto', margin: 0, ...lifted } : undefined"
        :data-lifted="lifted ? '' : undefined"
        :class="[
          lifted ? 'fixed' : 'absolute',
          props.width,
          props.placement === 'side' ? 'start-full top-0 ms-2 origin-top-left rtl:origin-top-right' : props.placement === 'side-up' ? 'start-full bottom-0 ms-2 origin-bottom-left rtl:origin-bottom-right' : props.placement.startsWith('up') ? 'bottom-full mb-1.5 origin-bottom' : 'top-full mt-1.5 origin-top',
          props.placement.endsWith('end') ? 'end-0' : props.placement.endsWith('start') ? 'start-0' : '',
        ]"
        @keydown="onKey"
      >
        <slot :close="close" />
      </div>
    </Transition>
  </div>
</template>
