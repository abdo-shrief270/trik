<script setup lang="ts">
import { reasonTone, mergeIsStale, mergeDifferences, sortReasons, type CrmCustomer, type DuplicateReason, type MergeResult, type MergeRow } from '../utils/merge'

/**
 * "Same person?" (W63): the two profiles side by side, who keeps the profile (Swap), what the customer looks like
 * after merging, what the merge changes about messages, and the decision. Used by the Duplicates page and by the
 * dialog in the chat. On a phone only the rows that differ show first, as cards.
 */
const props = defineProps<{ contacts: readonly [CrmCustomer, CrmCustomer]; reasons: readonly DuplicateReason[] | readonly string[]; /** The suggested pair's id: "Not the same person" needs it. */ pairId?: string | null }>()
const emit = defineEmits<{ merged: [result: MergeResult, keeper: CrmCustomer, other: CrmCustomer]; dismissed: []; later: []; stale: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const explain = useMergeError()
const md = useBreakpoint('md')
const review = useMergeReview(() => props.contacts)
const actions = useMergeActions()
const { keeper, other, rows, warnings } = review
const failure = ref('')
const all = ref(false)
watch(() => props.contacts.map((c) => c.id).join(), () => { failure.value = ''; all.value = false })

const nameOf = (c: { name?: string | null; phone?: string | null } | null | undefined) => c?.name || formatPhone(c?.phone) || t('contacts.noName')
const waiting = useDelayedLoading(() => review.loading.value)
const split = computed(() => mergeDifferences(rows.value))
const shown = computed(() => (md.value || all.value ? rows.value : split.value.differing))
const label = (r: MergeRow) => r.attribute?.label ?? t(`customerSafety.merge.rows.${r.id}`)
const note = (r: MergeRow) => (r.note ? t(`customerSafety.merge.notes.${r.note}`, { name: isolate(nameOf(other.value)) }) : '')
const busy = computed(() => actions.merge.busy.value || actions.dismissing.value)

async function merge() {
  const [k, o] = [keeper.value, other.value]
  if (!k || !o || busy.value) return
  failure.value = ''
  try {
    const result = await actions.merge.run(k.id, o.id)
    if (!result) return
    toast.success(t('customerSafety.merge.done', { name: isolate(nameOf(k)) }))
    emit('merged', result, k as unknown as CrmCustomer, o as unknown as CrmCustomer)
  } catch (e) {
    failure.value = explain(e)
    if (e instanceof ApiError && mergeIsStale(e.problem)) {
      toast.info(failure.value)
      emit('stale')
    }
  }
}
async function dismiss() {
  if (!props.pairId || busy.value) return
  failure.value = ''
  try {
    if (!(await actions.dismiss(props.pairId))) return
    toast.success(t('customerSafety.merge.dismissed'))
    emit('dismissed')
  } catch (e) {
    failure.value = explain(e)
  }
}
</script>

<template>
  <div class="min-w-0" data-merge-review>
    <div class="flex flex-wrap items-center gap-2 px-3.5 pt-3">
      <h3 class="text-title font-semibold">{{ t('customerSafety.merge.same') }}</h3>
      <UiChip v-for="r in sortReasons(reasons)" :key="r" :tone="reasonTone(r)">{{ t(`customerSafety.merge.reason.${r}`) }}</UiChip>
      <slot name="end" />
    </div>
    <div v-if="review.loading.value" class="p-3.5"><UiSkeletonRows v-if="waiting" shape="lines" :rows="6" /></div>
    <UiErrorState v-else-if="review.error.value" compact :message="explain(review.error.value)" :request-id="review.error.value.problem.requestId" @retry="review.reload()" />
    <template v-else-if="keeper && other">
      <!-- who keeps the profile -->
      <div class="relative grid items-center gap-2 px-3.5 py-3 md:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]">
        <div class="flex min-w-0 items-center gap-2.5 rounded-card border border-indigo/30 bg-surface-selected px-3 py-2.5">
          <UiAvatar :id="keeper.id" :name="nameOf(keeper)" size="md" />
          <p class="min-w-0 flex-1"><bdi class="block truncate font-semibold">{{ nameOf(keeper) }}</bdi><bdi dir="ltr" class="block truncate text-caption text-muted rtl:text-end">{{ formatPhone(keeper.phone) }}</bdi></p>
          <UiChip tone="info">{{ t('customerSafety.merge.keeps') }}</UiChip>
        </div>
        <UiButton class="justify-self-center max-md:-my-3 max-md:z-1" size="sm" variant="secondary" :disabled="busy" data-merge-swap @click="review.swap()"><MergeGlyph name="swap" :size="14" />{{ t('customerSafety.merge.swap') }}</UiButton>
        <div class="flex min-w-0 items-center gap-2.5 rounded-card border border-line px-3 py-2.5">
          <UiAvatar :id="other.id" :name="nameOf(other)" size="md" />
          <p class="min-w-0 flex-1"><bdi class="block truncate font-semibold">{{ nameOf(other) }}</bdi><bdi dir="ltr" class="block truncate text-caption text-muted rtl:text-end">{{ formatPhone(other.phone) }}</bdi></p>
          <UiChip tone="mute">{{ t('customerSafety.merge.mergesIn') }}</UiChip>
        </div>
      </div>

      <!-- the comparison -->
      <table v-if="md" class="w-full table-fixed border-y border-line text-start">
        <caption class="sr-only">{{ t('customerSafety.merge.after') }}</caption>
        <thead class="bg-surface-page text-caption text-muted">
          <tr>
            <th scope="col" class="w-1/5 px-3.5 py-2 text-start font-medium"><span class="sr-only">{{ t('customerSafety.merge.field') }}</span></th>
            <th scope="col" class="truncate px-2 py-2 text-start font-medium"><bdi>{{ nameOf(keeper) }}</bdi></th>
            <th scope="col" class="truncate px-2 py-2 text-start font-medium"><bdi>{{ nameOf(other) }}</bdi></th>
            <th scope="col" class="px-2 py-2 text-start font-medium">{{ t('customerSafety.merge.after') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id" class="border-t border-line-soft align-top">
            <th scope="row" class="px-3.5 py-2 text-start text-caption font-normal break-words text-muted">{{ label(r) }}</th>
            <td class="px-2 py-2"><MergeCell :row="r" column="keeper" /></td>
            <td class="px-2 py-2"><MergeCell :row="r" column="other" /></td>
            <td class="px-2 py-2 font-semibold"><MergeCell :row="r" column="after" /><p v-if="note(r)" class="text-caption font-normal text-muted">{{ note(r) }}</p></td>
          </tr>
        </tbody>
      </table>
      <div v-else class="mx-3.5 rounded-card border border-line px-3 py-2.5">
        <p class="flex items-center justify-between gap-2"><span class="font-semibold">{{ t('customerSafety.merge.after') }}</span><span v-if="!all" class="text-caption text-muted">{{ t('customerSafety.merge.differencesOnly') }}</span></p>
        <dl>
          <div v-for="r in shown" :key="r.id" class="border-b border-line-soft py-2 last:border-0">
            <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ label(r) }}</dt><dd class="min-w-0 text-end font-semibold"><MergeCell :row="r" column="after" /></dd></div>
            <dd class="mt-0.5 text-caption text-muted"><bdi>{{ nameOf(keeper) }}</bdi>: <MergeCell :row="r" column="keeper" /> · <bdi>{{ nameOf(other) }}</bdi>: <MergeCell :row="r" column="other" /></dd>
            <dd v-if="note(r)" class="text-caption text-warning">{{ note(r) }}</dd>
          </div>
        </dl>
        <button v-if="!all && split.same.length" type="button" class="flex min-h-11 w-full items-center justify-between gap-2 text-start" @click="all = true">{{ t('customerSafety.merge.sameFields', { n: formatNumber(split.same.length, locale) }, split.same.length) }}<UiIcon name="chevronDown" :size="16" /></button>
      </div>

      <div class="space-y-2.5 px-3.5 py-3">
        <UiAlert v-for="w in warnings" :key="w.code === 'optOut' ? w.purpose : w.code" tone="warning">{{ t(w.code === 'optOut' ? `customerSafety.merge.warnOptOut.${w.purpose}` : 'customerSafety.merge.warnBlock', { other: isolate(nameOf(other)), keeper: isolate(nameOf(keeper)) }) }}</UiAlert>
        <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
        <div class="flex flex-wrap items-center gap-2">
          <UiButton class="max-md:basis-full" :size="md ? 'md' : 'lg'" :loading="actions.merge.busy.value" :disabled="busy" data-merge-confirm @click="merge"><MergeGlyph name="merge" /><span class="max-w-56 truncate">{{ t('customerSafety.merge.confirm', { name: isolate(nameOf(keeper)) }) }}</span></UiButton>
          <UiButton v-if="pairId" variant="secondary" class="max-md:flex-1" :size="md ? 'md' : 'lg'" :loading="actions.dismissing.value" :disabled="busy" data-merge-dismiss @click="dismiss">{{ t('customerSafety.merge.dismiss') }}</UiButton>
          <UiButton variant="ghost" class="max-md:flex-1" :size="md ? 'md' : 'lg'" :disabled="busy" @click="emit('later')">{{ t('customerSafety.merge.later') }}</UiButton>
          <span class="text-caption text-muted md:ms-auto">{{ t('customerSafety.merge.undoNote') }}</span>
        </div>
      </div>
    </template>
  </div>
</template>
