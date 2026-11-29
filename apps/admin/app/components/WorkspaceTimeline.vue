<script setup lang="ts">
import type { components } from '~/types/api'

type Event = components['schemas']['AdminTimelineEvent']

const props = defineProps<{ workspaceId: string }>()
const { t, te, locale } = useI18n()
const events = ref<Event[] | null>(null)
const failed = ref(false)

onMounted(async () => {
  try {
    events.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}/timeline', { params: { path: { workspace: props.workspaceId } } }))).data
  } catch {
    failed.value = true
  }
})

/** "team.member.invited" → its label; unknown kinds fall back to the raw kind, so nothing is ever hidden. */
const label = (kind: string) => (te(`timeline.kinds.${kind}`) ? t(`timeline.kinds.${kind}`) : kind)
const tone = (kind: string) => timelineTone(kind)
const detail = (e: Event) => timelineDetail(e.kind, e.detail as Record<string, unknown>)
const when = (iso: string) => new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Africa/Cairo' }).format(new Date(iso))
</script>

<template>
  <section class="rounded-2xl border border-line bg-white p-5">
    <p v-if="failed" role="alert" class="text-danger">{{ t('errors.generic') }}</p>
    <UiSpinner v-else-if="!events" />
    <p v-else-if="!events.length" class="text-sm text-muted">{{ t('timeline.none') }}</p>
    <ol v-else class="flex flex-col">
      <li v-for="(e, i) in events" :key="i" class="flex gap-3 border-s-2 py-2 ps-4" :class="tone(e.kind) === 'danger' ? 'border-danger' : tone(e.kind) === 'staff' ? 'border-indigo' : 'border-line'">
        <span class="w-40 shrink-0 text-xs text-muted">{{ when(e.at) }}</span>
        <span class="text-sm">
          <span class="font-medium" :class="tone(e.kind) === 'danger' ? 'text-danger' : ''">{{ label(e.kind) }}</span>
          <span v-if="detail(e)" class="ms-2 font-mono text-xs text-muted" dir="ltr">{{ detail(e) }}</span>
        </span>
      </li>
    </ol>
    <p class="mt-3 text-xs text-muted">{{ t('timeline.hint') }}</p>
  </section>
</template>
