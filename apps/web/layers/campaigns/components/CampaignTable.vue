<script setup lang="ts">
import type { TableColumn } from '../../ui/components/UiTable.vue'
import { campaignChip, canCancel, canCancelRemaining, type Campaign } from '../utils/campaigns'

/**
 * The campaign list from 768 px (W30): one row per campaign, its numbers once it started, and a menu with what this
 * member may do with it. Its own component, so typing or a poll elsewhere on the page never redraws a long list.
 */
type RouteTo = string | { path: string; query: Record<string, string> }
defineProps<{ rows: Campaign[]; caption: string; loading: boolean; error: boolean; hasMore: boolean; to: (c: Campaign) => RouteTo; when: (c: Campaign) => string; who: (c: Campaign) => string }>()
const emit = defineEmits<{ 'load-more': []; cancel: [c: Campaign]; 'cancel-rest': [c: Campaign] }>()
defineSlots<{ empty?: () => unknown; error?: () => unknown }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
const reports = computed(() => enabled('reports') && can('analytics.reports.view'))
const num = (n?: number | null) => (n == null ? '—' : formatNumber(n, locale.value))
const share = (n: number, c: Campaign) => (c.stats && c.stats.reached.delivered > 0 ? formatPercent(n / c.stats.reached.delivered, locale.value, 0) : '—')

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('campaigns.col.name'), primary: true },
  { id: 'template', label: t('campaigns.col.template') },
  { id: 'audience', label: t('campaigns.col.audience'), numeric: true },
  { id: 'status', label: t('campaigns.col.status') },
  { id: 'delivered', label: t('campaigns.col.delivered'), numeric: true },
  { id: 'read', label: t('campaigns.col.read'), numeric: true },
  { id: 'failed', label: t('campaigns.stat.failed'), numeric: true },
  { id: 'menu', label: t('campaigns.menu.label'), hideLabel: true, align: 'end', class: 'w-12' },
])
</script>

<template>
  <UiTable
    :caption="caption" :columns="columns" :rows="rows" :row-to="to" :row-label="(c) => c.name" :loading="loading && !rows.length" :error="error" :skeleton-rows="6"
    :loaded="rows.length" :has-more="hasMore" :loading-more="loading && rows.length > 0" @load-more="emit('load-more')"
  >
    <template #cell-name="{ row: c }">
      <span class="block max-w-72 truncate text-ink"><bdi>{{ c.name }}</bdi></span>
      <span class="block max-w-72 truncate text-caption font-normal text-muted">{{ who(c) }}</span>
    </template>
    <template #cell-template="{ row: c }">
      <span class="flex flex-wrap items-center gap-1.5">
        <UiChip>{{ t(`campaigns.category.${c.template.category}`) }}</UiChip>
        <span class="max-w-40 truncate text-caption text-muted" dir="ltr">{{ c.template.name }}</span>
      </span>
    </template>
    <template #cell-audience="{ row: c }">{{ num(c.stats?.total ?? c.audience.count) }}</template>
    <template #cell-status="{ row: c }">
      <span class="flex flex-wrap items-center gap-1">
        <UiChip :tone="campaignChip(c.status)" :icon="c.status === 'scheduled' ? 'calendar' : undefined">{{ when(c) }}</UiChip>
        <UiChip v-if="c.status === 'scheduled' && c.deferred_for_daily_limit" tone="warn">{{ t('campaigns.limitShort') }}</UiChip>
        <UiChip v-else-if="c.status === 'scheduled' && c.deferred_for_quiet_hours" tone="warn">{{ t('campaigns.quietShort') }}</UiChip>
        <UiChip v-if="c.parts && c.parts.total > 1" tone="out">{{ t('campaigns.parts.badge', { current: num(c.parts.current), total: num(c.parts.total) }) }}</UiChip>
      </span>
    </template>
    <template #cell-delivered="{ row: c }">{{ num(c.stats?.reached.delivered) }}</template>
    <template #cell-read="{ row: c }">{{ c.stats ? share(c.stats.reached.read, c) : '—' }}</template>
    <template #cell-failed="{ row: c }"><span :class="c.stats?.failed ? 'text-danger' : ''">{{ num(c.stats?.failed) }}</span></template>
    <template #cell-menu="{ row: c }">
      <RowMenu v-slot="{ close }" :label="t('campaigns.menu.of', { name: c.name })">
        <UiMenuItem v-if="c.status === 'draft' && can('campaigns.campaigns.create')" icon="edit" :to="{ path: '/campaigns/new', query: { id: c.id } }" @click="close()">{{ t('campaigns.detail.continue') }}</UiMenuItem>
        <UiMenuItem icon="eye" :to="`/campaigns/${c.id}`" @click="close()">{{ t('campaigns.menu.open') }}</UiMenuItem>
        <UiMenuItem v-if="c.status !== 'draft' && reports" icon="results" :to="`/reports/campaigns/${c.id}`" @click="close()">{{ t('campaigns.detail.results') }}</UiMenuItem>
        <template v-if="can('campaigns.campaigns.cancel') && canCancel(c.status)">
          <UiMenuDivider />
          <UiMenuItem v-if="canCancelRemaining(c)" icon="ban" tone="danger" @click="close(); emit('cancel-rest', c)">{{ t('campaigns.parts.cancelAction') }}</UiMenuItem>
          <UiMenuItem icon="x" tone="danger" @click="close(); emit('cancel', c)">{{ t('campaigns.cancel.action') }}</UiMenuItem>
        </template>
      </RowMenu>
    </template>
    <template #error><slot name="error" /></template>
    <template #empty><slot name="empty" /></template>
  </UiTable>
</template>
