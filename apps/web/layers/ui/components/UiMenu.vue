<script setup lang="ts">
/**
 * A dropdown: the trigger slot gets `toggle` and the ARIA props; items are any [role="menuitem"] (or menuitemradio / menuitemcheckbox) in the panel.
 * Arrow keys move, Home/End jump, Esc closes and returns focus, a click outside closes it.
 * `placement`: `start` / `end` open below the trigger, `up-start` / `up-end` above it; `side` opens beside it going
 * down, `side-up` beside it going up (a trigger at the bottom of the rail).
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

async function toggle() {
  open.value = !open.value
  if (open.value) {
    await nextTick()
    // always inside the panel, so the arrows and Esc reach it even when there is nothing to pick
    const target = items()[0] ?? panel.value
    target?.focus()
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
  <div ref="root" class="relative">
    <slot name="trigger" :toggle="toggle" :open="open" :attrs="triggerAttrs" />
    <Transition name="ui-pop">
      <div
        v-if="open"
        :id="id"
        ref="panel"
        role="menu"
        tabindex="-1"
        :aria-label="props.label"
        class="ui-menu absolute outline-none z-menu rounded-card border border-line bg-surface-raised p-1.5 text-ink shadow-2"
        :class="[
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
