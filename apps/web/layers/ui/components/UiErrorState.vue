<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * A failed load, in place of the content (M3): what went wrong, a retry, and a way to support that carries the
 * request's reference (so support can find it in the logs; "Copy" copies it).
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
 * The message is announced once (role="alert"). `compact` fits inside a card or a table. `centered` is for a whole
 * pane. For "you may not" or "not turned on" use UiProblemState: those are not errors, and they are not red.
 */
const props = defineProps({
  title: { type: String, default: undefined },
  message: { type: String, required: true },
  requestId: { type: String as PropType<string | null>, default: undefined },
  retrying: { type: Boolean, default: false },
  /** Hide the retry button (a 403 or 404 will not get better). */
  noRetry: { type: Boolean, default: false },
  supportTo: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  compact: { type: Boolean, default: false },
  centered: { type: Boolean, default: false },
})
defineEmits<{ retry: [] }>()
const { t } = useI18n()
const copied = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
async function copy() {
  if (!props.requestId) return
  try {
    await navigator.clipboard.writeText(props.requestId)
    copied.value = true
    clearTimeout(timer)
    timer = setTimeout(() => (copied.value = false), 2000)
  } catch {
    // no clipboard (an insecure origin, a blocked permission): the reference can still be selected by hand
  }
}
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <div class="flex flex-col px-4" :class="[compact ? 'py-5' : 'py-8', centered ? 'items-center justify-center text-center' : 'items-start text-start']">
    <h2 class="flex items-center gap-2 font-semibold" :class="compact ? 'text-body' : 'text-title'">
      <UiIcon name="alert" :size="16" class="text-danger" />{{ title ?? t('ui.error.title') }}
    </h2>
    <p class="mt-1 max-w-md text-muted" role="alert">{{ message }}</p>
    <div v-if="!noRetry || supportTo || $slots.default" class="mt-3 flex flex-wrap gap-2" :class="centered ? 'justify-center' : ''">
      <UiButton v-if="!noRetry" :size="compact ? 'sm' : 'md'" variant="secondary" :loading="retrying" @click="$emit('retry')">
        <UiIcon name="refresh" :size="14" />{{ t('ui.error.retry') }}
      </UiButton>
      <UiButton v-if="supportTo" :to="supportTo" :size="compact ? 'sm' : 'md'" variant="ghost">{{ t('ui.error.support') }}</UiButton>
      <slot />
    </div>
    <p v-if="requestId" class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-caption text-muted">
      <span>{{ t('ui.error.reference') }} <code class="rounded-chip bg-surface-sunken px-1.5 py-0.5 font-mono select-all" dir="ltr">{{ requestId }}</code></span>
      <button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="copy">{{ copied ? t('ui.copied') : t('ui.copy') }}</button>
    </p>
  </div>
</template>
