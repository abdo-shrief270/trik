<script setup lang="ts">
import { riskLevel } from '../../inbox/utils/inbox'

/** Refusal risk in a row: the score, a short bar and (with room) the level in words. Never colour alone. */
const props = withDefaults(defineProps<{ score: number | null | undefined; words?: boolean; /** The seller's own bands (else 60 and 40). */ bands?: { high_from: number; medium_from: number } | null }>(), { words: false, bands: null })
const { t } = useI18n()
const level = computed(() => (props.score === null || props.score === undefined ? null : riskLevel(props.score, props.bands)))
const bar = { high: 'bg-danger', medium: 'bg-risk-medium', low: 'bg-success' } as const
</script>

<template>
  <span v-if="level" class="inline-flex items-center gap-2">
    <span class="font-semibold tabular-nums unstacked:w-6">{{ score }}</span>
    <span class="h-1 w-10 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-pill" :class="bar[level]" :style="{ width: `${Math.max(4, Math.min(100, score ?? 0))}%` }" /></span>
    <span :class="words ? 'text-caption text-muted' : 'sr-only'">{{ t(`board.risk.${level}`) }}</span>
  </span>
  <span v-else class="text-muted">—</span>
</template>
