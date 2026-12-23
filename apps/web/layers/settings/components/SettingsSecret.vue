<script setup lang="ts">
/**
 * A secret the API gives once (an API key, a webhook signing secret, recovery codes): shown in a dialog with Copy,
 * and a line saying it will not be shown again. It is never put in the address, the storage or a log, and it is
 * dropped from memory when the dialog closes.
 *
 *   <SettingsSecret v-model="created" :title="t('developers.keyCreated')" :label="t('developers.key')" />   // created: string | null
 */
withDefaults(defineProps<{ title: string; label: string; note?: string }>(), { note: undefined })
const secret = defineModel<string | null>({ required: true })
const open = computed({ get: () => secret.value !== null, set: (v) => { if (!v) secret.value = null } })
const { t } = useI18n()
const toast = useToast()
const copied = ref(false)
async function copy() {
  if (!secret.value) return
  try {
    await navigator.clipboard.writeText(secret.value)
    copied.value = true
    toast.success(t('settingsUi.secret.copied'))
  } catch {
    toast.error(t('settingsUi.secret.copyFailed'))
  }
}
watch(open, (v) => { if (!v) copied.value = false })
</script>

<template>
  <UiModal v-model="open" :title="title">
    <p class="text-muted">{{ note ?? t('settingsUi.secret.once') }}</p>
    <p class="mt-3 text-caption font-semibold text-muted">{{ label }}</p>
    <!-- data-private: session replay and screenshots tools must skip it -->
    <code class="mt-1 block rounded-control border border-line bg-surface-sunken px-3 py-2 font-mono text-caption break-all select-all" dir="ltr" data-private>{{ secret }}</code>
    <template #footer>
      <UiButton variant="secondary" @click="copy"><UiIcon :name="copied ? 'check' : 'copy'" :size="16" />{{ copied ? t('settingsUi.secret.copiedShort') : t('settingsUi.secret.copy') }}</UiButton>
      <UiButton @click="open = false">{{ t('settingsUi.secret.done') }}</UiButton>
    </template>
  </UiModal>
</template>
