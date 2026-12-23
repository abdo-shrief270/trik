<script setup lang="ts">
/**
 * A number that counts up once, on its first load, and never on a poll: later values are shown at once (M7).
 * Western digits in both languages. `null` prints a dash. Not a live region.
 *
 *   <UiNumber :value="stats?.waiting ?? null" />
 */
const props = withDefaults(defineProps<{ value: number | null; still?: boolean }>(), { still: false })
const { locale } = useI18n()
const counted = useCountUp(() => (props.still ? null : props.value))
const shown = computed(() => {
  const n = props.still ? props.value : counted.value ?? null
  return n === null ? '—' : formatNumber(n, locale.value)
})
</script>

<template>
  <bdi class="tabular-nums">{{ shown }}</bdi>
</template>
