<script setup lang="ts">
/** Two-step sign-in's recovery codes, shown once: the codes, Copy and Download. The page drops them when it is left. */
const props = defineProps<{ codes: string[]; wide?: boolean }>()
const { t } = useI18n()
const session = useSessionStore()
const toast = useToast()
async function copy() {
  try {
    await navigator.clipboard.writeText(props.codes.join('\n'))
    toast.success(t('twoFactor.copied'))
  } catch {
    toast.error(t('settingsUi.secret.copyFailed'))
  }
}
function download() {
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([recoveryCodesFile(props.codes, session.user?.email ?? '', new Date())], { type: 'text/plain' }))
  a.download = 'trik-recovery-codes.txt'
  a.click()
  URL.revokeObjectURL(a.href)
}
</script>

<template>
  <div class="flex flex-col gap-2.5">
    <ol class="grid grid-cols-2 gap-1.5" :class="wide ? 'md:grid-cols-5' : ''" dir="ltr" data-private>
      <li v-for="c in codes" :key="c" class="rounded-control border border-line bg-surface-sunken px-1 py-1.5 text-center font-mono text-caption select-all">{{ c }}</li>
    </ol>
    <div class="flex flex-wrap items-center gap-2">
      <UiButton size="sm" variant="secondary" @click="copy"><UiIcon name="copy" :size="14" />{{ t('twoFactor.copy') }}</UiButton>
      <UiButton size="sm" variant="secondary" @click="download"><UiIcon name="download" :size="14" />{{ t('twoFactor.download') }}</UiButton>
      <slot />
    </div>
  </div>
</template>
