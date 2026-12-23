<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'

/**
 * The side panel of every customers screen (W10 to W15): all customers, segments, deals, follow-up tasks, possible
 * duplicates, and imports and exports. The page's own filters go in the slot, under it. A screen of the `crm`
 * feature shows as that feature does (on, locked, coming soon, hidden), and only to someone who may open it.
 */
const props = defineProps<{ current: 'all' | 'segments' | 'deals' | 'tasks' | 'import' | 'duplicates' }>()
const { t } = useI18n()
const { can } = usePermissions()
const { view, mark } = useFeatures()
const { segments, loaded: segmentsLoaded } = useCustomerSegments()
const { openDeals } = usePipeline()

const crm = computed(() => view('crm') !== 'hidden')
const items = computed<SideItem[]>(() => {
  const state = view('crm') === 'on' ? undefined : mark('crm')
  return [
    ...(can('contacts.contacts.view') ? [{ key: 'all', label: t('customers.side.all'), icon: 'users' as const, to: '/contacts' }] : []),
    ...(crm.value && can('contacts.segments.view') ? [{ key: 'segments', label: t('customers.side.segments'), icon: 'filter' as const, to: '/contacts/segments', mark: state, count: segmentsLoaded.value ? segments.value.length : null }] : []),
    ...(crm.value && can('contacts.deals.view') ? [{ key: 'deals', label: t('customers.side.deals'), icon: 'coin' as const, to: '/contacts/deals', mark: state, count: openDeals.value?.count ?? null }] : []),
    ...(crm.value && can('contacts.tasks.view') ? [{ key: 'tasks', label: t('customers.side.tasks'), icon: 'confirm' as const, to: '/contacts/tasks', mark: state }] : []),
    ...(crm.value && can('contacts.contacts.merge') ? [{ key: 'duplicates', label: t('customers.side.duplicates'), icon: 'copy' as const, to: '/contacts/duplicates', mark: state }] : []),
    ...(can('contacts.contacts.import') || can('contacts.contacts.export') ? [{ key: 'import', label: t('customers.side.files'), icon: 'upload' as const, to: '/contacts/import' }] : []),
  ].map((i) => ({ ...i, active: i.key === props.current }))
})
</script>

<template>
  <nav :aria-label="t('customers.title')" data-customers-side>
    <UiSideGroup :title="t('customers.title')" :items="items" collapsible />
    <slot />
  </nav>
</template>
