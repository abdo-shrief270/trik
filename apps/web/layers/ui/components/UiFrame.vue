<script setup lang="ts">
/**
 * The page frame: side panel (232 px), a 56 px top bar, the page, and an end panel (320 px). Every redrawn page is
 * built on it; pages that are not yet keep working without it.
 *
 *   <UiFrame :title="t('orders.all')" :side-label="t('orders.filters')" v-model:aside-open="panel">
 *     <template #side>
 *       <UiButton block to="/orders/new"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
 *       <UiSideGroup :title="t('orders.status')" :items="statuses" collapsible />
 *     </template>
 *     <template #topbar><span class="text-caption text-muted">{{ summary }}</span><UiButton class="ms-auto" size="sm">…</UiButton></template>
 *     …the page…
 *     <template v-if="order" #aside><UiEndPanel :title="…" @close="order = null">…</UiEndPanel></template>
 *   </UiFrame>
 *
 * - `title` is the page's one `h1`, at the start of the top bar. Without `title` and `#topbar` there is no top bar
 *   (a page that draws its own header): then the buttons that open the folded panels are yours to draw too, through
 *   the two models.
 * - `#side`: the page's primary button, then UiSideGroups. The layout's own head (the workspace switcher; HQ's name
 *   and search) sits above it. `side-label` names the panel, and is the text of the button that opens it when it
 *   is folded away.
 * - `#aside`: the end panel (use UiEndPanel inside). `aside-label` names it. `aside-held`: its form has unsaved changes, so Esc, the
 *   backdrop and the close button don't fold it away with what was typed; Esc and the backdrop emit `aside-dismiss`
 *   instead (UiEndPanel emits its own `close`), and the page asks first.
 * - Widths: from `desk` (1200 px) all columns show. Below it the side panel opens from a button at the start of the
 *   top bar, and the end panel from a button at its end: as drawers on a tablet (768 to 1199, the rail stays), as
 *   bottom sheets on a phone (the bottom tabs stay). On a phone the two buttons are icons only (their names stay for a
 *   screen reader), so the page's title keeps its room. `v-model:side-open` / `v-model:aside-open` open and close
 *   those; at `desk` they are ignored (the columns are always there). Open the aside yourself when a row is picked:
 *   setting `asideOpen` before the row's details have loaded is fine, the panel opens when `#aside` has something.
 * - The page scrolls inside the frame; the top bar and the panels stay put. `flush` removes the page's own scroller
 *   (a chat, a board that manages its own columns).
 */
const props = withDefaults(defineProps<{ title?: string; sideLabel?: string; asideLabel?: string; asideHeld?: boolean; flush?: boolean }>(), {
  title: undefined, sideLabel: undefined, asideLabel: undefined, asideHeld: false, flush: false,
})
const emit = defineEmits<{ 'aside-dismiss': [] }>()
const sideOpen = defineModel<boolean>('sideOpen', { default: false })
const asideOpen = defineModel<boolean>('asideOpen', { default: false })
const slots = useSlots()
const { t } = useI18n()
const host = inject(UI_FRAME_HOST, null)

const desk = useMediaQuery(FRAME_QUERY.desk)
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const layout = computed(() => frameLayout(desk.value, tablet.value))

// Tell the layout a frame is here, and whether it has a side panel (the layout then leaves the workspace and the
// phone top bar to the frame). Slots are not reactive: they are read again after each render.
let countedSide = false
function countSide() {
  const has = !!slots.side
  if (host && has !== countedSide) host.sides.value += has ? 1 : -1
  countedSide = has
}
onMounted(() => { if (host) host.frames.value++; countSide() })
onUpdated(countSide)
onBeforeUnmount(() => {
  if (!host) return
  host.frames.value--
  if (countedSide) host.sides.value--
})

// A folded panel closes when the window grows to where it is a column. It also starts closed when the window shrinks
// again: a page may have set `asideOpen` at `desk`, and a dialog must not jump up because a tablet was turned.
watch(desk, () => { sideOpen.value = false; asideOpen.value = false })
const route = useRoute() // the side panel holds links and filters: following a link closes it, a tick box (and the filters' own "Clear all") leaves it open for the next one
let ticking = false
const touched = (e: Event) => { ticking = !!(e.target as HTMLElement | null)?.closest?.('label, input, [data-clear-filters]') }
watch(() => [route.path, route.fullPath], ([path], [was]) => { if (!ticking || path !== was) sideOpen.value = false })

const side = useDialog(sideOpen)
const aside = useDialog(asideOpen, () => !props.asideHeld)
const dismissHeld = (outside = true) => { if (props.asideHeld && outside) emit('aside-dismiss') }
const sideDialog = side.dialog
const asideDialog = aside.dialog
const sideName = computed(() => props.sideLabel ?? t('ui.frame.side'))
const asideName = computed(() => props.asideLabel ?? t('ui.frame.aside'))
// UiEndPanel's close button also closes the folded end panel
provide(UI_FRAME_ASIDE, { folded: computed(() => layout.value.aside !== 'inline'), close: () => { if (!props.asideHeld) asideOpen.value = false } })
</script>

