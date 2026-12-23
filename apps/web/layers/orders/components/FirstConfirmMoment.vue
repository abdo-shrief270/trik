<script setup lang="ts">
/** Once, after the first order the workspace ever confirms: the 3D mark and one line. Mounted by the pages that confirm. */
const { open } = useFirstConfirm()
const { t } = useI18n()
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('order.first.title')">
    <div class="flex flex-col items-center gap-3 text-center">
      <UiTrik3D v-if="open" scene="success" :size="140" :label="t('ui.trikd')" />
      <p class="text-body text-muted">{{ t('order.first.body') }}</p>
    </div>
    <template #footer><UiButton @click="open = false">{{ t('order.first.done') }}</UiButton></template>
  </UiModal>
</template>
