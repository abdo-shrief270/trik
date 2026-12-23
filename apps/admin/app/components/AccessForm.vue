<script setup lang="ts">
/** The support access request (H20, H27, H9): for how long, what support may do, a message and a reason; then the link, once. */
const props = defineProps<{ workspaceId?: string; ticketId?: string }>()
const emit = defineEmits<{ done: [ticket?: TicketDetail] }>()
const { t } = useI18n()
const { when } = useWhen()
const { form, link, busy, error, durations, modes, ready, ask, copy, again } = useAccessRequest(() => ({ workspace: props.workspaceId, ticket: props.ticketId }), (ticket) => emit('done', ticket))
</script>

<template>
  <form v-if="!link" class="flex flex-col gap-3.5" @submit.prevent="ask">
    <div><p class="mb-1 font-medium">{{ t('access.duration') }}</p><UiSegmented v-model="form.duration" :label="t('access.duration')" :options="durations" /></div>
    <div><p class="mb-1 font-medium">{{ t('access.mode') }}</p><UiSegmented v-model="form.mode" :label="t('access.mode')" :options="modes" /><p class="mt-1 text-caption text-muted">{{ t('access.never') }}</p></div>
    <UiInput v-model="form.message" :label="t('access.message')" :hint="t('access.messageHint')" dir="auto" />
    <UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" dir="auto" maxlength="500" />
    <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
    <div class="flex justify-end"><UiButton type="submit" :loading="busy" :disabled="!ready">{{ t('access.create') }}</UiButton></div>
  </form>
  <div v-else class="rounded-card border border-line bg-surface-page p-3">
    <p class="flex flex-wrap items-center gap-2"><UiChip tone="ok">{{ t('access.created') }}</UiChip><span class="text-caption text-muted">{{ t('access.once', { when: when(link.expires_at) }) }}</span></p>
    <code class="mt-2 block rounded-control border border-line bg-surface px-2.5 py-2 font-mono text-xs break-all" dir="ltr">{{ link.link }}</code>
    <p class="mt-2 text-caption text-muted">{{ t('access.linkHint') }}</p>
    <UiAlert v-if="error" class="mt-2" tone="danger" live="assertive">{{ error }}</UiAlert>
    <div class="mt-2.5 flex flex-wrap gap-2"><UiButton size="sm" @click="copy"><UiIcon name="copy" :size="14" />{{ t('access.copy') }}</UiButton><UiButton size="sm" variant="secondary" @click="again">{{ t('access.again') }}</UiButton></div>
  </div>
</template>
