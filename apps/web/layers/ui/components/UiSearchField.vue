<script setup lang="ts">
/**
 * A search box: icon, clear button, Enter to search. The label is required and visually hidden by default
 * (the placeholder is not a label).
 *
 *   <UiSearchField v-model="q" :label="t('orders.search')" :placeholder="t('orders.searchHint')" :debounce="300" @search="load" />
 *
 * `search` fires on Enter, on clear, and (with `debounce` in ms) after typing pauses. `hint` is a line under the
 * box (what it searches, a minimum length), read with the field.
 */
const props = withDefaults(defineProps<{ label: string; placeholder?: string; debounce?: number; showLabel?: boolean; disabled?: boolean; hint?: string }>(), {
  placeholder: undefined,
  hint: undefined,
  debounce: 0,
  showLabel: false,
  disabled: false,
})
const emit = defineEmits<{ search: [value: string] }>()
const model = defineModel<string>({ default: '' })
const { t } = useI18n()
const input = ref<HTMLInputElement | null>(null)
let timer: ReturnType<typeof setTimeout> | undefined

function fire() {
  clearTimeout(timer)
  emit('search', model.value)
}
watch(model, () => {
  if (props.debounce <= 0) return
  clearTimeout(timer)
  timer = setTimeout(fire, props.debounce)
})
onBeforeUnmount(() => clearTimeout(timer))

function clear() {
  model.value = ''
  nextTick(fire)
  input.value?.focus()
}
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <UiField v-slot="{ id, describedBy: ids }" :label="label" :hint="hint" :hide-label="!showLabel">
    <div class="relative" role="search">
      <UiIcon name="search" :size="16" class="pointer-events-none absolute start-2.5 top-1/2 -translate-y-1/2 text-muted" />
      <input
        :id="id"
        ref="input"
        v-model="model"
        type="search"
        enterkeyhint="search"
        autocomplete="off"
        :placeholder="placeholder"
        :disabled="disabled"
        :aria-describedby="ids"
        class="h-9 w-full min-w-0 rounded-control border border-line-strong bg-surface ps-8.5 pe-9 text-body transition-[border-color,box-shadow] duration-fast outline-none placeholder:text-muted focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-surface-sunken max-md:h-11 max-md:pe-11 max-md:text-base [&::-webkit-search-cancel-button]:appearance-none"
        @keydown.enter.prevent="fire"
      >
      <button
        v-if="model"
        type="button"
        class="absolute inset-y-0 end-0 grid w-9 place-items-center rounded-control text-muted hover:text-ink max-md:w-11"
        :aria-label="t('ui.search.clear')"
        @click="clear"
      >
        <UiIcon name="x" :size="14" />
      </button>
    </div>
  </UiField>
</template>
