<script setup lang="ts">
import type { components } from '~/types/api'
import type { Segment } from '../utils/segments'

/**
 * Who a segment matches now (W13): the live count, what it was when it was last counted, the first ten, and what to
 * do with them. The whole list opens in a sheet, for a saved segment.
 */
type Customer = components['schemas']['CrmCustomer']
const props = defineProps<{ count: number | null; sample: Customer[]; counting: boolean; failure: string; saved: Segment | null; dirty: boolean; blocked: boolean; /** Only the count, or only the people and what to do with them (a phone shows them apart). */ part?: 'count' | 'people' }>()
defineEmits<{ retry: [] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const { view } = useFeatures()
const when = useWhen()
const NuxtLink = resolveComponent('NuxtLink')
const id = useId()
const num = (n: number) => formatNumber(n, locale.value)
const name = (c: Customer) => c.name || (c.phone ? formatPhone(c.phone) : '') || t('contacts.noName')
const mayOpen = computed(() => can('contacts.contacts.view'))

const all = ref(false)
const list = useCursorPages<Customer>(async (after) => {
  const res = await call(useApi().GET('/crm/segments/{segment}/contacts', { params: { ...inWorkspace(), path: { segment: props.saved!.id }, query: { per_page: 50, ...(after ? { after } : {}) } } }))
  return { data: res.data ?? [], next: res.meta?.next_after ?? null }
}, () => [all.value, props.saved?.id, props.saved?.updated_at].join(), () => all.value && !!props.saved, ['segments'])
</script>

<template>
  <div class="space-y-2.5">
    <section v-if="part !== 'people'" class="rounded-card border border-line bg-surface px-3 py-2.5" :aria-labelledby="id">
      <h2 :id="id" class="text-caption text-muted">{{ t('crm.segments.matches') }}</h2>
      <p v-if="blocked" class="mt-1 text-muted">{{ t('crm.segments.finish') }}</p>
      <template v-else-if="failure"><p class="mt-1 text-danger">{{ failure }}</p><UiButton class="mt-2" size="sm" variant="secondary" @click="$emit('retry')">{{ t('ui.error.retry') }}</UiButton></template>
      <template v-else>
        <p class="flex items-center gap-2"><UiSkeleton v-if="count === null" class="h-7 w-16" /><span v-else class="text-kpi font-bold tabular-nums" :class="counting ? 'opacity-50' : ''" data-segment-count>{{ num(count) }}</span><UiSpinner v-if="counting && count !== null" :size="14" /></p>
        <p v-if="saved?.counted_at && saved.count !== null && saved.count !== count" class="text-caption text-muted">{{ t('crm.segments.was', { n: num(saved.count), when: when(saved.counted_at) }) }}</p>
      </template>
    </section>

    <UiEndPanelSection v-if="part !== 'count' && !blocked && sample.length" :title="t('crm.segments.first', { n: num(sample.length) })">
      <template v-if="saved && !dirty" #end><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" data-see-all @click="all = true">{{ t('crm.segments.seeAll') }}</button></template>
      <ul class="space-y-2">
        <li v-for="c in sample" :key="c.id">
          <component :is="mayOpen ? NuxtLink : 'span'" :to="mayOpen ? `/contacts/${c.id}` : undefined" class="flex items-center gap-2.5" :class="mayOpen ? 'hover:underline' : ''">
            <UiAvatar :id="c.id" :name="name(c)" size="xs" />
            <span class="min-w-0"><span class="block truncate"><bdi>{{ name(c) }}</bdi></span><bdi v-if="c.name && c.phone" dir="ltr" class="block text-caption text-muted">{{ formatPhone(c.phone) }}</bdi></span>
          </component>
        </li>
      </ul>
    </UiEndPanelSection>

    <UiEndPanelSection v-if="part !== 'count' && saved && view('campaigns') === 'on' && can('campaigns.campaigns.create')" :title="t('crm.segments.use')">
      <UiButton block size="sm" variant="secondary" :disabled="dirty" :to="{ path: '/campaigns/new', query: { segment: saved.id } }"><UiIcon name="megaphone" :size="14" />{{ t('crm.segments.campaign') }}</UiButton>
      <p class="mt-2 text-caption text-muted">{{ t(dirty ? 'crm.segments.saveFirst' : 'crm.segments.useHint') }}</p>
    </UiEndPanelSection>

    <UiSheet v-if="part !== 'count'" v-model="all" :title="saved?.name ?? ''">
      <UiSkeletonRows v-if="list.loading.value" shape="list" :rows="8" />
      <UiErrorState v-else-if="list.error.value" compact :message="t(list.error.value.code === 'segment-timeout' ? 'crm.segments.errors.segment-timeout' : problemMessageKey(list.error.value.problem))" :request-id="list.error.value.problem.requestId" @retry="list.reload()" />
      <UiEmptyState v-else-if="!list.rows.value.length" compact icon="users" :title="t('crm.segments.nobody')" :body="t('crm.segments.nobodyBody')" />
      <template v-else>
        <ul class="divide-y divide-line-soft">
          <li v-for="c in list.rows.value" :key="c.id">
            <component :is="mayOpen ? NuxtLink : 'span'" :to="mayOpen ? `/contacts/${c.id}` : undefined" class="flex min-h-11 items-center gap-3 py-1.5">
              <UiAvatar :id="c.id" :name="name(c)" size="xs" /><span class="min-w-0 flex-1 truncate"><bdi>{{ name(c) }}</bdi></span><bdi v-if="c.name" dir="ltr" class="text-caption text-muted">{{ formatPhone(c.phone) }}</bdi>
            </component>
          </li>
        </ul>
        <UiPagination class="mt-3" :loaded="list.rows.value.length" :has-more="list.hasMore.value" :loading="list.loadingMore.value" @load-more="list.more" />
      </template>
    </UiSheet>
  </div>
</template>
