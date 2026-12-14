<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * A failed load, in place of the content: what went wrong, a retry, and a way to support that carries the request's
 * reference (so support can find it in the logs).
 *
 *   <UiErrorState
 *     v-else-if="error"
 *     :message="t(problemMessageKey(error.problem))"
 *     :request-id="error.problem.request_id"
 *     :retrying="loading"
 *     support-to="/support"
 *     @retry="load"
 *   />
 *
 * The message is announced once (role="alert"). `compact` fits inside a card or a table.
 */
defineProps({
  title: { type: String, default: undefined },
  message: { type: String, required: true },
  requestId: { type: String as PropType<string | null>, default: undefined },
  retrying: { type: Boolean, default: false },
  /** Hide the retry button (a 403 or 404 will not get better). */
  noRetry: { type: Boolean, default: false },
  supportTo: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  compact: { type: Boolean, default: false },
})
defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <div class="flex flex-col items-center justify-center px-6 text-center" :class="compact ? 'py-8' : 'py-16'">
    <span class="grid place-items-center rounded-card bg-danger-bg text-danger" :class="compact ? 'size-11' : 'size-14'"><UiIcon name="alert" :size="compact ? 20 : 26" /></span>
    <h2 class="font-bold" :class="compact ? 'mt-3 text-body' : 'mt-5 text-title'">{{ title ?? t('ui.error.title') }}</h2>
    <p class="mt-1.5 max-w-md leading-relaxed text-muted" role="alert">{{ message }}</p>
    <div v-if="!noRetry || supportTo || $slots.default" class="mt-5 flex flex-wrap justify-center gap-2">
      <UiButton v-if="!noRetry" :size="compact ? 'sm' : 'md'" variant="secondary" :loading="retrying" @click="$emit('retry')">
        <UiIcon name="refresh" :size="16" />{{ t('ui.error.retry') }}
      </UiButton>
      <UiButton v-if="supportTo" :to="supportTo" :size="compact ? 'sm' : 'md'" variant="ghost">{{ t('ui.error.support') }}</UiButton>
      <slot />
    </div>
    <p v-if="requestId" class="mt-4 text-caption text-muted">
      {{ t('ui.error.reference') }} <code class="rounded-sm bg-surface-sunken px-1.5 py-0.5 font-mono select-all" dir="ltr">{{ requestId }}</code>
    </p>
  </div>
</template>
