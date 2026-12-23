<script setup lang="ts">
import type { NotifyKind } from '../utils/notifications'

/**
 * The notifications panel over any page (W64): 420 px beside the rail at the start edge, from the bell. Below `md`
 * (no rail) it rises as a bottom sheet. A native <dialog>: focus is trapped, Esc and a click outside close it, and
 * focus returns to the bell.
 *
 *   <NotificationsDrawer v-model="open" />
 *   <NotificationsDrawer v-model="mentionsOpen" initial-kind="mention" />
 *
 * The lists load each time it opens (nothing polls while it is closed), and it closes itself when a row or a link
 * in it is chosen.
 */
defineProps<{ initialKind?: NotifyKind }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const { dialog, onClose, onCancel, onBackdrop } = useDialog(open)
const tablet = useMediaQuery(FRAME_QUERY.tablet)
</script>

<template>
  <dialog
    ref="dialog"
    :aria-label="t('notify.title')"
    class="m-0 max-h-none max-w-none bg-transparent p-0 text-ink"
    :class="tablet ? 'ui-dialog ms-17 me-auto mt-auto mb-3 w-105 backdrop:!bg-transparent' : 'ui-sheet mt-auto w-full'"
    data-notifications-drawer
    @close="onClose"
    @cancel="onCancel"
    @click="onBackdrop"
  >
    <div class="flex flex-col overflow-hidden bg-surface-raised shadow-3" :class="tablet ? 'h-[min(47.5rem,calc(100dvh-1.5rem))] rounded-card border border-line' : 'h-[85dvh] rounded-t-sheet pb-[env(safe-area-inset-bottom)]'">
      <span v-if="!tablet" class="mx-auto mt-2 h-1 w-10 shrink-0 rounded-pill bg-line" aria-hidden="true" />
      <NotificationsPanel v-if="open" compact :initial-kind="initialKind" class="min-h-0 flex-1" @navigate="open = false" />
    </div>
  </dialog>
</template>
