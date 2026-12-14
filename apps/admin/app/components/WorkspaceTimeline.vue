<script setup lang="ts">
import type { components } from '~/types/api'

type Event = components['schemas']['AdminTimelineEvent']

const props = defineProps<{ workspaceId: string }>()
const { t, te, locale } = useI18n()
const events = ref<Event[] | null>(null)
const failed = ref(false)

async function load() {
  failed.value = false
  try {
    events.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}/timeline', { params: { path: { workspace: props.workspaceId } } }))).data
  } catch {
    failed.value = true
  }
}
onMounted(load)

/** "team.member.invited" → its label; unknown kinds fall back to the raw kind, so nothing is ever hidden. */
const label = (kind: string) => (te(`timeline.kinds.${kind}`) ? t(`timeline.kinds.${kind}`) : kind)
const tone = (kind: string) => timelineTone(kind)
const detail = (e: Event) => timelineDetail(e.kind, e.detail as Record<string, unknown>)
const when = (iso: string) => formatDateTime(iso, locale.value, 'Africa/Cairo')
</script>

<template>
  <UiCard>
    <UiErrorState v-if="failed" compact :message="t('states.error.timeline')" @retry="load" />
    <div v-else-if="!events" class="space-y-3" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeleton v-for="i in 5" :key="i" class="h-4 w-full" /></div>
    <UiEmptyState v-else-if="!events.length" compact icon="clock" :title="t('timeline.none')" :body="t('timeline.hint')" />
    <template v-else>
      <ol class="flex flex-col">
        <li v-for="(e, i) in events" :key="i" class="flex flex-col gap-x-3 gap-y-0.5 border-s-2 py-2 ps-4 sm:flex-row" :class="tone(e.kind) === 'danger' ? 'border-danger' : tone(e.kind) === 'staff' ? 'border-indigo' : 'border-line'">
          <span class="shrink-0 text-caption text-muted sm:w-40">{{ when(e.at) }}</span>
          <span class="min-w-0 text-sm">
            <span class="font-medium" :class="tone(e.kind) === 'danger' ? 'text-danger' : ''">{{ label(e.kind) }}</span>
            <bdi v-if="detail(e)" class="ms-2 font-mono text-xs break-all text-muted" dir="ltr">{{ detail(e) }}</bdi>
          </span>
        </li>
      </ol>
      <p class="mt-3 text-caption text-muted">{{ t('timeline.hint') }}</p>
    </template>
  </UiCard>
</template>
