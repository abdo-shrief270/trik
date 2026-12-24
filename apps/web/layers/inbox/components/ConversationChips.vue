<script setup lang="ts">
import type { InboxTag } from '../composables/useInboxTools'
import { chipsThatFit, type RowChip } from '../utils/chips'

/**
 * The one line of chips of a conversation row, most important first: only whole chips, then "+2" for the rest (their
 * words stay in the row's text for a screen reader). The line is measured once per change, after the row is drawn.
 * `line`: the list's width; a new one measures again.
 */
const props = defineProps<{ chips: RowChip[]; tags: InboxTag[]; line: number; number?: { color: string | null; test?: boolean; named: boolean } | null }>()
const { t } = useI18n()

const box = ref<HTMLElement | null>(null)
const fit = ref(props.chips.length)
const key = computed(() => props.chips.map((c) => `${c.id}:${c.label}`).join('|'))
function measure() {
  if (!box.value) return
  fit.value = chipsThatFit([...box.value.querySelectorAll<HTMLElement>('[data-chip]')].map((el) => el.offsetWidth), box.value.clientWidth)
}
onMounted(() => {
  measure()
  // the row was drawn before its font arrived: the words have another width now
  if (document.fonts?.status === 'loading') void document.fonts.ready.then(measure)
})
watch([key, () => props.line], measure, { flush: 'post' })
const hidden = computed(() => props.chips.slice(fit.value))
const tagOf = (id: string) => props.tags.find((x) => `tag:${x.id}` === id)
</script>

<template>
  <span ref="box" class="relative mt-1.5 flex h-5 min-w-0 items-center gap-1 overflow-hidden" data-chips>
    <!-- one that does not fit stays out of the line, still measured -->
    <span v-for="(c, i) in chips" :key="c.id" class="inline-flex shrink-0" :class="i >= fit ? 'invisible absolute' : i === 0 && fit === 1 ? 'max-w-[calc(100%-2.25rem)]' : ''" data-chip :aria-hidden="i >= fit || undefined">
      <UiChip v-if="c.kind === 'number' && number" tone="out" :title="t('inbox.number.on', { name: c.label })" data-number-marker>
        <span class="size-2 shrink-0 rounded-pill" :class="number.color ? '' : 'bg-muted'" :style="number.color ? { backgroundColor: number.color } : undefined" aria-hidden="true" /><span class="sr-only">{{ t('inbox.number.label') }}:</span><span class="max-w-24 truncate" :dir="number.named ? 'auto' : 'ltr'">{{ c.label }}</span><span v-if="number.test">· {{ t('whatsapp.list.test') }}</span>
      </UiChip>
      <InboxTagChip v-else-if="c.kind === 'tag' && tagOf(c.id)" :tag="tagOf(c.id)!" class="!max-w-28 !py-0 leading-[18px]" />
      <UiChip v-else-if="c.kind === 'order'" tone="out" dir="ltr" data-order-chip>{{ c.label }}</UiChip>
      <UiChip v-else :tone="c.tone" :icon="c.icon" class="min-w-0" :data-due="c.kind === 'due' ? c.id : undefined"><span class="max-w-40 truncate" dir="auto">{{ c.label }}</span></UiChip>
    </span>
    <span v-if="hidden.length" class="shrink-0 text-caption text-muted tabular-nums" :title="hidden.map((c) => c.label).join(' · ')"><span aria-hidden="true" dir="ltr">+{{ hidden.length }}</span><span class="sr-only">{{ hidden.map((c) => c.label).join(' · ') }}</span></span>
  </span>
</template>
