<script setup lang="ts">
import type { SelectOption } from '../utils/select'

/**
 * Pick several of many, with search: a filter by city, tag or agent (M4). Closed, the field shows the first two
 * choices and "+1"; open, a search box, the matches with their counts, then what is selected, and "Clear" / "Done".
 *
 *   <UiMultiSelect v-model="cities" :label="t('orders.city')" :options="cityOptions" :placeholder="t('orders.anyCity')" />
 *
 * - The model is the list of chosen `value`s. Choices apply as they are ticked (a filter updates live); "Done"
 *   just closes.
 * - `options`: `{ value, label, count?, disabled? }`. Search ignores case, Arabic letter variants and diacritics.
 *   For a list too long to load, set `remote` and answer `@search` by replacing `options` (`loading` shows it). A
 *   chosen value whose option is not in the current answer keeps the label it was seen with; for values chosen
 *   before the page opened, put their options in the first `options`.
 * - It opens on a click, on typing or on ↓ (not on focus alone), and closes when focus leaves it.
 * - Keyboard: type to search, ↑ ↓ move, Space or Enter ticks, Backspace in an empty box removes the last choice,
 *   Esc closes and returns focus. It is a combobox with a multi-select listbox for screen readers.
 * - `hide-label` when a heading beside it already names it. `error` and `hint` as on every field.
 */
const props = withDefaults(defineProps<{
  label: string
  options: SelectOption[]
  placeholder?: string
  hint?: string
  error?: string
  hideLabel?: boolean
  disabled?: boolean
  remote?: boolean
  loading?: boolean
  /** How many chosen labels the closed field shows before "+N". */
  maxShown?: number
}>(), { placeholder: undefined, hint: undefined, error: undefined, hideLabel: false, disabled: false, remote: false, loading: false, maxShown: 2 })
const emit = defineEmits<{ search: [query: string] }>()
const model = defineModel<string[]>({ default: () => [] })
const { t, locale } = useI18n()
const listId = useId()

const open = ref(false)
const query = ref('')
const active = ref(0)
const root = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)

const chosen = computed(() => new Set(model.value))
// every option seen so far, so a choice keeps its label when a remote search replaces the options
const known = shallowRef(new Map<string, SelectOption>())
watch(() => props.options, (options) => {
  const next = new Map(props.remote ? known.value : [])
  for (const o of options) next.set(o.value, o)
  known.value = next
}, { immediate: true })
const labelOf = (value: string) => known.value.get(value)?.label ?? value
const matches = computed(() => (props.remote ? props.options : filterOptions(props.options, query.value)))
// with a query: the matches, then what is selected; without: everything, selected or not, in its own order
const rows = computed(() => {
  if (!query.value) return matches.value
  const hit = new Set(matches.value.map((o) => o.value))
  return [...matches.value, ...[...known.value.values()].filter((o) => chosen.value.has(o.value) && !hit.has(o.value))]
})
const firstSelectedRow = computed(() => (query.value ? matches.value.length : -1))
const summary = computed(() => selectedSummary([...known.value.values()], model.value, props.maxShown))
const optionId = (i: number) => `${listId}-o${i}`

function toggle(option: SelectOption) {
  if (option.disabled) return
  model.value = toggleOne(model.value, option.value)
}
function show() {
  if (props.disabled || open.value) return
  open.value = true
  active.value = 0
  nextTick(() => input.value?.focus())
}
function close(refocus = true) {
  if (!open.value) return
  open.value = false
  query.value = ''
  if (refocus) nextTick(() => input.value?.focus())
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') { if (open.value) { e.preventDefault(); e.stopPropagation(); close() } return }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    if (!open.value) return show()
    const n = rows.value.length
    if (n) active.value = (active.value + (e.key === 'ArrowDown' ? 1 : -1) + n) % n
    nextTick(() => document.getElementById(optionId(active.value))?.scrollIntoView({ block: 'nearest' }))
    return
  }
  if ((e.key === 'Enter' || (e.key === ' ' && !query.value)) && open.value) {
    const option = rows.value[active.value]
    if (option) { e.preventDefault(); toggle(option) }
    return
  }
  if (e.key === 'Backspace' && !query.value && model.value.length) model.value = model.value.slice(0, -1)
}
watch(query, (q) => {
  if (q) show()
  active.value = 0
  if (props.remote) emit('search', q)
})
// Tab (or a click on another control) moves on: do not leave the list open behind it
function onFocusOut(e: FocusEvent) {
  const to = e.relatedTarget as Node | null
  if (open.value && to && !root.value?.contains(to)) close(false)
}
function onDocPointer(e: Event) {
  if (open.value && root.value && !root.value.contains(e.target as Node)) close(false)
}
onMounted(() => document.addEventListener('pointerdown', onDocPointer))
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocPointer))
</script>

