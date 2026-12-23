<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'
import { SIDE_STATUSES, type CampaignStatus } from '../utils/campaigns'

/**
 * The Campaigns side panel (W30 to W33): the primary button, the list's states, the way to the templates, the
 * segments (where CRM is on) and consent with its two numbers. `status` marks the state the list shows; `current`
 * marks the consent page. Counts are shown only where the API gives them (segments, consent).
 */
const props = withDefaults(defineProps<{ status?: CampaignStatus | 'all' | null; current?: 'list' | 'consent' | null }>(), { status: null, current: null })
const { t } = useI18n()
const { can } = usePermissions()
const { optIn } = useFeatures()
const { marketing, segments, maySegments } = useCampaignsSide()

const states = computed<SideItem[]>(() => [
  { key: 'all', label: t('campaigns.filter.all'), to: '/campaigns', active: props.current === 'list' && props.status === 'all' },
  ...SIDE_STATUSES.map((s) => ({ key: s, label: t(`campaigns.side.status.${s}`), to: { path: '/campaigns', query: { status: s } }, active: props.current === 'list' && props.status === s })),
])
const templates = computed<SideItem[]>(() => (can('whatsapp.templates.view')
  ? [{ key: 'templates', label: t('campaigns.empty.templates'), to: optIn('whatsapp_onboarding') ? { path: '/settings/whatsapp', query: { tab: 'templates' } } : '/settings/whatsapp' }]
  : []))
// a segment starts a campaign for it: the segment screen itself belongs to Customers
const segmentItems = computed<SideItem[]>(() => segments.value.map((s) => ({
  key: s.id, label: s.name, count: s.count, to: can('campaigns.campaigns.create') ? { path: '/campaigns/new', query: { segment: s.id } } : undefined,
})))
const consent = computed<SideItem[]>(() => [
  ...(can('contacts.contacts.view') ? [
    { key: 'in', label: t('consent.status.granted'), count: marketing.value?.granted ?? null, to: { path: '/contacts', query: { mc: 'granted' } } },
    { key: 'out', label: t('consent.status.revoked'), count: marketing.value?.revoked ?? null, to: { path: '/contacts', query: { mc: 'revoked' } } },
  ] : []),
  { key: 'import', label: t('campaigns.side.import'), to: '/campaigns/consent', active: props.current === 'consent' },
])
const dot = (key: string) => (key === 'in' ? 'bg-success' : key === 'out' ? 'bg-danger' : '')
</script>

<template>
  <UiButton v-if="can('campaigns.campaigns.create')" block to="/campaigns/new"><UiIcon name="plus" :size="16" />{{ t('campaigns.new') }}</UiButton>
  <div class="mt-3.5">
    <UiSideGroup :title="t('nav.campaigns')" :items="states" collapsible />
    <UiSideGroup v-if="templates.length" :title="t('campaigns.side.templates')" :items="templates" collapsible />
    <UiSideGroup v-if="maySegments && segmentItems.length" :title="t('campaigns.side.segments')" :items="segmentItems" collapsible />
    <UiSideGroup :title="t('campaigns.side.consent')" :items="consent" collapsible>
      <template #item="{ item }"><span v-if="dot(item.key)" class="size-2 shrink-0 rounded-pill" :class="dot(item.key)" aria-hidden="true" /></template>
    </UiSideGroup>
  </div>
</template>
