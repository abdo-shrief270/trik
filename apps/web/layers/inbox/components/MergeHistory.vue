<script setup lang="ts">
import { mergeState, undoHoursLeft, type ContactMerge } from '../utils/merge'
import type { useMergeHistory } from '../composables/useCustomerMerge'

/** "Merged" (W63): the recent merges with who, when and how long an undo is still possible. Undoing asks once, in place. */
const props = defineProps<{ history: ReturnType<typeof useMergeHistory> }>()
const emit = defineEmits<{ undone: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const explain = useMergeError()
const actions = useMergeActions()
const { timeZone } = useWorkspaceSettings()
const { merges, names, members, loading, error, hasMore, loadingMore } = props.history
const now = useMinuteClock()

const asking = ref<string | null>(null)
const failure = ref('')
const nameOf = (id: string) => names.value[id] || t('customerSafety.merge.unknown')
const meta = (m: ContactMerge) => [m.merged_by && members.value[m.merged_by] ? t('customerSafety.merge.by', { name: isolate(members.value[m.merged_by]) }) : '', formatDateTime(m.created_at, locale.value, timeZone.value)].filter(Boolean).join(' · ')
async function undo(m: ContactMerge) {
  failure.value = ''
  try {
    if (!(await actions.undo(m.id))) return
    props.history.markUndone(m.id)
    asking.value = null
    toast.success(t('customerSafety.merge.undoDone'))
    emit('undone')
  } catch (e) {
    failure.value = explain(e)
    // undone or expired meanwhile: show it as it is now
    if (e instanceof ApiError && ['merge-undone', 'merge-undo-expired', 'merge-not-found'].includes(e.code)) {
      toast.error(failure.value)
      asking.value = null
      void props.history.reload()
    }
  }
}
</script>

<template>
  <div data-merge-history>
    <UiSkeletonRows v-if="loading && !merges.length" shape="lines" :rows="4" />
    <UiErrorState v-else-if="error && !merges.length" compact :message="explain(error)" :request-id="error.problem.requestId" @retry="history.reload()" />
    <p v-else-if="!merges.length" class="text-caption text-muted">{{ t('customerSafety.merge.recentEmpty') }}</p>
    <ul v-else class="space-y-2.5">
      <li v-for="m in merges" :key="m.id" class="rounded-card border border-line bg-surface px-3 py-2.5">
        <div class="flex items-center gap-2.5">
          <UiAvatar :id="m.target_id" :name="nameOf(m.target_id)" size="xs" />
          <p class="min-w-0 flex-1"><bdi class="block truncate font-semibold">{{ nameOf(m.target_id) }}</bdi><span v-if="names[m.source_id]" class="block truncate text-caption text-muted">{{ t('customerSafety.merge.tookIn', { name: isolate(nameOf(m.source_id)) }) }}</span></p>
          <UiChip v-if="mergeState(m, now) === 'undone'" tone="ok">{{ t('customerSafety.merge.undone') }}</UiChip>
          <UiChip v-else-if="mergeState(m, now) === 'expired'" tone="mute">{{ t('customerSafety.merge.expired') }}</UiChip>
          <UiButton v-else-if="asking !== m.id" size="sm" variant="secondary" data-merge-undo @click="asking = m.id; failure = ''"><UiIcon name="undo" :size="14" />{{ t('customerSafety.merge.undo') }}</UiButton>
        </div>
        <p class="mt-1 text-caption text-muted">{{ meta(m) }}<template v-if="mergeState(m, now) === 'undoable'"> · {{ t('customerSafety.merge.hoursLeft', { n: formatNumber(undoHoursLeft(m.undo_until, now), locale) }) }}</template></p>
        <div v-if="asking === m.id" class="mt-2 border-t border-line-soft pt-2">
          <p class="font-semibold">{{ t('customerSafety.merge.undoTitle') }}</p>
          <p class="text-caption text-soft">{{ t('customerSafety.merge.undoBody', { name: isolate(nameOf(m.target_id)) }) }}</p>
          <p v-if="failure" role="alert" class="mt-1 text-caption text-danger">{{ failure }}</p>
          <div class="mt-2 flex flex-wrap gap-2">
            <UiButton size="sm" :loading="actions.undoing.value === m.id" data-merge-undo-yes @click="undo(m)">{{ t('customerSafety.merge.undoYes') }}</UiButton>
            <UiButton size="sm" variant="ghost" :disabled="!!actions.undoing.value" @click="asking = null">{{ t('customerSafety.merge.undoKeep') }}</UiButton>
          </div>
        </div>
      </li>
    </ul>
    <UiButton v-if="hasMore" class="mt-2.5" size="sm" variant="ghost" :loading="loadingMore" @click="history.more()">{{ t('ui.pagination.more') }}</UiButton>
  </div>
</template>
