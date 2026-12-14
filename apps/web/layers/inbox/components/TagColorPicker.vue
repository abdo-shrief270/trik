<script setup lang="ts">
import { TAG_COLORS, tagDot, type TagColor } from '../utils/tools'

/** The tag palette as a radio group: each colour has a name (read out, and shown as a title), never the swatch alone. */
const model = defineModel<TagColor>({ required: true })
const { t } = useI18n()
const refs = ref<HTMLButtonElement[]>([])
function onKey(e: KeyboardEvent, i: number) {
  const to = rovingIndex(e.key, i, TAG_COLORS.length, { rtl: getComputedStyle(e.currentTarget as HTMLElement).direction === 'rtl' })
  if (to < 0) return
  e.preventDefault()
  model.value = TAG_COLORS[to]!
  refs.value[to]?.focus()
}
</script>

<template>
  <div role="radiogroup" :aria-label="t('inbox.tags.color')" class="flex flex-wrap gap-1">
    <button
      v-for="(c, i) in TAG_COLORS"
      :key="c"
      ref="refs"
      type="button"
      role="radio"
      :aria-checked="model === c"
      :aria-label="t(`inbox.tags.colors.${c}`)"
      :title="t(`inbox.tags.colors.${c}`)"
      :tabindex="model === c ? 0 : -1"
      class="relative flex size-7 items-center justify-center rounded-chip border-2 hit-44"
      :class="model === c ? 'border-ink' : 'border-transparent'"
      @click="model = c"
      @keydown="onKey($event, i)"
    >
      <span class="size-4 rounded-chip" :class="tagDot(c)" aria-hidden="true" />
    </button>
  </div>
</template>
