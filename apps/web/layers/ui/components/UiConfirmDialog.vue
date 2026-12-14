<script setup lang="ts">
/**
 * The dialog behind `useConfirm()`. Mount it once per app (app.vue); never use it directly.
 * Closing it any way (Cancel, Esc, backdrop, the X) answers "no". A destructive question (`tone: 'danger'`) puts
 * the initial focus on Cancel, so Enter cannot delete by accident. Focus returns to the control that asked.
 */
const { t } = useI18n()
const { queue, settle } = useConfirmQueue()
const current = computed(() => queue.value[0] ?? null)
// what is on screen: kept while the dialog closes, so its text does not vanish first
const shown = ref(current.value)
watch(current, (c) => { if (c) shown.value = c }, { flush: 'sync' })
const open = computed({
  get: () => current.value !== null,
  set: (v) => { if (!v) settle(false) },
})
const danger = computed(() => shown.value?.tone === 'danger')
</script>

<template>
  <UiModal v-model="open" :title="shown?.title ?? ''" size="sm">
    <p v-if="shown?.body" class="leading-relaxed text-muted">{{ shown.body }}</p>
    <template #footer>
      <UiButton variant="ghost" :autofocus="danger || undefined" @click="settle(false)">{{ shown?.cancelLabel ?? t('ui.cancel') }}</UiButton>
      <UiButton :variant="danger ? 'danger' : 'primary'" :autofocus="!danger || undefined" @click="settle(true)">
        {{ shown?.confirmLabel ?? t('ui.confirm.ok') }}
      </UiButton>
    </template>
  </UiModal>
</template>
