<script setup lang="ts">
/** Trik's announcements and maintenance mode (#434), above the page. In the user's language. */
const notices = useNoticesStore()
const { t, locale } = useI18n()
const text = (ar?: string | null, en?: string | null) => (locale.value === 'ar' ? ar || en : en || ar) ?? ''
const style = {
  incident: 'border-danger/20 bg-danger-bg text-danger',
  warning: 'border-warning/20 bg-warning-bg text-warning',
  info: 'border-line bg-paper text-ink',
} as const

let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  notices.load().catch(() => {})
  timer = setInterval(() => document.visibilityState === 'visible' && notices.load().catch(() => {}), 300_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div v-if="notices.maintenance" role="alert" class="flex items-center gap-3 border-b border-warning/20 bg-warning-bg px-6 py-3 text-[15px] text-warning">
    <UiIcon name="info" :size="18" />
    <p class="flex-1">{{ text(notices.maintenance.message_ar, notices.maintenance.message_en) || t('notices.maintenance') }}</p>
  </div>
  <div v-for="a in notices.visible" :key="a.id" :role="a.tone === 'incident' ? 'alert' : 'status'" class="flex items-center gap-3 border-b px-6 py-3 text-[15px]" :class="style[a.tone]">
    <UiIcon :name="a.tone === 'info' ? 'info' : 'alert'" :size="18" />
    <p class="flex-1">{{ text(a.body_ar, a.body_en) }}</p>
    <button v-if="a.tone !== 'incident'" type="button" class="rounded p-1 hover:bg-black/5" :aria-label="t('notices.dismiss')" @click="notices.dismiss(a.id)">
      <UiIcon name="x" :size="16" />
    </button>
  </div>
</template>
