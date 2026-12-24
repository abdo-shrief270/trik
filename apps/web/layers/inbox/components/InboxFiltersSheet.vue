<script setup lang="ts">
import type { InboxTag, InboxView } from '../composables/useInboxTools'
import type { Team } from '~/composables/useTeams'
import type { components } from '~/types/api'
import { narrowingCount, type InboxChannel, type InboxViewState } from '../utils/tools'

/**
 * "Filters and views": from 768 px a card that opens under the list's filter button (W18), on a phone a bottom
 * sheet (X2). The card is not modal: the list behind it updates as filters change. Esc, a click outside or
 * "Show conversations" closes it, and focus goes back to the button that opened it.
 */
const props = defineProps<{
  state: InboxViewState
  tags: InboxTag[]
  teams?: Team[]
  numbers?: components['schemas']['WhatsAppNumber'][]
  channels?: InboxChannel[]
  people?: { id: string; name: string }[]
  /** The order filters this person may use, with their counts (empty: they can't see orders). */
  orders?: { id: string; label: string; count?: number }[]
  views: InboxView[]
  activeView: string | null
  saveView: (name: string) => Promise<string | null>
  renameView: (id: string, name: string) => Promise<string | null>
  wide?: boolean
  /** A phone: the bottom sheet. */
  sheet?: boolean
}>()
const emit = defineEmits<{ change: [Partial<InboxViewState>]; apply: [InboxView]; remove: [InboxView]; clear: [] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const count = computed(() => narrowingCount(props.state))

const card = ref<HTMLElement | null>(null)
/** The height left under the filter button: it differs with the notices above and with how the chips wrap. */
const room = ref('min(44rem, calc(100dvh - 14rem))')
let opener: HTMLElement | null = null
function outside(e: PointerEvent) {
  const target = e.target as Node | null
  // the kit's menus and dialogs opened from inside the card (a confirm) are not "outside"
  if (!card.value || !target || card.value.contains(target) || (target as HTMLElement).closest?.('dialog,[role="menu"],[data-inbox-filters]')) return
  open.value = false
}
watch(open, async (v) => {
  if (props.sheet) return
  if (v) {
    opener = document.activeElement as HTMLElement | null
    document.addEventListener('pointerdown', outside, true)
    await nextTick()
    if (card.value) room.value = `min(44rem, calc(100dvh - ${Math.ceil(card.value.getBoundingClientRect().top + 8)}px))`
    card.value?.focus({ preventScroll: true }) // on a small laptop the page behind it scrolled its own top bar away
  } else {
    document.removeEventListener('pointerdown', outside, true)
    opener?.focus?.()
    opener = null
  }
})
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside, true))
function apply(v: InboxView) {
  emit('apply', v)
  open.value = false
}
</script>

<template>
  <UiSheet v-if="sheet" v-model="open" :title="t('inbox.views.sheetTitle')">
    <InboxFiltersBody v-bind="props" @change="emit('change', $event)" @apply="apply" @remove="emit('remove', $event)" />
    <template #footer>
      <UiButton variant="ghost" :disabled="!count" data-clear-filters @click="emit('clear')">{{ count ? t('inbox.narrow.clearN', { n: formatNumber(count, locale) }) : t('ui.filters.clear') }}</UiButton>
      <UiButton @click="open = false">{{ t('inbox.views.done') }}</UiButton>
    </template>
  </UiSheet>
  <div
    v-else-if="open"
    ref="card"
    role="dialog"
    tabindex="-1"
    :aria-label="t('inbox.views.sheetTitle')"
    class="absolute inset-x-2.5 top-full z-menu mt-1 flex flex-col rounded-card border border-line bg-surface-raised shadow-3 outline-none"
    :style="{ maxHeight: room }"
    data-filters-card
    @keydown.esc.stop="open = false"
  >
    <header class="flex shrink-0 items-center justify-between gap-2 px-3.5 pt-3 pb-1">
      <h2 class="text-title font-semibold">{{ t('inbox.views.sheetTitle') }}</h2>
      <UiButton icon="x" variant="ghost" size="sm" :label="t('ui.close')" @click="open = false" />
    </header>
    <div class="relative min-h-0 flex-1 overflow-y-auto px-3.5 py-2">
      <InboxFiltersBody v-bind="props" @change="emit('change', $event)" @apply="apply" @remove="emit('remove', $event)" />
    </div>
    <footer class="flex shrink-0 items-center justify-between gap-2 border-t border-line px-3.5 py-2.5">
      <UiButton variant="ghost" size="sm" :disabled="!count" data-clear-filters @click="emit('clear')">{{ count ? t('inbox.narrow.clearN', { n: formatNumber(count, locale) }) : t('ui.filters.clear') }}</UiButton>
      <UiButton variant="secondary" size="sm" @click="open = false">{{ t('inbox.views.done') }}</UiButton>
    </footer>
  </div>
</template>
