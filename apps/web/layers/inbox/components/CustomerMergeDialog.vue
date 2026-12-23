<script setup lang="ts">
import type { ContactProfile } from '../../contacts/utils/customers'
import { candidatePairs, pairAfter, scoreValue, type CrmCustomer, type MergeResult } from '../utils/merge'

/**
 * The possible duplicates of one customer, from the chat or their page (W63): the best match opens for review; the
 * others are one press away. `merged` fires after a merge (the open customer may be the one that was merged in).
 */
const props = defineProps<{ contact: ContactProfile }>()
const emit = defineEmits<{ merged: [result: MergeResult] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const explain = useMergeError()
const { candidates, loading, error, reload } = useDuplicateCandidates(() => props.contact.id, () => open.value)
const pairs = computed(() => candidatePairs(props.contact as unknown as CrmCustomer, candidates.value))
const picked = ref<string | null>(null)
const pair = computed(() => pairs.value.find((p) => p.id === picked.value) ?? pairs.value[0] ?? null)
const name = computed(() => props.contact.name || formatPhone(props.contact.phone))
function later() {
  const next = pair.value ? pairAfter(pairs.value, pair.value.id) : null
  if (!next || pairs.value.length < 2) open.value = false
  else picked.value = next
}
</script>

<template>
  <CustomerToolDialog v-model="open" size="lg" :title="t('customerSafety.merge.dialogTitle', { name: isolate(name) })">
    <UiSkeleton v-if="loading" class="h-40 w-full" />
    <UiErrorState v-else-if="error" compact :message="explain(error)" :request-id="error.problem.requestId" @retry="reload" />
    <UiEmptyState v-else-if="!pair" compact icon="users" :title="t('customerSafety.merge.dialogNone')" />
    <template v-else>
      <div v-if="pairs.length > 1" class="mb-2 flex flex-wrap gap-1.5">
        <button v-for="p in pairs" :key="p.id" type="button" class="relative rounded-control border px-2.5 py-1 text-caption hit-44" :class="p.id === pair.id ? 'border-indigo-soft bg-indigo-soft font-medium text-indigo-strong' : 'border-outline hover:bg-surface-hover'" :aria-pressed="p.id === pair.id" @click="picked = p.id"><bdi>{{ p.contacts[1].name || formatPhone(p.contacts[1].phone) }}</bdi> · {{ formatNumber(scoreValue(p.score), locale) }}</button>
      </div>
      <MergeReview class="-mx-3.5" :contacts="pair.contacts" :reasons="pair.reasons" @merged="(result) => { open = false; emit('merged', result) }" @later="later" @stale="reload" />
    </template>
    <template #footer><UiButton variant="ghost" size="sm" to="/contacts/duplicates">{{ t('customerSafety.merge.openPage') }}</UiButton></template>
  </CustomerToolDialog>
</template>
