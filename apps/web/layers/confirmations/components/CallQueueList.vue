<script setup lang="ts">
import type { components } from '~/types/api'

/** The calls waiting, most urgent first: who, why, how much, and "Take" (or who holds it). Rows glide when one leaves. */
type Call = components['schemas']['Call']
defineProps<{ calls: Call[]; canTake: boolean; busy: string | null; reasonText: (c: Call) => string; reasonTone: (c: Call) => 'bad' | 'warn' | 'info' | 'mute' }>()
const emit = defineEmits<{ take: [Call] }>()
const { t, te, locale } = useI18n()
</script>

<template>
  <UiListMotion tag="ul" :keys="calls.map((c) => c.id ?? '')" class="divide-y divide-line-soft">
    <li v-for="c in calls" :key="c.id" class="flex items-start gap-3 bg-surface px-4 py-3">
      <UiAvatar :id="c.order?.contact_id" :name="c.order?.customer_name || '?'" size="sm" />
      <div class="min-w-0 flex-1">
        <p class="flex items-baseline justify-between gap-2">
          <span class="flex min-w-0 items-baseline gap-1.5 font-medium"><bdi class="min-w-0 truncate">{{ c.order?.customer_name || formatPhone(c.order?.phone) }}</bdi><bdi dir="ltr" class="shrink-0 text-caption font-normal text-muted">#{{ orderNo(c.order?.number ?? '') }}</bdi></span>
          <bdi class="shrink-0 text-caption text-muted">{{ formatMoney(c.order?.cod_amount, locale) }}</bdi>
        </p>
        <p v-if="c.last_outcome && te(`calls.last.${c.last_outcome}`)" class="truncate text-caption text-muted">{{ t(`calls.last.${c.last_outcome}`) }} · {{ t('calls.attempts', { n: c.attempts ?? 0 }) }}</p>
        <p class="mt-1.5 flex items-center justify-between gap-2">
          <UiChip :tone="reasonTone(c)">{{ reasonText(c) }}</UiChip>
          <UiChip v-if="c.status === 'claimed'" :tone="c.mine ? 'info' : 'mute'">{{ c.mine ? t('calls.yours') : t('calls.taken') }}</UiChip>
          <UiButton v-else-if="canTake" size="sm" variant="secondary" :loading="busy === `claim:${c.id}`" :disabled="!!busy" :aria-label="t('calls.takeOne', { n: orderNo(c.order?.number ?? '') })" @click="emit('take', c)">{{ t('calls.take') }}</UiButton>
        </p>
      </div>
    </li>
  </UiListMotion>
</template>
