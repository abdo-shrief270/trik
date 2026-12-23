<script setup lang="ts">
/**
 * One filter in a side panel, drawn as tick boxes: pick one, press it again to take it off (the API takes one value
 * per filter). `dot`: a colour before the words, never instead of them.
 */
const props = defineProps<{ title: string; hint?: string; options: { value: string; label: string; dot?: string }[] }>()
const model = defineModel<string | null>({ default: null })
const id = useId()
const press = (value: string) => (model.value = model.value === value ? null : value)
</script>

<template>
  <section class="mt-3.5" role="group" :aria-labelledby="id">
    <h2 :id="id" class="px-2 pb-1 text-xs font-semibold text-muted">{{ props.title }}</h2>
    <ul class="flex flex-col gap-px">
      <li v-for="o in options" :key="o.value">
        <button type="button" role="checkbox" :aria-checked="model === o.value" class="relative flex min-h-[31px] w-full items-center gap-2 rounded-control px-2 py-1 text-start hover:bg-surface-hover max-md:min-h-11" @click="press(o.value)">
          <span class="grid size-4 shrink-0 place-items-center rounded-chip border-[1.5px]" :class="model === o.value ? 'border-indigo bg-indigo text-white' : 'border-line-strong bg-surface'" aria-hidden="true"><UiIcon v-if="model === o.value" name="check" :size="12" :stroke="3" /></span>
          <span v-if="o.dot" class="size-2 shrink-0 rounded-pill" :class="o.dot" aria-hidden="true" />
          <span class="min-w-0 flex-1 truncate"><bdi>{{ o.label }}</bdi></span>
        </button>
      </li>
    </ul>
    <p v-if="hint" class="px-2 pt-1 text-caption text-muted">{{ hint }}</p>
  </section>
</template>
