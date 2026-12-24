<script setup lang="ts">
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import { pairAfter, pairBeside, pairIsWhole, reasonTone, scoreValue, sortReasons, type CrmCustomer, type DuplicatePair, type MergeResult, type PairStatus } from '../../utils/merge'

/**
 * Duplicates (W63, W63-M): the pairs Trik suggests, one open for review under the list (above it on a phone), and the
 * recent merges with their undo in the end panel. Feature `crm`, permission `contacts.contacts.merge`.
 */
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const md = useBreakpoint('md')
useHead({ title: () => `${t('customerSafety.merge.title')} · ${t('brand.name')}` })

const { feature, permitted, allowed, ready } = useMergeAccess()
const explain = useMergeError()
const status = ref<PairStatus>('open')
const list = useDuplicatePairs(() => status.value)
const history = useMergeHistory(() => true)
const actions = useMergeActions()
const aside = ref(false)

const tabs = computed(() => (['open', 'merged', 'dismissed'] as const).map((id) => ({ id, label: t(`customerSafety.merge.tabs.${id}`), count: list.totals.value?.[id] })))
const tab = computed({ get: () => status.value as string, set: (v) => (status.value = v as PairStatus) })
const picked = ref<string | null>(null)
const reviewable = computed(() => list.pairs.value.filter(pairIsWhole))
const pair = computed(() => (status.value === 'open' ? reviewable.value.find((p) => p.id === picked.value) ?? reviewable.value[0] ?? null : null))
const index = computed(() => (pair.value ? reviewable.value.findIndex((p) => p.id === pair.value!.id) : -1))
const nameOf = (c: CrmCustomer | undefined) => c?.name || formatPhone(c?.phone) || t('contacts.noName')
const side = computed<SideItem[]>(() => [
  ...(can('contacts.contacts.view') ? [{ key: 'all', label: t('nav.contacts'), icon: 'users' as const, to: '/contacts' }] : []),
  { key: 'duplicates', label: t('customerSafety.merge.title'), icon: 'copy', to: '/contacts/duplicates', active: true, count: list.totals.value?.open ?? null },
])

const review = ref<HTMLElement | null>(null)
function open(p: DuplicatePair) {
  picked.value = p.id
  void nextTick(() => review.value?.scrollIntoView({ block: 'start' }))
}
function leave(id: string) {
  picked.value = pairAfter(reviewable.value, id)
  list.remove(id)
}
function merged(result: MergeResult, keeper: CrmCustomer, other: CrmCustomer) {
  if (pair.value) leave(pair.value.id)
  history.add(result, keeper, other, session.user?.id ?? null)
  // the customer that was merged in may sit in other pairs: the API has closed those too
  void list.reload()
}
const step = (by: -1 | 1) => (picked.value = pairBeside(reviewable.value, pair.value?.id ?? null, by))
async function scan() {
  try {
    if (!(await actions.scan())) return
    toast.success(t('customerSafety.merge.scanStarted'))
    list.followScan()
  } catch (e) {
    toast.error(explain(e))
  }
}
const when = useWhen()
const scanned = computed(() => {
  if (!list.totals.value) return ''
  const s = list.lastScan.value
  return s ? t('customerSafety.merge.lastScan', { when: when(s.at, true), customers: t(`customerSafety.merge.customers.${pluralForm(s.customers, locale.value)}`, { n: formatNumber(s.customers, locale.value) }) }) : t('customerSafety.merge.neverScanned')
})
const waiting = useDelayedLoading(() => list.loading.value)
</script>

