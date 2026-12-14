<script setup lang="ts">
import type { components } from '~/types/api'

/** Announcements and maintenance mode (#434): what sellers see above the app, and read-only mode. */
type Announcement = components['schemas']['AdminAnnouncement']
type MaintenanceState = components['schemas']['AdminMaintenance']

const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.announcements')} · Trik admin` })

const maintenance = ref<MaintenanceState | null>(null)
const items = ref<Announcement[]>([])
const next = ref<string | null>(null)
const failed = ref(false)
const loading = ref(true)
const loadingMore = ref(false)
const loaded = ref(false) // the first answer arrived (or failed): the skeleton is over, and a retry never hides a form being typed in
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const num = (n: number) => formatCount(n, locale.value)

async function load(cursor?: string) {
  if (cursor) loadingMore.value = true
  else loading.value = true
  try {
    const res = await adminCall(() => api.GET('/admin/announcements', { params: { query: { per_page: 30, ...(cursor ? { cursor } : {}) } } }))
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
    if (!cursor) {
      maintenance.value = (await adminCall(() => api.GET('/admin/maintenance'))).data
      failed.value = false
    }
  } catch {
    if (cursor) useToast().error(t('states.error.more'))
    else failed.value = true
  } finally {
    loading.value = false
    loadingMore.value = false
    loaded.value = true
  }
}
onMounted(() => load())

// maintenance
const mForm = reactive({ message_ar: t('ann.defaultAr'), message_en: t('ann.defaultEn'), reason: '' })
const mBusy = ref(false)
const mError = ref<string | null>(null)
async function setMaintenance(enabled: boolean) {
  mBusy.value = true
  mError.value = null
  try {
    maintenance.value = (await adminCall(() => api.PUT('/admin/maintenance', {
      body: enabled ? { enabled, message_ar: mForm.message_ar, message_en: mForm.message_en, reason: mForm.reason } : { enabled, reason: mForm.reason },
    }))).data
    mForm.reason = ''
    useToast().success(t(enabled ? 'states.done.maintenanceOn' : 'states.done.maintenanceOff'))
  } catch (e) {
    mError.value = e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    mBusy.value = false
  }
}

// a new announcement
const form = reactive({ tone: 'info' as Announcement['tone'], body_ar: '', body_en: '', starts_at: '', ends_at: '', workspaces: '', reason: '' })
const busy = ref(false)
const error = ref<string | null>(null)
const uuids = computed(() => form.workspaces.split(/[\s,]+/).map((s) => s.trim()).filter(Boolean))
const ready = computed(() => form.body_ar.trim().length >= 3 && form.body_en.trim().length >= 3 && form.reason.trim().length >= 3)
async function create() {
  if (!ready.value) return
  busy.value = true
  error.value = null
  try {
    const created = (await adminCall(() => api.POST('/admin/announcements', { body: {
      tone: form.tone, body_ar: form.body_ar.trim(), body_en: form.body_en.trim(), reason: form.reason.trim(),
      starts_at: form.starts_at ? new Date(form.starts_at).toISOString() : null,
      ends_at: form.ends_at ? new Date(form.ends_at).toISOString() : null,
      workspace_ids: uuids.value.length ? uuids.value : null,
    } }))).data
    items.value = [created, ...items.value]
    useToast().success(t('states.done.announcementPublished'))
    Object.assign(form, { body_ar: '', body_en: '', starts_at: '', ends_at: '', workspaces: '', reason: '' })
  } catch (e) {
    error.value = e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    busy.value = false
  }
}

