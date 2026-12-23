<script setup lang="ts">
/** Label and value lines (a campaign's timeline, its results, the review): a hairline between them, the value at the end. */
export interface Fact { key: string; label: string; value: string; note?: string; tone?: 'default' | 'success' | 'warning' | 'danger'; ltr?: boolean }
defineProps<{ rows: Fact[] }>()
const TONE = { default: 'text-ink', success: 'text-success', warning: 'text-warning', danger: 'text-danger' }
</script>

<template>
  <dl>
    <div v-for="r in rows" :key="r.key" class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2 last:border-b-0">
      <dt class="text-muted">{{ r.label }}</dt>
      <dd class="min-w-0 text-end font-semibold break-words" :class="TONE[r.tone ?? 'default']">
        <bdi :dir="r.ltr ? 'ltr' : undefined">{{ r.value }}</bdi><span v-if="r.note" class="ms-1.5 text-caption font-normal text-muted">{{ r.note }}</span>
      </dd>
    </div>
  </dl>
</template>
