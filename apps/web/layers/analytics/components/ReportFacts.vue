<script lang="ts">
export interface ReportFact { id: string; label: string; value: string; note?: string; tone?: 'default' | 'danger' | 'warning' | 'success' }
</script>

<script setup lang="ts">
/** A short list of names and values with a line between them (the budget, "where to look", a campaign's results). */
defineProps<{ items: ReportFact[] }>()
const TONE = { default: '', danger: 'text-danger', warning: 'text-warning', success: 'text-success' } as const
</script>

<template>
  <dl class="divide-y divide-line-soft">
    <div v-for="i in items" :key="i.id" class="flex items-baseline justify-between gap-3 py-2 first:pt-0 last:pb-0">
      <dt class="min-w-0 text-muted">{{ i.label }}</dt>
      <dd class="shrink-0 text-end font-semibold tabular-nums" :class="TONE[i.tone ?? 'default']"><bdi>{{ i.value }}</bdi><span v-if="i.note" class="text-caption font-normal text-muted"> · <bdi>{{ i.note }}</bdi></span></dd>
    </div>
  </dl>
</template>
