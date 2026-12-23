<script setup lang="ts">
import type { Ref } from 'vue'

/**
 * What a report shows while it loads, when it fails, and once it is there. Loading: `#loading` (skeletons with the shape of
 * the report) after a moment. A refusal is not an error: someone without the permission is told who has it, and a feature
 * turned off a minute ago says so. While a new period loads the last numbers stay, dimmed.
 */
const props = defineProps<{ report: { data: Ref<unknown>; pending: Ref<boolean>; failed: Ref<boolean>; error: Ref<ApiError | null>; refresh: () => unknown }; missing?: string }>()
const { t } = useI18n()
const data = computed(() => props.report.data.value)
const pending = computed(() => props.report.pending.value)
const error = computed(() => props.report.error.value)
const waiting = useDelayedLoading(() => pending.value && !data.value)
</script>

<template>
  <div v-if="report.failed.value">
    <UiCard v-if="error?.status === 403"><UiProblemState kind="permission" :body="t('reports.noAccess')"><UiButton to="/" variant="secondary" size="sm">{{ t('shell.featureOff.home') }}</UiButton></UiProblemState></UiCard>
    <UiCard v-else-if="error?.status === 423"><UiProblemState kind="suspended" /></UiCard>
    <UiCard v-else-if="error?.status === 404 && !missing"><UiProblemState kind="feature-off" /></UiCard>
    <UiErrorState
      v-else
      :title="error?.status === 404 ? missing : undefined"
      :message="error ? t(problemMessageKey(error.problem)) : t('errors.generic')"
      :request-id="error?.problem.requestId"
      :no-retry="error?.status === 404"
      support-to="/support"
      @retry="report.refresh()"
    />
  </div>
  <div v-else-if="!data" aria-busy="true"><slot v-if="waiting" name="loading"><div class="space-y-4"><UiSkeleton class="h-24 w-full !rounded-card" /><UiSkeleton class="h-72 w-full !rounded-card" /></div></slot></div>
  <div v-else class="transition-opacity duration-fast" :class="{ 'opacity-60': pending }" :aria-busy="pending || undefined"><slot /></div>
</template>
