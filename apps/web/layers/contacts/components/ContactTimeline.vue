<script setup lang="ts">
import { changedFields, knownTimelineType, mergeTimeline, timelineLink, timelineLook, type TimelineEvent } from '../utils/customers'

/**
 * A customer's activity (#77), newest first: conversations, orders, consent, campaigns, notes and what the team did
 * to the profile, merged by the API and read a page at a time ("Load more"). `refreshKey` reloads it after a change.
 */
const props = defineProps<{ contactId: string; refreshKey?: number; members?: { id?: string; name?: string | null }[] }>()
const { t, locale } = useI18n()
const { timeZone } = useWorkspaceSettings()

const events = ref<TimelineEvent[]>([])
const next = ref<string | null>(null)
const loading = ref(true)
const loadingMore = ref(false)
const error = ref<ApiError | null>(null)
let run = 0

async function page(cursor?: string) {
  const res = await call(useApi().GET('/contacts/{contact}/timeline', { params: { ...inWorkspace(), path: { contact: props.contactId }, query: { per_page: 20, ...(cursor ? { cursor } : {}) } } }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  const mine = ++run
  loading.value = true
  error.value = null
  try {
    const r = await page()
    if (mine !== run) return
    events.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine !== run) return
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === run) loading.value = false
  }
}
async function more() {
  if (!next.value || loadingMore.value) return
  const mine = run
  loadingMore.value = true
  try {
    const r = await page(next.value)
    if (mine !== run) return
    events.value = mergeTimeline(events.value, r.data)
    next.value = r.next
  } catch (e) {
    useToast().error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    loadingMore.value = false
  }
}
watch(() => [props.contactId, props.refreshKey], reload, { immediate: true })

// something happened with this customer: the newest page again, under it what was read already stays
useLive(['contacts', 'orders'], async () => {
  const mine = run
  if (loading.value || loadingMore.value) return
  const r = await page()
  if (mine !== run) return
  if (events.value.length <= r.data.length) next.value = r.next
  events.value = mergeTimeline(r.data, events.value)
}, { gap: 5_000 })

const TONE = { neutral: 'bg-surface-sunken text-muted', info: 'bg-info-bg text-info', success: 'bg-success-bg text-success', warning: 'bg-warning-bg text-warning', danger: 'bg-danger-bg text-danger' } as const
const str = (v: unknown) => (typeof v === 'string' ? v : '')
function title(e: TimelineEvent): string {
  if (!knownTimelineType(e.type)) return t('customers.timeline.unknown')
  const d = e.data ?? {}
  if (e.type.startsWith('order_')) return t(`customers.timeline.type.${e.type}`, { n: orderNo(str(d.number)) })
  if (e.type.startsWith('consent_')) return t(`customers.timeline.type.${e.type}`, { purpose: t(`consent.purpose.${d.purpose === 'utility' ? 'utility' : 'marketing'}`) })
  if (e.type === 'contact_imported') return t(d.created ? 'customers.timeline.type.contact_imported_new' : 'customers.timeline.type.contact_imported')
  return t(`customers.timeline.type.${e.type}`)
}
function detail(e: TimelineEvent): string {
  const d = e.data ?? {}
  if (e.type === 'note') return str(d.preview)
  if (e.type === 'contact_updated') return changedFields(e).map((f) => t(`customers.timeline.field.${f}`)).join(t('customers.listJoin'))
  if (e.type.startsWith('consent_') && ['manual', 'csv_import', 'stop_word', 'api'].includes(str(d.source))) return t(`consent.source.${str(d.source)}`)
  if (e.type === 'campaign_message' && ['queued', 'sent', 'delivered', 'read', 'failed'].includes(str(d.status))) return t(`customers.timeline.campaignStatus.${str(d.status)}`)
  return ''
}
const actor = (e: TimelineEvent) => (e.actor_id ? props.members?.find((m) => m.id === e.actor_id)?.name ?? '' : '')
</script>

<template>
  <div>
    <div v-if="loading && !events.length" class="space-y-4" aria-hidden="true">
      <div v-for="i in 4" :key="i" class="flex items-center gap-3"><UiSkeleton class="size-8 !rounded-full" /><UiSkeleton class="h-4 w-2/3" /></div>
    </div>
    <UiErrorState v-else-if="error && !events.length" compact :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" @retry="reload" />
    <UiEmptyState v-else-if="!events.length" compact icon="clock" :title="t('customers.timeline.emptyTitle')" :body="t('customers.timeline.emptyBody')" />
    <template v-else>
      <ol class="relative space-y-4 before:absolute before:inset-y-2 before:start-3.5 before:w-px before:bg-line" data-timeline>
        <li v-for="e in events" :key="`${e.type}:${e.id}`" class="relative flex items-start gap-3">
          <span class="relative grid size-7 shrink-0 place-items-center rounded-full ring-4 ring-surface" :class="TONE[timelineLook(e.type).tone]"><UiIcon :name="timelineLook(e.type).icon" :size="14" /></span>
          <div class="min-w-0 flex-1 pt-0.5">
            <p class="flex flex-wrap items-baseline gap-x-3">
              <span class="min-w-0 flex-1"><span class="font-medium">{{ title(e) }}</span><span v-if="actor(e)" class="text-caption text-muted"> · <bdi>{{ actor(e) }}</bdi></span></span>
              <time class="text-caption text-muted" :datetime="e.at" :title="formatDateTime(e.at, locale, timeZone)">{{ relativeTime(e.at, locale) }}</time>
            </p>
            <p v-if="detail(e)" class="mt-0.5 text-caption text-muted" :class="e.type === 'note' ? 'rounded-control bg-warning-bg/60 px-3 py-2 text-ink' : ''" dir="auto">{{ detail(e) }}</p>
            <p v-if="timelineLink(e)" class="mt-0.5 text-caption">
              <NuxtLink :to="timelineLink(e)!.to" class="relative font-medium text-indigo hit-44 hover:underline">{{ t(`customers.timeline.open.${timelineLink(e)!.kind}`) }}<span class="sr-only">: {{ title(e) }}</span></NuxtLink>
            </p>
          </div>
        </li>
      </ol>
      <div v-if="next" class="mt-5 flex justify-center">
        <UiButton variant="secondary" size="sm" :loading="loadingMore" @click="more">{{ t('customers.timeline.more') }}</UiButton>
      </div>
    </template>
  </div>
</template>