<template>
  <UiFrame v-model:aside-open="aside" :title="t('customerSafety.merge.title')" :side-label="t('nav.contacts')" :aside-label="t('customerSafety.merge.recent')">
    <template #side><UiSideGroup :title="t('nav.contacts')" :items="side" /></template>
    <template #topbar>
      <span class="text-caption text-muted max-lg:hidden">{{ t('customerSafety.merge.sub') }}</span>
      <span v-if="allowed && scanned" class="ms-auto text-caption text-muted max-md:hidden" data-last-scan>{{ scanned }}</span>
      <UiButton v-if="allowed" class="max-md:ms-auto" size="sm" variant="secondary" :loading="actions.scanning.value" data-scan @click="scan"><UiIcon name="refresh" :size="14" />{{ t('customerSafety.merge.scan') }}</UiButton>
    </template>

    <UiSkeletonRows v-if="!ready" class="p-4" shape="table" :rows="6" />
    <UiProblemState v-else-if="!permitted || list.refused.value === 'permission'" kind="permission" centered class="m-auto" :title="t('customerSafety.merge.permission.title')" :body="t('customerSafety.merge.permission.body')" />
    <UiProblemState v-else-if="feature !== 'on' || list.refused.value" :kind="feature === 'locked' ? 'locked' : feature === 'coming_soon' ? 'soon' : 'feature-off'" centered class="m-auto" :title="t('customerSafety.merge.off.title')" :body="t('customerSafety.merge.off.body')" />
    <div v-else class="flex flex-col gap-4 px-gutter py-3.5">
      <UiFilterChips v-model="tab" :label="t('customerSafety.merge.tabs.label')" :chips="tabs" />
      <p v-if="scanned" class="text-caption text-muted md:hidden">{{ scanned }}</p>

      <section v-if="pair" ref="review" class="scroll-mt-3 md:order-last md:rounded-card md:border md:border-line max-md:-mx-gutter" :aria-label="t('customerSafety.merge.same')">
        <MergeReview :contacts="pair.contacts as unknown as [CrmCustomer, CrmCustomer]" :reasons="pair.reasons" :pair-id="pair.id" @merged="merged" @dismissed="leave(pair.id)" @later="step(1)" @stale="list.reload()">
          <template #end>
            <span class="text-caption text-muted">{{ t('customerSafety.merge.pairOf', { n: formatNumber(index + 1, locale), total: formatNumber(Math.max(reviewable.length, list.totals.value?.open ?? 0), locale) }) }}</span>
            <span class="ms-auto flex gap-1.5">
              <UiButton size="sm" variant="secondary" icon="arrowStart" :label="t('customerSafety.merge.previous')" :disabled="index <= 0" @click="step(-1)" />
              <UiButton size="sm" variant="secondary" icon="arrowEnd" :label="t('customerSafety.merge.next')" :disabled="index >= reviewable.length - 1" @click="step(1)" />
            </span>
          </template>
        </MergeReview>
      </section>

      <section class="overflow-hidden rounded-card border border-line max-md:-mx-gutter max-md:rounded-none max-md:border-x-0" :aria-label="t(`customerSafety.merge.tabs.${status}`)" :aria-busy="list.loading.value || undefined">
        <UiSkeletonRows v-if="list.loading.value" v-show="waiting" class="p-3.5" shape="list" :rows="6" />
        <UiErrorState v-else-if="list.error.value && !list.pairs.value.length" compact :message="explain(list.error.value)" :request-id="list.error.value.problem.requestId" @retry="list.reload()" />
        <UiEmptyState v-else-if="!list.pairs.value.length" icon="users" variant="done" :title="t(`customerSafety.merge.emptyState.${status}.title`)" :body="t(`customerSafety.merge.emptyState.${status}.body`)" />
        <ul v-else>
          <li v-for="p in list.pairs.value" :key="p.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line-soft px-3.5 py-2.5 last:border-0" :class="pair?.id === p.id ? 'bg-surface-selected' : ''" data-pair>
            <span class="flex shrink-0 -space-x-2 rtl:space-x-reverse" aria-hidden="true"><UiAvatar v-for="(c, i) in p.contacts" :id="c?.id" :key="i" :name="nameOf(c)" size="xs" /></span>
            <div class="min-w-0 flex-1 basis-40">
              <p class="truncate font-semibold">{{ t('customerSafety.merge.and', { a: isolate(nameOf(p.contacts[0])), b: isolate(nameOf(p.contacts[1])) }) }}</p>
              <p v-if="pairIsWhole(p)" class="truncate text-caption text-muted"><bdi dir="ltr">{{ formatPhone(p.contacts[0]?.phone) }}</bdi> · <bdi dir="ltr">{{ formatPhone(p.contacts[1]?.phone) }}</bdi></p>
              <p v-else class="text-caption text-muted">{{ t('customerSafety.merge.gone') }}</p>
            </div>
            <span class="flex flex-wrap gap-1.5"><UiChip v-for="r in sortReasons(p.reasons)" :key="r" :tone="reasonTone(r)">{{ t(`customerSafety.merge.reason.${r}`) }}</UiChip></span>
            <span class="flex w-24 shrink-0 items-center gap-2 max-md:w-auto"><UiProgress v-if="md" class="flex-1" :value="scoreValue(p.score)" :label="t('customerSafety.merge.score', { n: scoreValue(p.score) })" /><span class="tabular-nums" :class="md ? '' : 'text-caption text-muted'" :aria-hidden="md">{{ formatNumber(scoreValue(p.score), locale) }}</span></span>
            <UiButton v-if="status === 'open' && pairIsWhole(p)" size="sm" variant="secondary" :aria-pressed="pair?.id === p.id" :aria-label="`${t('customerSafety.merge.review')}: ${nameOf(p.contacts[0])}`" @click="open(p)">{{ t(pair?.id === p.id ? 'customerSafety.merge.reviewing' : 'customerSafety.merge.review') }}</UiButton>
          </li>
        </ul>
        <div v-if="list.hasMore.value" class="border-t border-line-soft px-3.5 py-3"><UiButton size="sm" variant="secondary" :loading="list.loadingMore.value" @click="list.more()">{{ t('ui.pagination.more') }}</UiButton></div>
      </section>

      <!-- a phone: the recent merges follow the pairs (W63-M) -->
      <section v-if="!md" :aria-label="t('customerSafety.merge.recent')">
        <h2 class="font-semibold">{{ t('customerSafety.merge.recent') }}</h2>
        <p class="mb-2.5 text-caption text-muted">{{ t('customerSafety.merge.recentHint') }}</p>
        <MergeHistory :history="history" @undone="list.reload()" />
      </section>
    </div>

    <template v-if="allowed && md" #aside>
      <UiEndPanel :title="t('customerSafety.merge.recent')" :closable="false">
        <p class="text-caption text-muted">{{ t('customerSafety.merge.recentHint') }}</p>
        <MergeHistory :history="history" @undone="list.reload()" />
        <UiEndPanelSection :title="t('customerSafety.merge.howTitle')">
          <ol class="space-y-2 text-caption text-soft">
            <li v-for="n in 3" :key="n" class="flex gap-2"><span class="grid size-5 shrink-0 place-items-center rounded-pill bg-indigo-soft font-semibold text-indigo-strong" aria-hidden="true">{{ n }}</span>{{ t(`customerSafety.merge.how${n}`) }}</li>
          </ol>
        </UiEndPanelSection>
      </UiEndPanel>
    </template>
  </UiFrame>
</template>