type Dialog = { title: string; description: string; danger?: boolean; run: (input: { reason: string }) => Promise<void> }
const dialog = ref<Dialog | null>(null)
function end(a: Announcement) {
  dialog.value = {
    title: t('ann.end'),
    description: t('ann.endHint'),
    run: async ({ reason }) => {
      const updated = (await adminCall(() => api.POST('/admin/announcements/{announcement}/end', { params: { path: { announcement: a.id } }, body: { reason } }))).data
      items.value = items.value.map((x) => (x.id === a.id ? updated : x))
      useToast().success(t('states.done.announcementEnded'))
    },
  }
}
const toneBadge = { info: 'neutral', warning: 'warning', incident: 'danger' } as const
const statusBadge = { running: 'success', scheduled: 'warning', ended: 'neutral' } as const
const toneOptions = computed(() => (['info', 'warning', 'incident'] as const).map((o) => ({ value: o, label: t(`ann.tones.${o}`) })))
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.announcements')" :subtitle="t('ann.sub')" />

    <HqDetailSkeleton v-if="!loaded" />
    <div v-else class="flex flex-col gap-4">
      <!-- the list didn't load: say so, but keep the form -->
      <UiCard v-if="failed"><UiErrorState compact :message="t('states.error.announcements')" :retrying="loading" @retry="load()" /></UiCard>

      <!-- maintenance mode: it needs a reason, so it is a form with one button, not a switch -->
      <section v-if="maintenance && !failed" class="rounded-card border p-5 sm:p-6" :class="maintenance.enabled ? 'border-danger bg-danger-bg' : 'border-line bg-surface'" aria-labelledby="maintenance-title">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
          <h2 id="maintenance-title" class="text-title font-bold">{{ t('ann.maintenance') }}</h2>
          <UiBadge :tone="maintenance.enabled ? 'danger' : 'neutral'">{{ maintenance.enabled ? t('ann.on', { when: ago(maintenance.since) }) : t('ann.off') }}</UiBadge>
          <span v-if="maintenance.changed_by" class="ms-auto min-w-0 text-sm break-words text-muted" dir="auto">{{ maintenance.changed_by }}</span>
        </div>
        <p class="mt-2 text-sm leading-relaxed text-muted">{{ t('ann.maintenanceHint') }}</p>
        <form class="mt-4 flex flex-col gap-4" @submit.prevent="setMaintenance(!maintenance.enabled)">
          <template v-if="!maintenance.enabled">
            <UiInput v-model="mForm.message_ar" :label="t('ann.messageAr')" dir="rtl" />
            <UiInput v-model="mForm.message_en" :label="t('ann.messageEn')" dir="ltr" />
          </template>
          <p v-else class="rounded-xl bg-surface p-3 text-sm"><span dir="rtl" lang="ar" class="block">{{ maintenance.message_ar }}</span><span dir="ltr" lang="en" class="block">{{ maintenance.message_en }}</span></p>
          <UiInput v-model="mForm.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" />
          <UiAlert v-if="mError" tone="danger" live="assertive">{{ mError }}</UiAlert>
          <div class="flex justify-end">
            <UiButton type="submit" :variant="maintenance.enabled ? 'primary' : 'danger'" :loading="mBusy" :disabled="mForm.reason.trim().length < 3">
              {{ maintenance.enabled ? t('ann.turnOff') : t('ann.turnOn') }}
            </UiButton>
          </div>
        </form>
      </section>

      <!-- new announcement -->
      <UiCard :title="t('ann.new')">
        <form class="grid gap-4 md:grid-cols-2" @submit.prevent="create">
          <div class="md:col-span-2"><UiSelect v-model="form.tone" :label="t('ann.tone')" :options="toneOptions" /></div>
          <UiInput v-model="form.body_ar" :label="t('ann.bodyAr')" dir="rtl" />
          <UiInput v-model="form.body_en" :label="t('ann.bodyEn')" dir="ltr" />
          <HqDateTimeField v-model="form.starts_at" :label="t('ann.starts')" />
          <HqDateTimeField v-model="form.ends_at" :label="t('ann.ends')" />
          <div class="md:col-span-2"><UiInput v-model="form.workspaces" :label="t('ann.workspaces')" :hint="t('ann.workspacesHint')" dir="ltr" /></div>
          <div class="md:col-span-2"><UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" /></div>
          <UiAlert v-if="error" tone="danger" live="assertive" class="md:col-span-2">{{ error }}</UiAlert>
          <div class="flex justify-end md:col-span-2"><UiButton type="submit" :loading="busy" :disabled="!ready">{{ t('ann.publish') }}</UiButton></div>
        </form>
      </UiCard>

      <!-- list -->
      <UiCard v-if="!items.length && !failed"><UiEmptyState compact icon="bell" :title="t('ann.none')" :body="t('states.empty.announcementsBody')" /></UiCard>
      <template v-else-if="items.length">
        <ul class="flex flex-col gap-3" :aria-label="t('nav.announcements')">
          <li v-for="a in items" :key="a.id" class="rounded-card border border-line bg-surface p-5">
            <div class="flex flex-wrap items-center gap-2">
              <UiBadge :tone="toneBadge[a.tone]">{{ t(`ann.tones.${a.tone}`) }}</UiBadge>
              <UiBadge :tone="statusBadge[a.status]">{{ t(`ann.status.${a.status}`) }}</UiBadge>
              <span class="text-sm text-muted">{{ a.workspace_ids ? t('ann.forN', { n: num(a.workspace_ids.length) }) : t('ann.forAll') }}</span>
              <UiButton v-if="a.status !== 'ended'" class="ms-auto" size="sm" variant="secondary" @click="end(a)">{{ t('ann.end') }}</UiButton>
            </div>
            <p class="mt-2 break-words" dir="rtl" lang="ar">{{ a.body_ar }}</p>
            <p class="mt-1 break-words" dir="ltr" lang="en">{{ a.body_en }}</p>
            <p class="mt-2 text-caption text-muted">{{ t('ann.window', { from: ago(a.starts_at), to: a.ends_at ? ago(a.ends_at) : t('ann.untilEnded') }) }} · <span dir="auto">{{ a.created_by }}</span></p>
          </li>
        </ul>
        <UiPagination :loaded="items.length" :has-more="!!next" :loading="loadingMore" @load-more="next && load(next)" />
      </template>
    </div>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </UiPage>
</template>
