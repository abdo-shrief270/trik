<script setup lang="ts">
import type { components } from '~/types/api'

/** A workspace's timeline (#421; H29): milestones, problems per day, team and staff events, newest first in Cairo time, with the setup beside it. */
type Event = components['schemas']['AdminTimelineEvent']
type Workspace = components['schemas']['AdminWorkspace']

const props = defineProps<{ ws: Workspace }>()
const { t, te, locale } = useI18n()
const { when, num, day } = useWhen()
const events = ref<Event[] | null>(null)
const failed = ref(false)

async function load(how?: unknown) {
  const quiet = how === 'quiet'
  if (!quiet) failed.value = false
  try {
    events.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}/timeline', { params: { path: { workspace: props.ws.id } } }))).data
  } catch {
    if (!quiet) failed.value = true
  }
}
onMounted(load)
useLive(['workspaces', 'channels', 'features', 'billing'], () => load('quiet'), { gap: 10_000 })

/** "team.member.invited" → its label; unknown kinds fall back to the raw kind, so nothing is ever hidden. */
const label = (kind: string) => (te(`timeline.kinds.${kind}`) ? t(`timeline.kinds.${kind}`) : kind)
const tone = (kind: string) => timelineTone(kind)
const detail = (e: Event) => timelineDetail(e.kind, e.detail as Record<string, unknown>)

// filtered here, over the whole answer: the counts stay right and a filter needs no new request
const group = ref('')
const GROUPS = ['problem', 'staff', 'team', 'setup'] as const
const chips = computed(() => [{ id: '', label: t('timeline.everything') }, ...GROUPS.map((g) => ({ id: g, label: t(`timeline.groups.${g}`), count: (events.value ?? []).filter((e) => e.group === g).length }))])
const shown = computed(() => (events.value ?? []).filter((e) => !group.value || e.group === group.value))
const sections = computed(() => timelineSections(shown.value, new Date()))
const title = (s: { id: string; at: string }) => (s.id === 'month' ? new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', year: 'numeric', timeZone: HQ_ZONE }).format(new Date(s.at)) : t(`timeline.sections.${s.id}`))
</script>

<template>
  <WsTab>
    <template #bar>
      <HqFilterBar :label="t('ff.filters')">
        <UiFilterChips v-model="group" :label="t('timeline.show')" :chips="chips" class="max-w-full" />
        <template #end>{{ t('timeline.newest') }}</template>
      </HqFilterBar>
    </template>
    <section class="rounded-card border border-line bg-surface p-4" :aria-label="t('workspace.tabs.timeline')">
      <UiErrorState v-if="failed" compact :message="t('states.error.timeline')" @retry="load" />
      <div v-else-if="!events" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="lines" :rows="8" /></div>
      <UiEmptyState v-else-if="!shown.length" compact icon="clock" :title="t('timeline.none')" :body="t('timeline.hint')" />
      <template v-else>
        <div v-for="(s, i) in sections" :key="i" class="mb-4">
          <h2 class="mb-1.5 text-caption font-semibold text-muted">{{ title(s) }}</h2>
          <ol>
            <li v-for="(e, n) in s.events" :key="n" class="flex flex-col gap-x-4 border-s-2 py-1.5 ps-3.5 md:flex-row" :class="tone(e.kind) === 'danger' ? 'border-danger' : tone(e.kind) === 'staff' ? 'border-indigo' : 'border-line'">
              <span class="shrink-0 text-caption leading-[21px] text-muted md:w-36">{{ when(e.at) }}</span>
              <span class="min-w-0"><span class="font-medium" :class="tone(e.kind) === 'danger' ? 'text-danger' : ''">{{ label(e.kind) }}</span> <bdi v-if="detail(e)" class="ms-1.5 text-caption break-words text-muted">{{ detail(e) }}</bdi></span>
            </li>
          </ol>
        </div>
        <p class="text-caption text-muted">{{ t('timeline.count', { n: num(shown.length) }, shown.length) }} {{ t('timeline.hint') }}</p>
      </template>
    </section>
    <template #side>
      <WsSetup :ws="ws" />
      <HqCard :title="t('timeline.legend')">
        <ul class="flex flex-col gap-2">
          <li v-for="[k, c] in [['staff', 'bg-indigo'], ['problem', 'bg-danger'], ['rest', 'bg-line']]" :key="k" class="flex items-center gap-2"><span class="h-4 w-0.5" :class="c" aria-hidden="true" />{{ t(`timeline.legendOf.${k}`) }}</li>
        </ul>
        <p class="mt-2 text-caption text-muted">{{ t('timeline.privacy', { day: day(ws.created_at) }) }}</p>
      </HqCard>
    </template>
  </WsTab>
</template>
