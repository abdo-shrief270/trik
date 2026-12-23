<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'
import { CAMPAIGN_STATUSES } from '../utils/campaigns'

/**
 * The side panel of every campaign screen (W30 to W33): "New campaign", the list by state, templates, the segments a
 * campaign can go to, and consent with its counts. Only what this member may open is listed. `current` marks a row:
 * `all`, a state, or `consent`.
 */
const props = defineProps<{ current?: string }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { segments } = useSegments()
const { marketing } = useConsentSummary()

const states = computed<SideItem[]>(() => ['all', ...CAMPAIGN_STATUSES].map((s) => ({
  key: s, label: s === 'all' ? t('campaigns.filter.all') : t(`campaigns.status.${s}`), active: props.current === s,
  to: { path: '/campaigns', query: s === 'all' ? {} : { status: s } },
})))
const templates = computed<SideItem[]>(() => [
  { key: 'mine', label: t('campaigns.side.templatesMine'), to: { path: '/settings/whatsapp', query: { tab: 'templates' } } },
  { key: 'library', label: t('campaigns.side.templatesLibrary'), to: { path: '/settings/whatsapp', query: { tab: 'library' } } },
])
// a segment opens a new campaign to it: nothing is sent, the seller still picks the message and confirms
const people = computed<SideItem[]>(() => segments.value.slice(0, 8).map((s) => ({ key: s.id, label: s.name, count: s.count, to: { path: '/campaigns/new', query: { segment: s.id } } })))
const consent = computed<SideItem[]>(() => [
  ...(marketing.value && can('contacts.contacts.view')
    ? [
        { key: 'granted', label: t('consent.status.granted'), count: marketing.value.granted, to: { path: '/contacts', query: { mc: 'granted' } } },
        { key: 'revoked', label: t('consent.status.revoked'), count: marketing.value.revoked, to: { path: '/contacts', query: { mc: 'revoked' } } },
      ]
    : []),
  { key: 'consent', label: t('campaigns.side.consent'), to: '/campaigns/consent', active: props.current === 'consent' },
])
const DOT: Record<string, string> = { granted: 'bg-success', revoked: 'bg-danger' }
</script>

<template>
  <div>
    <UiButton v-if="can('campaigns.campaigns.create')" block to="/campaigns/new" :disabled="session.suspended"><UiIcon name="plus" :size="16" />{{ t('campaigns.new') }}</UiButton>
    <div class="mt-3.5">
      <UiSideGroup :title="t('nav.campaigns')" :items="states" collapsible />
      <UiSideGroup v-if="can('whatsapp.templates.view')" :title="t('campaigns.side.templates')" :items="templates" collapsible />
      <UiSideGroup v-if="people.length && can('campaigns.campaigns.create')" :title="t('campaigns.side.segments')" :items="people" collapsible />
      <UiSideGroup v-if="can('contacts.consent.view') || can('contacts.consent.manage')" :title="t('campaigns.side.consentTitle')" :items="consent" collapsible>
        <template #item="{ item }"><span v-if="DOT[item.key]" class="size-2 shrink-0 rounded-pill" :class="DOT[item.key]" aria-hidden="true" /></template>
      </UiSideGroup>
    </div>
    <a :href="helpUrl('campaigns', locale)" target="_blank" rel="noopener" class="relative mt-3 inline-flex items-center gap-2 px-2 text-caption text-indigo hit-44 hover:underline"><UiIcon name="book" :size="14" />{{ t('campaigns.empty.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
  </div>
</template>
