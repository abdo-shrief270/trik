<script setup lang="ts">
import { campaignChip, partsState, type Campaign } from '../utils/campaigns'

/** The campaigns on a phone (W30-M): the name and its state, who it went to, then the numbers once it started. */
defineProps<{ rows: Campaign[]; to: (c: Campaign) => RouteTo; when: (c: Campaign) => string; who: (c: Campaign) => string }>()
type RouteTo = string | { path: string; query: Record<string, string> }
const { t, locale } = useI18n()
const num = (n: number) => formatNumber(n, locale.value)
</script>

<template>
  <ul class="border-y border-line">
    <li v-for="c in rows" :key="c.id" class="border-b border-line-soft last:border-b-0">
      <NuxtLink :to="to(c)" class="block py-3 hover:bg-surface-hover">
        <span class="flex items-start justify-between gap-3">
          <span class="min-w-0 font-medium break-words"><bdi>{{ c.name }}</bdi></span>
          <UiChip :tone="campaignChip(c.status)">{{ when(c) }}</UiChip>
        </span>
        <span class="mt-0.5 block text-caption text-muted">{{ who(c) }} · {{ t(`campaigns.category.${c.template.category}`) }}</span>
        <span v-if="c.stats" class="mt-1 flex flex-wrap gap-x-3 text-caption text-soft">
          <span>{{ t('campaigns.col.delivered') }} <strong class="font-semibold text-ink">{{ num(c.stats.reached.delivered) }}</strong></span>
          <span>{{ t('campaigns.col.read') }} <strong class="font-semibold text-ink">{{ num(c.stats.reached.read) }}</strong></span>
          <span v-if="c.stats.failed" class="text-danger">{{ t('campaigns.stat.failed') }} <strong class="font-semibold">{{ num(c.stats.failed) }}</strong></span>
        </span>
        <span v-if="c.status === 'scheduled' && (c.deferred_for_daily_limit || c.deferred_for_quiet_hours)" class="mt-1 block text-caption text-warning">{{ t(c.deferred_for_daily_limit ? 'campaigns.limitShort' : 'campaigns.quietShort') }}</span>
        <span v-if="partsState(c)" class="mt-1 block text-caption text-warning">{{ t('campaigns.parts.badge', { current: num(partsState(c)!.current), total: num(partsState(c)!.total) }) }}</span>
        <span v-else-if="c.failure" class="mt-1 block text-caption text-danger">{{ t(failureKey(c.failure.code)) }}</span>
      </NuxtLink>
    </li>
  </ul>
</template>
