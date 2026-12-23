<script setup lang="ts">
/**
 * One filter in a side panel as tick boxes with their counts (W3, W5, W9): several at once, or with `one` a single one
 * that is taken off by pressing it again. `dot`: a colour before the words, never instead of them.
 */
export interface CheckOption { value: string; label: string; count?: number | null; dot?: string }
const props = defineProps<{ title: string; options: CheckOption[]; one?: boolean; hint?: string; max?: number }>()
const model = defineModel<string[]>({ default: () => [] })
const { locale } = useI18n()
const id = useId()
const full = computed(() => !props.one && !!props.max && model.value.length >= props.max)
function press(value: string) {
  if (model.value.includes(value)) model.value = model.value.filter((x) => x !== value)
  else if (!full.value) model.value = props.one ? [value] : [...model.value, value]
}
</script>

<template>
  <section class="mt-3.5" role="group" :aria-labelledby="id">
    <h2 :id="id" class="px-2 pb-1 text-xs font-semibold text-muted">{{ title }}</h2>
    <ul class="flex flex-col gap-px">
      <li v-for="o in options" :key="o.value">
        <button type="button" role="checkbox" :aria-checked="model.includes(o.value)" :disabled="full && !model.includes(o.value)" class="relative flex min-h-[31px] w-full items-center gap-2 rounded-control px-2 py-1 text-start hover:bg-surface-hover disabled:opacity-55 max-md:min-h-11" :data-check="o.value" @click="press(o.value)">
          <span class="grid size-4 shrink-0 place-items-center rounded-chip border-[1.5px]" :class="model.includes(o.value) ? 'border-indigo bg-indigo text-white' : 'border-line-strong bg-surface'" aria-hidden="true"><UiIcon v-if="model.includes(o.value)" name="check" :size="12" :stroke="3" /></span>
          <span v-if="o.dot" class="size-2 shrink-0 rounded-pill" :class="o.dot" aria-hidden="true" />
          <span class="min-w-0 flex-1 truncate"><bdi>{{ o.label }}</bdi></span>
          <span v-if="o.count !== null && o.count !== undefined" class="text-caption text-muted tabular-nums">{{ formatNumber(o.count, locale) }}</span>
        </button>
      </li>
    </ul>
    <p v-if="hint" class="px-2 pt-1 text-caption text-muted">{{ hint }}</p>
  </section>
</template>
