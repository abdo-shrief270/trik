<script setup lang="ts">
/**
 * A list's search box that also knows its filters: a typed word that is a filter's value ("Bosta", "paid") is offered
 * as that filter under the box. Arrow down goes to the offers, Enter in the box still searches the words. Taking an
 * offer turns the filter on and takes its word out of the box.
 *
 *   <UiFilterSearch v-model="typed" :fields="fields" :chosen="chosen" :label="t('orders.search')" :debounce="350" @search="load" @press="press" />
 *
 * Everything else is UiSearchField's.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps<{ fields: FilterField[]; chosen: Chosen; label: string }>()
const emit = defineEmits<{ search: [value: string]; press: [field: string, value: string] }>()
const model = defineModel<string>({ default: '' })
const { t, locale } = useI18n()
const root = ref<HTMLElement | null>(null)
const box = ref<{ focus: () => void } | null>(null)
const inside = ref(false)
const shut = ref(false)
watch(model, () => (shut.value = false))
const offers = computed(() => (inside.value && !shut.value ? typedFilters(props.fields, props.chosen, model.value) : []))
const buttons = () => [...(root.value?.querySelectorAll<HTMLElement>('[data-offer]') ?? [])]
function onKey(e: KeyboardEvent) {
  if (!offers.value.length) return
  const list = buttons()
  const at = list.indexOf(document.activeElement as HTMLElement)
  if (e.key === 'Escape') {
    e.preventDefault()
    shut.value = true
    box.value?.focus()
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    list[Math.min(at + 1, list.length - 1)]?.focus()
  } else if (e.key === 'ArrowUp' && at >= 0) {
    e.preventDefault()
    if (at === 0) box.value?.focus()
    else list[at - 1]?.focus()
  }
}
function leave(e: FocusEvent) {
  if (!root.value?.contains(e.relatedTarget as Node | null)) inside.value = false
}
function take(offer: ReturnType<typeof typedFilters>[number]) {
  emit('press', offer.field.id, offer.option.value)
  model.value = offer.rest
  emit('search', offer.rest)
  box.value?.focus()
}
function search(value: string) {
  shut.value = true
  emit('search', value)
}
</script>

<template>
  <div ref="root" class="relative" :class="$attrs.class" @focusin="inside = true" @focusout="leave" @keydown="onKey">
    <UiSearchField ref="box" v-model="model" v-bind="{ ...$attrs, class: undefined }" :label="label" @search="emit('search', $event)" @keydown.enter="search(model)" />
    <!-- mousedown: Safari does not focus a pressed button, so the box would lose the focus and the offers go before the click -->
    <div v-if="offers.length" class="absolute inset-x-0 top-full z-menu mt-1 rounded-card border border-line bg-surface-raised p-1 shadow-2" role="group" :aria-label="t('ui.filters.typed')" data-offers @mousedown.prevent>
      <p class="px-2 py-1 text-xs font-semibold text-muted" aria-hidden="true">{{ t('ui.filters.typed') }}</p>
      <button v-for="(o, i) in offers" :key="filterId(o.field.id, o.option.value)" type="button" class="flex min-h-9 w-full items-center gap-2 rounded-control px-2 text-start hover:bg-surface-hover focus:bg-surface-hover max-md:min-h-11" data-offer @click="take(o)">
        <UiIcon name="filter" :size="14" class="text-muted" />
        <span class="min-w-0 flex-1 truncate">{{ o.field.title }}: <bdi class="font-semibold">{{ o.option.label }}</bdi></span>
        <span v-if="o.option.count !== null && o.option.count !== undefined" class="text-caption text-muted tabular-nums">{{ formatNumber(o.option.count, locale) }}</span>
        <UiKbd v-if="i === 0" class="max-md:hidden">↓</UiKbd>
      </button>
      <button type="button" class="mt-1 flex min-h-9 w-full items-center gap-2 border-t border-line-soft px-2 text-start hover:bg-surface-hover focus:bg-surface-hover max-md:min-h-11" data-offer @click="search(model); box?.focus()">
        <UiIcon name="search" :size="14" class="text-muted" />
        <span class="min-w-0 flex-1 truncate">{{ t('ui.filters.words', { q: model.trim() }) }}</span>
        <UiKbd class="max-md:hidden">Enter</UiKbd>
      </button>
    </div>
    <span class="sr-only" role="status">{{ offers.length ? t('ui.filters.offers', { n: formatNumber(offers.length, locale) }) : '' }}</span>
  </div>
</template>
