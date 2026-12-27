<script setup lang="ts">
import type { components } from '~/types/api'
import type { ActionRequest } from '~/components/ActionDialog.vue'

/** Announcements (#434; H17): the banners above the seller app, for everyone or some workspaces. Maintenance mode is on Operations. */
type Announcement = components['schemas']['AdminAnnouncement']

const { t, locale } = useI18n()
const api = useAdminApi()
const desk = useDesk()
const { when, num, count: countOf } = useWhen()
useHead({ title: () => `${t('nav.announcements')} · Trik HQ` })

const { items, next, loading, loadingMore, failed, load, more, refresh } = useCursorList<Announcement>((cursor) => adminCall(() => api.GET('/admin/announcements', { params: { query: { per_page: 30, ...(cursor ? { cursor } : {}) } } })))
const maintenance = ref<components['schemas']['AdminMaintenance'] | null>(null)
const readMaintenance = () => adminCall(() => api.GET('/admin/maintenance')).then((r) => (maintenance.value = r.data)).catch(() => {})
onMounted(() => {
  load()
  readMaintenance()
})
useLive('announcements', () => Promise.all([refresh(), readMaintenance()]))
const dialog = ref<ActionRequest | null>(null)
function end(a: Announcement) {
  dialog.value = {
    title: t('ann.end'),
    target: locale.value === 'ar' ? a.body_ar : a.body_en,
    description: t('ann.endHint'),
    run: async ({ reason }) => {
      const updated = (await adminCall(() => api.POST('/admin/announcements/{announcement}/end', { params: { path: { announcement: a.id } }, body: { reason } }))).data
      items.value = items.value.map((x) => (x.id === a.id ? updated : x))
      useToast().success(t('states.done.announcementEnded'))
    },
  }
}
const toneChip = { info: 'info', warning: 'warn', incident: 'bad' } as const
const statusChip = { running: 'ok', scheduled: 'info', ended: 'mute' } as const
const count = (s: Announcement['status']) => items.value.filter((a) => a.status === s).length
const columns = computed<HqColumn[]>(() => [
  { id: 'tone', label: t('ann.tone') },
  { id: 'text', label: t('ann.text'), primary: true },
  { id: 'for', label: t('ann.for') },
  { id: 'window', label: t('ann.windowCol'), class: 'text-muted' },
  { id: 'status', label: t('workspaces.state') },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
const writing = ref(false)
function created(a: Announcement) {
  items.value = [a, ...items.value]
  writing.value = false
}
</script>

<template>
  <UiFrame :title="t('nav.announcements')">
    <template #topbar><HqSub>{{ t('ann.sub') }}</HqSub></template>
    <div class="flex flex-col gap-4 px-gutter py-5">
      <section v-if="maintenance" class="flex items-center justify-between gap-4 rounded-card border bg-surface px-4 py-3" :class="maintenance.enabled ? 'border-danger/40' : 'border-line'" aria-labelledby="maintenance-title">
        <div class="min-w-0"><h2 id="maintenance-title" class="font-semibold">{{ t('ann.maintenance') }}</h2><p class="text-caption text-muted">{{ t('ann.maintenanceWhere') }} <NuxtLink to="/operations" class="font-medium text-indigo hover:underline">{{ t('nav.operations') }}</NuxtLink></p></div>
        <UiChip :tone="maintenance.enabled ? 'bad' : 'mute'">{{ maintenance.enabled ? t('ann.on', { when: when(maintenance.since) }) : t('ann.off') }}</UiChip>
      </section>
      <HqCard :title="t('nav.announcements')" :sub="items.length ? t('ann.countLine', { running: num(count('running')), scheduled: num(count('scheduled')) }) : undefined" flush>
        <div class="min-w-0">
          <HqTable :caption="t('nav.announcements')" :columns="columns" :rows="items" :stack-below="680" :loading="loading" :error="failed" :skeleton-rows="3" :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" class="md:rounded-none md:border-0" @load-more="more">
            <template #phone="{ row }"><HqRow :end="row.workspace_ids?.length ? countOf('workspaces', row.workspace_ids.length) : t('ann.forAll')"><template #title><span class="flex flex-wrap gap-1.5"><UiChip :tone="toneChip[row.tone]">{{ t(`ann.tones.${row.tone}`) }}</UiChip><UiChip :tone="statusChip[row.status]">{{ t(`ann.status.${row.status}`) }}</UiChip></span></template><div class="w-full"><p dir="ltr" lang="en">{{ row.body_en }}</p><p class="mt-1 text-caption text-muted" dir="rtl" lang="ar">{{ row.body_ar }}</p></div><span class="flex w-full items-center justify-between gap-2 text-caption text-muted">{{ when(row.starts_at) }} {{ row.ends_at ? t('ann.to', { when: when(row.ends_at) }) : t('ann.untilEnded') }}<UiButton v-if="row.status !== 'ended'" size="sm" variant="secondary" @click="end(row)">{{ t('ann.end') }}</UiButton></span></HqRow></template>
            <template #cell-tone="{ row }"><UiChip :tone="toneChip[row.tone]">{{ t(`ann.tones.${row.tone}`) }}</UiChip></template>
            <template #cell-text="{ row }"><span class="block font-normal break-words" dir="ltr" lang="en">{{ row.body_en }}</span><span class="mt-1 block text-caption font-normal break-words text-muted" dir="rtl" lang="ar">{{ row.body_ar }}</span></template>
            <template #cell-for="{ row }">{{ row.workspace_ids?.length ? countOf('workspaces', row.workspace_ids.length) : t('ann.forAll') }}</template>
            <template #cell-window="{ row }">{{ when(row.starts_at) }}<span class="block text-caption">{{ row.ends_at ? t('ann.to', { when: when(row.ends_at) }) : t('ann.untilEnded') }} · <HqPerson :name="row.created_by" plain /></span></template>
            <template #cell-status="{ row }"><UiChip :tone="statusChip[row.status]">{{ t(`ann.status.${row.status}`) }}</UiChip></template>
            <template #cell-actions="{ row }"><UiButton v-if="row.status !== 'ended'" size="sm" variant="secondary" @click="end(row)">{{ t('ann.end') }}</UiButton></template>
            <template #empty><UiEmptyState compact icon="megaphone" :title="t('ann.none')" :body="t('states.empty.announcementsBody')" /></template>
            <template #error><UiErrorState compact :message="t('states.error.announcements')" :retrying="loading" @retry="load()" /></template>
          </HqTable>
        </div>
      </HqCard>
    </div>
    <UiBottomBar v-if="!desk" :label="t('ann.new')"><UiButton @click="writing = true"><UiIcon name="plus" :size="16" />{{ t('ann.new') }}</UiButton></UiBottomBar>
    <template v-if="desk" #aside><div class="flex flex-col gap-3 p-3.5"><AnnouncementForm @created="created" /></div></template>
    <UiSheet v-model="writing" :title="t('ann.new')"><div v-if="writing" class="flex flex-col gap-3"><AnnouncementForm @created="created" /></div></UiSheet>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
