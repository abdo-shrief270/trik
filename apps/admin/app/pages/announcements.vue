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
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')

async function load(cursor?: string) {
  try {
    const res = await adminCall(() => api.GET('/admin/announcements', { params: { query: { per_page: 30, ...(cursor ? { cursor } : {}) } } }))
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
    if (!cursor) maintenance.value = (await adminCall(() => api.GET('/admin/maintenance'))).data
  } catch {
    failed.value = true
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
    },
  }
}
const toneBadge = { info: 'neutral', warning: 'warning', incident: 'danger' } as const
const statusBadge = { running: 'success', scheduled: 'warning', ended: 'neutral' } as const
</script>

<template>
  <div class="mx-auto max-w-5xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.announcements') }}</h1>
    <p class="mt-2 text-muted">{{ t('ann.sub') }}</p>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>

    <!-- maintenance mode -->
    <section v-if="maintenance" class="mt-6 rounded-2xl border p-5" :class="maintenance.enabled ? 'border-danger bg-danger-bg' : 'border-line bg-white'">
      <div class="flex flex-wrap items-center gap-3">
        <h2 class="font-display text-lg font-bold">{{ t('ann.maintenance') }}</h2>
        <UiBadge :tone="maintenance.enabled ? 'danger' : 'neutral'">{{ maintenance.enabled ? t('ann.on', { when: ago(maintenance.since) }) : t('ann.off') }}</UiBadge>
        <span v-if="maintenance.changed_by" class="ms-auto text-sm text-muted" dir="auto">{{ maintenance.changed_by }}</span>
      </div>
      <p class="mt-2 text-sm text-muted">{{ t('ann.maintenanceHint') }}</p>
      <form class="mt-4 flex flex-col gap-3" @submit.prevent="setMaintenance(!maintenance.enabled)">
        <template v-if="!maintenance.enabled">
          <UiInput v-model="mForm.message_ar" :label="t('ann.messageAr')" dir="rtl" />
          <UiInput v-model="mForm.message_en" :label="t('ann.messageEn')" dir="ltr" />
        </template>
        <p v-else class="rounded-xl bg-white p-3 text-sm"><span dir="rtl" class="block">{{ maintenance.message_ar }}</span><span dir="ltr" class="block">{{ maintenance.message_en }}</span></p>
        <UiInput v-model="mForm.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" />
        <p v-if="mError" role="alert" class="text-sm text-danger">{{ mError }}</p>
        <div class="flex justify-end">
          <UiButton type="submit" :variant="maintenance.enabled ? 'primary' : 'danger'" :loading="mBusy" :disabled="mForm.reason.trim().length < 3">
            {{ maintenance.enabled ? t('ann.turnOff') : t('ann.turnOn') }}
          </UiButton>
        </div>
      </form>
    </section>

    <!-- new announcement -->
    <section class="mt-4 rounded-2xl border border-line bg-white p-5">
      <h2 class="font-display text-lg font-bold">{{ t('ann.new') }}</h2>
      <form class="mt-3 grid gap-3 md:grid-cols-2" @submit.prevent="create">
        <label class="flex flex-col gap-1 text-sm font-semibold md:col-span-2">{{ t('ann.tone') }}
          <select v-model="form.tone" class="rounded-xl border border-line bg-white px-3 py-2 font-normal">
            <option v-for="o in (['info', 'warning', 'incident'] as const)" :key="o" :value="o">{{ t(`ann.tones.${o}`) }}</option>
          </select>
        </label>
        <UiInput v-model="form.body_ar" :label="t('ann.bodyAr')" dir="rtl" />
        <UiInput v-model="form.body_en" :label="t('ann.bodyEn')" dir="ltr" />
        <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('ann.starts') }}<input v-model="form.starts_at" type="datetime-local" class="rounded-xl border border-line px-3 py-2 font-normal"></label>
        <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('ann.ends') }}<input v-model="form.ends_at" type="datetime-local" class="rounded-xl border border-line px-3 py-2 font-normal"></label>
        <div class="md:col-span-2"><UiInput v-model="form.workspaces" :label="t('ann.workspaces')" :hint="t('ann.workspacesHint')" dir="ltr" /></div>
        <div class="md:col-span-2"><UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" /></div>
        <p v-if="error" role="alert" class="text-sm text-danger md:col-span-2">{{ error }}</p>
        <div class="flex justify-end md:col-span-2"><UiButton type="submit" :loading="busy" :disabled="!ready">{{ t('ann.publish') }}</UiButton></div>
      </form>
    </section>

    <!-- list -->
    <ul class="mt-6 flex flex-col gap-3">
      <li v-for="a in items" :key="a.id" class="rounded-2xl border border-line bg-white p-5">
        <div class="flex flex-wrap items-center gap-2">
          <UiBadge :tone="toneBadge[a.tone]">{{ t(`ann.tones.${a.tone}`) }}</UiBadge>
          <UiBadge :tone="statusBadge[a.status]">{{ t(`ann.status.${a.status}`) }}</UiBadge>
          <span class="text-sm text-muted">{{ a.workspace_ids ? t('ann.forN', { n: a.workspace_ids.length }) : t('ann.forAll') }}</span>
          <UiButton v-if="a.status !== 'ended'" class="ms-auto" size="sm" variant="secondary" @click="end(a)">{{ t('ann.end') }}</UiButton>
        </div>
        <p class="mt-2" dir="rtl">{{ a.body_ar }}</p>
        <p class="mt-1" dir="ltr">{{ a.body_en }}</p>
        <p class="mt-2 text-xs text-muted">{{ t('ann.window', { from: ago(a.starts_at), to: a.ends_at ? ago(a.ends_at) : t('ann.untilEnded') }) }} · <span dir="auto">{{ a.created_by }}</span></p>
      </li>
      <li v-if="!items.length && !failed" class="rounded-2xl border border-line bg-white px-4 py-8 text-center text-muted">{{ t('ann.none') }}</li>
    </ul>
    <div v-if="next" class="mt-4 flex justify-center"><UiButton variant="secondary" @click="load(next)">{{ t('audit.more') }}</UiButton></div>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
