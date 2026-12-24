<script setup lang="ts">
import { isNotifyKind } from '../utils/notifications'

/**
 * Every notification, as a page (X5 on a phone; "See all" of the panel on a desktop). `?kind=mention|assignment|
 * order|system` opens that tab. The title and the two actions sit in the frame's top bar; the list is the panel's.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const kind = computed(() => (isNotifyKind(route.query.kind) ? route.query.kind : undefined))
const feed = useNotifications(kind.value)
// the tab is in the address, so Back and a shared link land on the same list
watch(kind, (k) => { feed.tab.value = k ?? 'all' })
watch(feed.tab, (tab) => {
  const asked = tab === 'all' ? undefined : tab
  if (asked !== kind.value && feed.tabs.value.length > 1) void router.replace({ query: { ...route.query, kind: asked } })
})

const marking = ref(false)
const said = ref('')
async function readAll() {
  marking.value = true
  try {
    await feed.markAllRead()
    said.value = t('notify.allReadDone')
  } catch {
    toast.error(t('notify.readFailed'))
  } finally {
    marking.value = false
  }
}
useHead({ title: () => `${t('notify.title')} · ${t('brand.name')}` })
</script>

<template>
  <UiFrame :title="t('notify.title')">
    <template #topbar>
      <UiButton v-if="feed.tabs.value.length" class="ms-auto !text-indigo" variant="ghost" size="sm" :disabled="!feed.counts.value.all" :loading="marking" data-notify-read-all @click="readAll">{{ t('notify.readAll') }}</UiButton>
      <NuxtLink to="/settings/profile" class="relative grid size-7 shrink-0 place-items-center rounded-control text-muted hit-44 hover:bg-surface-hover hover:text-ink" :class="feed.tabs.value.length ? '' : 'ms-auto'" :aria-label="t('notify.settings')" :title="t('notify.settings')">
        <UiIcon name="settings" :size="16" />
      </NuxtLink>
      <p class="sr-only" role="status">{{ said }}</p>
    </template>
    <NotificationsPanel :feed="feed" :heading="false" class="w-full max-w-3xl" />
  </UiFrame>
</template>
