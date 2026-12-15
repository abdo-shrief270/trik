<script setup lang="ts">
/**
 * One column per day (the chart the confirmation report uses). The chart is a picture with one sentence for a
 * screen reader; the same days are in a table on the page. Hovering a column names its day and value.
 */
const props = defineProps<{ days: { date: string; value: number; display: string }[]; label: string }>()
const { locale } = useI18n()
const max = computed(() => Math.max(0, ...props.days.map((d) => d.value)))
const day = (d: string) => formatDate(`${d}T12:00:00`, locale.value, 'short')
</script>

<template>
  <div>
    <div class="flex h-40 items-end gap-px sm:gap-1" role="img" :aria-label="label">
      <div v-for="d in days" :key="d.date" class="flex h-full min-w-0 flex-1 flex-col justify-end" :title="`${day(d.date)} · ${d.display}`">
        <div class="rounded-t-sm" :class="d.value > 0 ? 'bg-indigo' : 'bg-line'" :style="{ height: d.value > 0 && max > 0 ? `${Math.max(2, (d.value / max) * 100)}%` : '2px' }" />
      </div>
    </div>
    <p v-if="days.length" class="mt-2 flex justify-between text-caption text-muted" aria-hidden="true"><bdi>{{ day(days[0]!.date) }}</bdi><bdi>{{ day(days[days.length - 1]!.date) }}</bdi></p>
  </div>
</template>