<template>
  <UiField :label="label" :hint="hint" :error="error" :hide-label="hideLabel">
    <template #default="{ id, describedBy: ids, invalid }">
      <div ref="root" class="relative" :class="open ? 'z-menu' : ''" @focusout="onFocusOut">
        <div
          class="flex min-h-9 flex-wrap items-center gap-1 rounded-control border bg-surface px-1.5 py-1 transition-[border-color,box-shadow] duration-fast focus-within:border-indigo focus-within:shadow-focus max-md:min-h-11"
          :class="[error ? 'border-danger' : 'border-line-strong', disabled ? 'cursor-not-allowed bg-surface-sunken' : 'cursor-text']"
          @click="show"
        >
          <template v-if="open">
            <span v-for="v in model" :key="v" class="inline-flex items-center gap-1 rounded-chip bg-indigo-soft ps-1.5 pe-0.5 text-xs leading-5 font-medium text-indigo-strong">
              {{ labelOf(v) }}
              <button type="button" class="relative grid size-4 place-items-center rounded-chip hit-44 hover:bg-indigo/15" :aria-label="t('ui.filters.remove', { label: labelOf(v) })" @click.stop="model = toggleOne(model, v)"><UiIcon name="x" :size="10" /></button>
            </span>
          </template>
          <template v-else>
            <span v-for="l in summary.labels" :key="l" class="rounded-chip bg-indigo-soft px-1.5 text-xs leading-5 font-medium text-indigo-strong">{{ l }}</span>
            <span v-if="summary.more" class="text-caption text-muted tabular-nums" dir="ltr">+{{ formatNumber(summary.more, locale) }}</span>
          </template>
          <input
            :id="id"
            ref="input"
            v-model="query"
            type="text"
            role="combobox"
            autocomplete="off"
            aria-autocomplete="list"
            aria-haspopup="listbox"
            :aria-expanded="open"
            :aria-controls="listId"
            :aria-activedescendant="open && rows.length ? optionId(active) : undefined"
            :aria-invalid="invalid"
            :aria-describedby="ids"
            :disabled="disabled"
            :placeholder="model.length ? undefined : placeholder"
            class="relative h-6 min-w-16 flex-1 bg-transparent px-1 text-body outline-none placeholder:text-muted disabled:cursor-not-allowed max-md:text-base"
            @keydown="onKey"
          >
          <UiIcon name="chevronDown" :size="14" class="me-1 shrink-0 text-muted" />
        </div>

        <div v-show="open" class="absolute inset-x-0 top-full z-menu mt-1 overflow-hidden rounded-card border border-line bg-surface-raised text-ink shadow-2">
          <p v-if="query" class="px-3 pt-2 pb-1 text-caption text-muted">{{ loading ? t('ui.loading') : t('ui.multiSelect.matches', { n: formatNumber(matches.length, locale), total: formatNumber(options.length, locale), query }) }}</p>
          <ul :id="listId" role="listbox" aria-multiselectable="true" :aria-label="label" class="max-h-64 overflow-y-auto p-1.5">
            <template v-for="(o, i) in rows" :key="o.value">
              <li v-if="i === firstSelectedRow && i < rows.length" role="presentation" class="mx-1 mt-1.5 border-t border-line px-1 pt-2 pb-1 text-caption text-muted">{{ t('ui.multiSelect.selected') }}</li>
              <li
                :id="optionId(i)"
                role="option"
                :aria-selected="chosen.has(o.value)"
                :aria-disabled="o.disabled || undefined"
                class="flex min-h-8 cursor-pointer items-center gap-2.5 rounded-control px-2 py-1.5 max-md:min-h-11"
                :class="[i === active ? 'bg-surface-hover' : '', o.disabled ? 'cursor-not-allowed opacity-55' : '']"
                @pointermove="active = i"
                @mousedown.prevent
                @click="toggle(o)"
              >
                <span class="grid size-4 shrink-0 place-items-center rounded-chip border-[1.5px]" :class="chosen.has(o.value) ? 'border-indigo bg-indigo text-white' : 'border-line-strong bg-surface'" aria-hidden="true"><UiIcon v-if="chosen.has(o.value)" name="check" :size="12" :stroke="3" /></span>
                <span class="min-w-0 flex-1 truncate"><template v-for="(part, p) in highlightParts(o.label, query)" :key="p"><strong v-if="p === 1 && part" class="font-semibold">{{ part }}</strong><template v-else>{{ part }}</template></template></span>
                <span v-if="o.count !== null && o.count !== undefined" class="text-caption text-muted tabular-nums">{{ formatNumber(o.count, locale) }}</span>
              </li>
            </template>
            <li v-if="!rows.length" role="presentation" class="px-2 py-3 text-caption text-muted">{{ loading ? t('ui.loading') : t('ui.multiSelect.none') }}</li>
          </ul>
          <div class="flex items-center justify-between gap-2 border-t border-line px-3 py-2">
            <p class="text-caption text-muted tabular-nums">{{ t('ui.multiSelect.count', { n: formatNumber(model.length, locale) }, model.length) }}</p>
            <div class="flex items-center gap-3">
              <button v-if="model.length" type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" @click="model = []">{{ t('ui.multiSelect.clear') }}</button>
              <UiButton size="sm" @click="close()">{{ t('ui.done') }}</UiButton>
            </div>
          </div>
        </div>
      </div>
    </template>
  </UiField>
</template>
