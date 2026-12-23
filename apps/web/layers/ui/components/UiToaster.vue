<script setup lang="ts">
/**
 * Renders the toasts from `useToast()`. Mount it once per app (app.vue or the layout).
 * One polite live region announces the latest message; the visible toasts are not live themselves, so nothing is
 * read twice. A toast may carry one action (Undo, Try again). They sit at the bottom, at the reading start (M4).
 * A layout with a bottom bar lifts the toasts above it by setting `--ui-toast-offset` (the bar's height).
 */
const { toasts, announcement, dismiss } = useToast()
const { t } = useI18n()
const icon = { success: 'checkCircle', error: 'alert', info: 'info' } as const

function act(toast: { id: number; action?: { onClick: () => void } }) {
  toast.action?.onClick()
  dismiss(toast.id)
}
</script>

<template>
  <div class="pointer-events-none fixed inset-x-0 bottom-[calc(1rem+var(--ui-toast-offset,0px))] z-toast flex flex-col items-center gap-2 px-4 pb-[env(safe-area-inset-bottom)] sm:items-start sm:ps-[calc(1rem+var(--ui-toast-inset,0px))]">
    <p class="sr-only" role="status" aria-live="polite" aria-atomic="true">{{ announcement }}</p>
    <TransitionGroup enter-active-class="transition duration-base ease-out-expo" enter-from-class="opacity-0 translate-y-2" leave-active-class="transition duration-fast" leave-to-class="opacity-0">
      <div
        v-for="toast in toasts"
        :key="toast.id"
        class="on-dark pointer-events-auto flex w-full max-w-sm items-start gap-2.5 rounded-card bg-surface-inverse px-3.5 py-2.5 text-body text-white shadow-2"
      >
        <!-- No lime here: lime means a confirmed order, and "Saved" is not one. Success is the white tick. -->
        <UiIcon :name="icon[toast.tone]" :size="16" class="mt-[3px]" :class="toast.tone === 'error' ? 'text-danger-on-dark' : toast.tone === 'success' ? 'text-white' : 'text-mist'" />
        <p class="min-w-0 flex-1">{{ toast.message }}</p>
        <button v-if="toast.action" type="button" class="relative shrink-0 rounded-chip font-medium text-white underline underline-offset-4 hit-44 hover:text-mist" @click="act(toast)">
          {{ toast.action.label }}
        </button>
        <button type="button" class="relative -me-1 mt-[3px] shrink-0 rounded-chip text-mist hit-44 hover:text-white" :aria-label="t('ui.close')" @click="dismiss(toast.id)">
          <UiIcon name="x" :size="14" />
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>
