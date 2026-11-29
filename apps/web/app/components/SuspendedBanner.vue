<script setup lang="ts">
/** Trik suspended this workspace (#423): nothing can be sent, and incoming messages are still kept. */
const session = useSessionStore()
const { t } = useI18n()
const whatsapp = useRuntimeConfig().public.supportWhatsapp as string | undefined
</script>

<template>
  <div v-if="session.suspended" role="alert" class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-danger/20 bg-danger-bg px-6 py-3 text-[15px] text-danger">
    <UiIcon name="alert" :size="18" />
    <p class="flex-1">{{ t('suspended.banner') }}</p>
    <UiButton v-if="whatsapp" size="sm" variant="secondary" :to="`https://wa.me/${whatsapp}`" target="_blank" rel="noopener">{{ t('suspended.contact') }}</UiButton>
  </div>
</template>
