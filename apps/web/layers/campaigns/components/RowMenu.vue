<script setup lang="ts">
/**
 * The "⋯" menu of a row inside a table. UiMenu's panel is a child of its trigger, so a table's own scroller cuts it
 * off; this one is drawn over the page, beside the button (above it near the bottom of the window). Same keys as UiMenu:
 * arrows, Home/End, Esc (focus goes back to the button), a click or a scroll outside closes it. Rows are UiMenuItem.
 *
 *   <RowMenu :label="t('campaigns.menu.of', { name })" v-slot="{ close }"><UiMenuItem @click="close(); open()">…</UiMenuItem></RowMenu>
 */
const props = defineProps<{ label: string }>()
const open = ref(false)
const button = ref<HTMLElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const style = ref<Record<string, string>>({})
const id = useId()

const items = () => [...(panel.value?.querySelectorAll<HTMLElement>('[role^="menuitem"]:not([disabled])') ?? [])]
function place() {
  const b = button.value?.getBoundingClientRect()
  const p = panel.value
  if (!b || !p) return
  const rtl = document.documentElement.dir === 'rtl'
  const below = b.bottom + 6 + p.offsetHeight <= window.innerHeight - 8
  const left = rtl ? b.left : b.right - p.offsetWidth
  style.value = {
    top: `${Math.max(8, below ? b.bottom + 6 : b.top - 6 - p.offsetHeight)}px`,
    left: `${Math.min(Math.max(8, left), window.innerWidth - p.offsetWidth - 8)}px`,
  }
}
async function show() {
  open.value = true
  await nextTick()
  place()
  ;(items()[0] ?? panel.value)?.focus({ preventScroll: true })
}
function close(refocus = true) {
  open.value = false
  if (refocus) button.value?.querySelector('button')?.focus({ preventScroll: true })
}
function onKey(e: KeyboardEvent) {
  const list = items()
  if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); return close() }
  if (e.key === 'Tab') { e.preventDefault(); return close() }
  const to = rovingIndex(e.key, list.indexOf(document.activeElement as HTMLElement), list.length, { orientation: 'vertical' })
  if (to < 0) return
  e.preventDefault()
  list[to]?.focus()
}
const outside = (e: Event) => {
  const at = e.target as Node
  if (open.value && !panel.value?.contains(at) && !button.value?.contains(at)) close(false)
}
onMounted(() => {
  document.addEventListener('pointerdown', outside)
  window.addEventListener('scroll', outside, true)
  window.addEventListener('resize', outside)
})
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', outside)
  window.removeEventListener('scroll', outside, true)
  window.removeEventListener('resize', outside)
})
</script>

<template>
  <span ref="button" class="inline-flex">
    <UiButton icon="more" :label="props.label" variant="ghost" size="sm" aria-haspopup="menu" :aria-expanded="open" :aria-controls="open ? id : undefined" @click="open ? close() : show()" />
    <Teleport v-if="open" to="body">
      <div :id="id" ref="panel" role="menu" tabindex="-1" :aria-label="props.label" class="fixed z-menu w-56 rounded-card border border-line bg-surface-raised p-1.5 text-start text-ink shadow-2 outline-none" :style="style" @keydown="onKey">
        <slot :close="close" />
      </div>
    </Teleport>
  </span>
</template>
