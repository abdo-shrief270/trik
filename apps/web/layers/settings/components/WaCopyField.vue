<script setup lang="ts">
/** A value to paste somewhere else, with Copy. `secret`: tools that record the screen skip it. */
const props = defineProps<{ label: string; value: string; secret?: boolean }>()
const { t } = useI18n()
const toast = useToast()
async function copy() {
  try {
    await navigator.clipboard.writeText(props.value)
    toast.success(t('whatsapp.copied'))
  } catch {
    toast.error(t('settingsUi.secret.copyFailed'))
  }
}
</script>

<template>
  <div>
    <p class="mb-1 text-caption font-medium">{{ label }}</p>
    <p class="flex items-start justify-between gap-2 rounded-control border border-line bg-surface-sunken ps-3 pe-1">
      <code class="min-w-0 py-2 font-mono text-caption break-all select-all" dir="ltr" :data-private="secret ? '' : undefined">{{ value }}</code>
      <UiButton icon="copy" variant="ghost" size="sm" class="mt-0.5 shrink-0" :label="`${t('whatsapp.copy')}: ${label}`" @click="copy" />
    </p>
  </div>
</template>
