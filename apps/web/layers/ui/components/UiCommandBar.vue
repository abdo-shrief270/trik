<script setup lang="ts">
import type { CommandItem, CommandSearch } from '../utils/command'

/**
 * The command bar (M5): one box that jumps to a page, finds a customer, an order or a conversation, and runs an
 * action. Opened with Ctrl+K / Cmd+K from any page and any focus, or from the search icon in the rail.
 *
 *   <UiCommandBar v-model="open" :items="commands" :recent="recent" :search="search" :context="contextTitle" />
 *
 * - `items`: the pages and actions this person may use (build the list from permissions and features: what the
 *   role cannot do is not listed). `recent`: what to show under "Recent" while the box is empty.
 * - `search` (optional, typed `CommandSearch`): called 200 ms after typing stops, with the parsed query and an
 *   AbortSignal; return `result` items. Until a server search is wired in, the bar offers pages and actions only.
 * - Prefixes: `>` actions, `#` orders, `@` people. Results come grouped, at most 3 per group, best match first and
 *   already selected: Enter is always enough.
 * - Keyboard: ↑ ↓ move, Enter opens or runs, Ctrl / Cmd + Enter opens a link in a new tab, Backspace in an empty
 *   prefixed box goes back to search, Esc closes and puts focus back. It is a combobox with a listbox.
 * - A dangerous action (`danger`) never runs on Enter alone: its `run` must open the confirm dialog (useConfirm).
 * - Nothing typed is stored.
 */
const props = withDefaults(defineProps<{ items: CommandItem[]; recent?: CommandItem[]; search?: CommandSearch; placeholder?: string }>(), {
  recent: () => [], search: undefined, placeholder: undefined,
})
const emit = defineEmits<{ ran: [item: CommandItem] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const { dialog, onClose, onCancel, onBackdrop } = useDialog(open)
const router = useRouter()
const listId = useId()
const input = ref<HTMLInputElement | null>(null)

const text = ref('')
const query = computed(() => parseCommandQuery(text.value))
const found = ref<CommandItem[]>([])
const searching = ref(false)
const failed = ref(false)
let abort: AbortController | undefined
let timer: ReturnType<typeof setTimeout> | undefined

const groups = computed(() => {
  if (!text.value.trim() && props.recent.length) return [{ title: t('ui.command.recent'), items: props.recent.slice(0, 3) }, ...commandGroups(props.items, query.value)]
  return commandGroups(props.items, query.value, found.value)
})
const flat = computed(() => groups.value.flatMap((g) => g.items))
const active = ref(0)
let moved = false // the person chose a row (arrows, pointer): results that arrive later must not put another one under Enter
const optionId = (i: number) => `${listId}-o${i}`
const indexOf = (item: CommandItem) => flat.value.indexOf(item)

watch(text, () => {
  active.value = 0
  moved = false
  clearTimeout(timer)
  abort?.abort()
  found.value = []
  failed.value = false
  const q = query.value
  if (!props.search || !q.text || q.mode === 'actions') { searching.value = false; return }
  searching.value = true
  timer = setTimeout(async () => {
    abort = new AbortController()
    const mine = abort
    try {
      const items = await props.search!(q, mine.signal)
      if (mine.signal.aborted) return
      const chosen = moved ? flat.value[active.value] : undefined
      found.value = items
      const at = chosen ? flat.value.findIndex((i) => i.id === chosen.id) : 0
      active.value = Math.max(0, at)
    } catch {
      if (!mine.signal.aborted) failed.value = true
    } finally {
      if (!mine.signal.aborted) searching.value = false
    }
  }, 200)
})
watch(open, async (on) => {
  if (on) {
    text.value = ''
    active.value = 0
    moved = false
    await nextTick()
    input.value?.focus()
  } else {
    clearTimeout(timer)
    abort?.abort()
  }
})
onBeforeUnmount(() => { clearTimeout(timer); abort?.abort() })

async function run(item: CommandItem, newTab = false) {
  if (newTab && item.to && !item.run) {
    const href = router.resolve(item.to).href
    window.open(href, '_blank', 'noopener')
    return
  }
  open.value = false
  emit('ran', item)
  await item.run?.()
  if (item.to) await navigateTo(item.to)
}
function onKey(e: KeyboardEvent) {
  const n = flat.value.length
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    moved = true
    if (n) active.value = (active.value + (e.key === 'ArrowDown' ? 1 : -1) + n) % n
    nextTick(() => document.getElementById(optionId(active.value))?.scrollIntoView({ block: 'nearest' }))
  } else if (e.key === 'Enter' && !e.isComposing) {
    e.preventDefault()
    const item = flat.value[active.value]
    if (item) void run(item, e.ctrlKey || e.metaKey)
  } else if (e.key === 'Backspace' && query.value.mode !== 'all' && !query.value.text) {
    e.preventDefault()
    text.value = ''
  }
}
function point(item: CommandItem) {
  active.value = indexOf(item)
  moved = true
}
const modeLabel = computed(() => (query.value.mode === 'all' ? null : t(`ui.command.mode.${query.value.mode}`)))
</script>