<template>
  <div class="flex min-h-0 min-w-0 flex-1" data-ui-frame>
    <!-- side panel, as a column. Nothing in it shrinks: when the filters are taller than the window it scrolls, and the primary button keeps its height -->
    <aside v-if="$slots.side && layout.side === 'inline'" :aria-label="sideName" class="relative flex w-side shrink-0 flex-col overflow-y-auto border-e border-line bg-surface-page px-2.5 py-3.5 [&>*]:shrink-0">
      <component :is="host.sideHead" v-if="host?.sideHead" class="mb-3" />
      <slot name="side" />
    </aside>

    <div class="flex min-w-0 flex-1 flex-col bg-surface">
      <header v-if="title || $slots.topbar" class="flex min-h-topbar shrink-0 flex-wrap items-center gap-x-2.5 gap-y-1.5 border-b border-line px-gutter py-2">
        <UiButton v-if="$slots.side && layout.side !== 'inline'" size="sm" variant="secondary" aria-haspopup="dialog" :aria-expanded="sideOpen" data-ui-frame-side class="max-md:px-2.5" @click="sideOpen = true">
          <UiIcon name="sidebar" :size="16" /><span class="max-w-32 truncate max-md:sr-only">{{ sideName }}</span>
        </UiButton>
        <h1 v-if="title" class="font-display text-h1 font-bold tracking-[-0.01em]">{{ title }}</h1>
        <slot name="topbar" />
        <UiButton v-if="$slots.aside && layout.aside !== 'inline'" size="sm" variant="secondary" :class="$slots.topbar ? '' : 'ms-auto'" aria-haspopup="dialog" :aria-expanded="asideOpen" data-ui-frame-aside @click="asideOpen = true">
          <UiIcon name="sidebarEnd" :size="16" /><span class="max-w-32 truncate max-md:sr-only">{{ asideName }}</span>
        </UiButton>
      </header>
      <!-- relative (every scroller here): absolutely positioned bits (sr-only text) scroll with the content, not the shell -->
      <div class="relative flex min-h-0 flex-1 flex-col" :class="flush ? '' : 'overflow-y-auto'"><slot /></div>
    </div>

    <!-- end panel, as a column -->
    <Transition name="ui-aside">
      <aside v-if="$slots.aside && layout.aside === 'inline'" :aria-label="asideName" class="relative w-aside shrink-0 overflow-y-auto border-s border-line bg-surface-page">
        <slot name="aside" />
      </aside>
    </Transition>

    <!-- folded: the side panel in a drawer at the start (tablet) or a bottom sheet (phone) -->
    <dialog
      v-if="$slots.side && layout.side !== 'inline'"
      ref="sideDialog"
      :aria-label="sideName"
      class="m-0 max-h-none max-w-none bg-transparent p-0 text-ink"
      :class="layout.side === 'drawer' ? 'ui-drawer-start me-auto h-dvh w-[min(20rem,85vw)]' : 'ui-sheet mt-auto w-full'"
      @close="side.onClose"
      @cancel="side.onCancel"
      @click="side.onBackdrop"
    >
      <div class="flex flex-col bg-surface-page shadow-3" :class="layout.side === 'drawer' ? 'h-full' : 'max-h-[85dvh] rounded-t-sheet pb-[env(safe-area-inset-bottom)]'">
        <span v-if="layout.side === 'sheet'" class="mx-auto mt-2 h-1 w-10 shrink-0 rounded-pill bg-line" aria-hidden="true" />
        <div class="flex shrink-0 items-center justify-between gap-3 px-4 pt-3 pb-1">
          <p class="text-title font-semibold">{{ sideName }}</p>
          <button type="button" class="relative -me-1.5 grid size-7 place-items-center rounded-control text-muted hit-44 hover:bg-surface-hover hover:text-ink" :aria-label="t('ui.close')" @click="sideOpen = false">
            <UiIcon name="x" :size="16" />
          </button>
        </div>
        <div v-if="sideOpen" class="relative min-h-0 flex-1 overflow-y-auto px-2.5 pt-1 pb-3.5" @click.capture="touched" @keydown.capture="touched">
          <component :is="host.sideHead" v-if="host?.sideHead" class="mb-3" />
          <slot name="side" />
        </div>
      </div>
    </dialog>

    <!-- folded: the end panel in a drawer at the end (tablet) or a bottom sheet (phone); UiEndPanel brings the header and the close button -->
    <dialog
      v-if="$slots.aside && layout.aside !== 'inline'"
      ref="asideDialog"
      :aria-label="asideName"
      class="m-0 max-h-none max-w-none bg-transparent p-0 text-ink"
      :class="layout.aside === 'drawer' ? 'ui-drawer-end ms-auto h-dvh w-[min(22.5rem,90vw)]' : 'ui-sheet mt-auto w-full'"
      @close="aside.onClose"
      @cancel="aside.onCancel($event); dismissHeld($event.target === asideDialog)"
      @click="aside.onBackdrop($event); dismissHeld($event.target === asideDialog)"
    >
      <div class="relative flex flex-col overflow-y-auto bg-surface-page shadow-3" :class="layout.aside === 'drawer' ? 'h-full' : 'max-h-[85dvh] rounded-t-sheet pb-[env(safe-area-inset-bottom)]'">
        <span v-if="layout.aside === 'sheet'" class="mx-auto mt-2 h-1 w-10 shrink-0 rounded-pill bg-line" aria-hidden="true" />
        <slot v-if="asideOpen" name="aside" />
      </div>
    </dialog>
  </div>
</template>
