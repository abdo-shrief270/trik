<script setup lang="ts">
/**
 * "Label: value" lines divided by hairlines (a side card, the details of a row). A fact without a value is left out.
 *
 *   <SettingsFacts :facts="[{ label: t('…'), value: '7' }, { label: t('…'), value: store.domain, ltr: true }]" />
 */
export interface SettingsFact { label: string; value: string | null | undefined; ltr?: boolean; tone?: 'ok' | 'warn' | 'bad' }
const props = defineProps<{ facts: SettingsFact[] }>()
const shown = computed(() => props.facts.filter((f) => f.value !== null && f.value !== undefined && f.value !== ''))
const TONE = { ok: 'text-success', warn: 'text-warning', bad: 'text-danger' }
</script>

<template>
  <dl class="divide-y divide-line-soft text-caption">
    <div v-for="f in shown" :key="f.label" class="flex items-baseline justify-between gap-4 py-1.5 first:pt-0 last:pb-0">
      <dt class="shrink-0 text-muted">{{ f.label }}</dt>
      <dd class="min-w-0 text-end font-medium break-words" :class="f.tone ? TONE[f.tone] : ''"><bdi :dir="f.ltr ? 'ltr' : undefined">{{ f.value }}</bdi></dd>
    </div>
  </dl>
</template>