<template>
  <dialog
    ref="dialog"
    :aria-label="t('ui.command.label')"
    class="ui-dialog m-0 mx-auto mt-[9dvh] max-h-none w-[calc(100%-1.5rem)] max-w-[642px] bg-transparent p-0 text-ink max-md:mt-3"
    @close="onClose"
    @cancel="onCancel"
    @click="onBackdrop"
  >
    <!-- drawn while open only: a closed bar costs nothing when the lists behind it change -->
    <div v-if="open" class="flex max-h-[76dvh] flex-col overflow-hidden rounded-card border border-line bg-surface-raised shadow-3">
      <div class="flex shrink-0 items-center gap-2.5 border-b border-line px-4">
        <UiIcon name="search" :size="18" class="text-muted" />
        <UiChip v-if="modeLabel" tone="info">{{ modeLabel }}</UiChip>
        <input
          ref="input"
          v-model="text"
          type="text"
          role="combobox"
          autocomplete="off"
          spellcheck="false"
          enterkeyhint="go"
          aria-autocomplete="list"
          aria-expanded="true"
          :aria-controls="listId"
          :aria-activedescendant="flat.length ? optionId(active) : undefined"
          :aria-label="t('ui.command.label')"
          :placeholder="placeholder ?? t('ui.command.placeholder')"
          class="h-12 min-w-0 flex-1 bg-transparent text-body-lg outline-none placeholder:text-muted"
          @keydown="onKey"
        >
        <UiSpinner v-if="searching" :size="16" class="text-muted" />
        <button type="button" class="relative hit-44" :aria-label="t('ui.close')" @click="open = false"><UiKbd>Esc</UiKbd></button>
      </div>

      <div :id="listId" role="listbox" :aria-label="t('ui.command.results')" class="min-h-0 flex-1 overflow-y-auto p-1.5">
        <div v-for="g in groups" :key="g.title" role="group" :aria-label="g.title">
          <p class="px-2.5 pt-2.5 pb-1 text-caption font-medium text-muted" aria-hidden="true">{{ g.title }}</p>
          <div
            v-for="item in g.items"
            :id="optionId(indexOf(item))"
            :key="item.id"
            role="option"
            :aria-selected="indexOf(item) === active"
            class="flex min-h-9 cursor-pointer items-center gap-3 rounded-control px-2.5 py-1.5 max-md:min-h-11"
            :class="indexOf(item) === active ? 'bg-surface-selected' : ''"
            @pointermove="point(item)"
            @click="run(item, $event.ctrlKey || $event.metaKey)"
          >
            <slot name="icon" :item="item"><UiIcon :name="item.icon ?? (item.kind === 'action' ? 'bolt' : 'arrowEnd')" :size="16" class="text-muted" /></slot>
            <span class="min-w-0 flex-1 truncate">
              <span :class="indexOf(item) === active ? 'font-medium text-indigo-strong' : 'font-medium'"><template v-for="(part, p) in highlightParts(item.label, query.text)" :key="p"><mark v-if="p === 1 && part" class="rounded-chip bg-warning-bg px-px text-inherit">{{ part }}</mark><template v-else>{{ part }}</template></template></span>
              <span v-if="item.hint" class="text-caption text-muted"> · {{ item.hint }}</span>
            </span>
            <UiChip v-if="item.chip" :tone="item.chip.tone">{{ item.chip.label }}</UiChip>
            <span v-if="item.keys && indexOf(item) !== active" class="flex gap-1"><UiKbd v-for="k in item.keys" :key="k">{{ k }}</UiKbd></span>
            <UiKbd v-if="indexOf(item) === active"><UiIcon name="enter" :size="10" /></UiKbd>
          </div>
        </div>
        <p v-if="!flat.length && !searching" class="px-2.5 py-6 text-center text-muted" role="status">{{ failed ? t('ui.command.failed') : text.trim() ? t('ui.command.none', { query: query.text || text.trim() }) : t('ui.command.empty') }}</p>
      </div>

      <div class="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1 border-t border-line bg-surface-page px-3.5 py-2 text-caption text-muted max-md:hidden" aria-hidden="true">
        <span class="inline-flex items-center gap-1"><UiKbd>↑</UiKbd><UiKbd>↓</UiKbd>{{ t('ui.command.move') }}</span>
        <span class="inline-flex items-center gap-1"><UiKbd><UiIcon name="enter" :size="10" /></UiKbd>{{ query.mode === 'actions' ? t('ui.command.run') : t('ui.command.open') }}</span>
        <span v-if="query.mode === 'all'" class="inline-flex items-center gap-1"><UiKbd>Ctrl</UiKbd><UiKbd><UiIcon name="enter" :size="10" /></UiKbd>{{ t('ui.command.newTab') }}</span>
        <span class="ms-auto inline-flex items-center gap-1"><UiKbd>&gt;</UiKbd>{{ t('ui.command.actions') }}<template v-if="search"> · <UiKbd>#</UiKbd>{{ t('ui.command.orders') }} · <UiKbd>@</UiKbd>{{ t('ui.command.people') }}</template></span>
      </div>
    </div>
  </dialog>
</template>
