<script setup lang="ts">
import type { components } from '~/types/api'
import { MAX_SCHEDULES, SCHEDULE_FREQUENCIES, SCHEDULE_REPORTS, scheduleProblems } from '../../../analytics/utils/reports'

/**
 * Settings › Report emails (#226, #227): the daily summary for yourself (a switch), and for owners and admins the
 * reports sent to the team every week or month as a spreadsheet.
 */
type Digest = components['schemas']['DigestPreference']
type Schedule = components['schemas']['ReportSchedule']
type Member = components['schemas']['Member']

const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, loaded: featuresLoaded } = useFeatures()
useHead({ title: () => `${t('settingsNav.reportEmails')} · ${t('brand.name')}` })

const off = computed(() => featuresLoaded.value && !enabled('reports'))
const canManage = computed(() => can('analytics.reports.manage'))
const fail = (e: unknown) => toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))

// ---- the daily summary ----
const digest = ref<Digest | null>(null)
const { status, error, refresh } = useAsyncData(
  () => `report-digest:${session.workspaceId}`,
  async () => (digest.value = (await call(useApi().GET('/analytics/digest', { params: inWorkspace() }))).data),
  { watch: [() => session.workspaceId] },
)
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const savingDigest = ref(false)
const digestOn = computed({
  get: () => !!digest.value?.enabled,
  set: (on: boolean) => void setDigest(on),
})
async function setDigest(on: boolean) {
  if (savingDigest.value) return
  savingDigest.value = true
  try {
    digest.value = (await call(useApi().PUT('/analytics/digest', { params: inWorkspace(), body: { enabled: on } }))).data
    toast.success(t(on ? 'reportEmails.digest.on' : 'reportEmails.digest.off'))
  } catch (e) {
    fail(e)
  } finally {
    savingDigest.value = false
  }
}
const hour = computed(() => (digest.value ? `${String(digest.value.hour).padStart(2, '0')}:00` : ''))

// ---- scheduled reports (owners and admins) ----
const schedules = ref<Schedule[]>([])
const members = ref<Member[]>([])
const { status: listStatus, refresh: refreshList } = useAsyncData(
  () => `report-schedules:${session.workspaceId}:${canManage.value}`,
  async () => {
    if (!canManage.value) return null
    const [list, people] = await Promise.all([
      call(useApi().GET('/analytics/schedules', { params: inWorkspace() })),
      call(useApi().GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } })).catch(() => null),
    ])
    schedules.value = list.data ?? []
    members.value = people?.data ?? []
    return true
  },
  { watch: [() => session.workspaceId, canManage] },
)
const nameOf = (id: string) => members.value.find((m) => m.user_id === id)?.name ?? t('reportEmails.schedules.formerMember')
const names = (ids: string[]) => ids.map(nameOf).join(locale.value === 'ar' ? '، ' : ', ')

const open = ref(false)
const editing = ref<Schedule | null>(null)
const form = reactive({ report: 'dashboard' as Schedule['report'], frequency: 'weekly' as Schedule['frequency'], recipients: [] as string[] })
const attempted = ref(false)
const saving = ref(false)
const problems = computed(() => scheduleProblems(form))
function start(s: Schedule | null) {
  editing.value = s
  Object.assign(form, { report: s?.report ?? 'dashboard', frequency: s?.frequency ?? 'weekly', recipients: [...(s?.recipients ?? (session.user?.id ? [session.user.id] : []))] })
  attempted.value = false
  open.value = true
}
const toggle = (id: string, on: boolean) => (form.recipients = on ? [...new Set([...form.recipients, id])] : form.recipients.filter((r) => r !== id))
async function save() {
  attempted.value = true
  if (problems.value.length || saving.value) return
  saving.value = true
  try {
    const body = { report: form.report, frequency: form.frequency, recipients: form.recipients }
    if (editing.value) await call(useApi().PATCH('/analytics/schedules/{schedule}', { params: { ...inWorkspace(), path: { schedule: editing.value.id } }, body }))
    else await call(useApi().POST('/analytics/schedules', { params: inWorkspace(), body }))
    open.value = false
    toast.success(t('reportEmails.schedules.saved'))
    await refreshList()
  } catch (e) {
    fail(e)
  } finally {
    saving.value = false
  }
}
const busy = ref<string | null>(null)
async function setEnabled(s: Schedule, on: boolean) {
  busy.value = s.id
  try {
    const res = await call(useApi().PATCH('/analytics/schedules/{schedule}', { params: { ...inWorkspace(), path: { schedule: s.id } }, body: { enabled: on } }))
    schedules.value = schedules.value.map((x) => (x.id === s.id ? res.data : x))
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
async function remove(s: Schedule) {
  const ok = await confirm({ title: t('reportEmails.schedules.deleteTitle'), body: t('reportEmails.schedules.deleteBody', { report: t(`reports.tabs.${s.report}`) }), confirmLabel: t('reportEmails.schedules.delete'), tone: 'danger' })
  if (!ok) return
  busy.value = s.id
  try {
    await call(useApi().DELETE('/analytics/schedules/{schedule}', { params: { ...inWorkspace(), path: { schedule: s.id } } }))
    schedules.value = schedules.value.filter((x) => x.id !== s.id)
    toast.success(t('reportEmails.schedules.deleted'))
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <SettingsFrame>
    <UiEmptyState v-if="off" icon="alert" :title="t('budget.unavailable.title')" :body="t('budget.unavailable.body')" />
    <div v-else-if="status === 'pending' && !digest" class="space-y-4" aria-busy="true"><UiSkeleton class="h-32 w-full !rounded-card" /><UiSkeleton class="h-48 w-full !rounded-card" /></div>
    <UiErrorState
      v-else-if="status === 'error' && !digest"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <div v-else-if="digest" class="space-y-6">
      <header>
        <h2 class="text-h2 font-display font-bold">{{ t('reportEmails.title') }}</h2>
        <p class="mt-1 text-body text-muted">{{ t('reportEmails.sub') }} <a :href="helpUrl('reports-email', locale)" target="_blank" rel="noopener" class="font-semibold text-indigo hover:underline">{{ t('budget.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></p>
      </header>

      <UiCard :title="t('reportEmails.digest.title')">
        <UiSwitch v-model="digestOn" :label="t('reportEmails.digest.label')" :description="t('reportEmails.digest.sub', { hour, zone: digest.timezone })" :loading="savingDigest" />
        <p class="mt-3 text-caption text-muted">{{ t(digest.default ? 'reportEmails.digest.default' : 'reportEmails.digest.note', { email: session.user?.email ?? '' }) }}</p>
      </UiCard>

      <UiCard v-if="canManage" :title="t('reportEmails.schedules.title')" :description="t('reportEmails.schedules.sub')">
        <template #actions>
          <UiButton size="sm" data-add-schedule :disabled="schedules.length >= MAX_SCHEDULES" @click="start(null)"><UiIcon name="plus" :size="16" />{{ t('reportEmails.schedules.add') }}</UiButton>
        </template>
        <UiSkeleton v-if="listStatus === 'pending' && !schedules.length" class="h-24 w-full" />
        <UiErrorState v-else-if="listStatus === 'error'" compact :message="t('errors.generic')" @retry="refreshList()" />
        <UiEmptyState v-else-if="!schedules.length" compact icon="mail" :title="t('reportEmails.schedules.emptyTitle')" :body="t('reportEmails.schedules.emptyBody')" />
        <ul v-else class="divide-y divide-line">
          <li v-for="s in schedules" :key="s.id" class="flex flex-wrap items-center gap-x-4 gap-y-3 py-4 first:pt-0 last:pb-0">
            <div class="min-w-0 flex-1 basis-60">
              <p class="font-semibold">{{ t(`reports.tabs.${s.report}`) }} <span class="font-normal text-muted">· {{ t(`reportEmails.frequency.${s.frequency}`) }}</span></p>
              <p class="mt-0.5 text-sm text-muted"><bdi>{{ t('reportEmails.schedules.to', { names: names(s.recipients) }) }}</bdi></p>
              <p class="mt-0.5 text-caption text-muted">{{ s.enabled ? t('reportEmails.schedules.next', { at: formatDateTime(s.next_run_at, locale) }) : t('reportEmails.schedules.paused') }}</p>
            </div>
            <div class="flex items-center gap-1">
              <UiSwitch :model-value="s.enabled" hide-label :label="t('reportEmails.schedules.enabled', { report: t(`reports.tabs.${s.report}`) })" :loading="busy === s.id" @update:model-value="(on: boolean) => setEnabled(s, on)" />
              <UiButton variant="ghost" size="sm" @click="start(s)">{{ t('reportEmails.schedules.edit') }}</UiButton>
              <UiButton variant="ghost" size="sm" icon="trash" :label="t('reportEmails.schedules.deleteOne', { report: t(`reports.tabs.${s.report}`) })" :disabled="busy === s.id" @click="remove(s)" />
            </div>
          </li>
        </ul>
        <p v-if="schedules.length >= MAX_SCHEDULES" class="mt-3 text-caption text-muted">{{ t('reportEmails.schedules.limit', { n: MAX_SCHEDULES }) }}</p>
      </UiCard>
      <p v-else class="text-sm text-muted">{{ t('reportEmails.schedules.ownersOnly') }}</p>
    </div>

    <UiModal v-model="open" :title="editing ? t('reportEmails.schedules.editTitle') : t('reportEmails.schedules.addTitle')">
      <form id="schedule-form" class="space-y-4" novalidate @submit.prevent="save">
        <UiSelect v-model="form.report" :label="t('reportEmails.schedules.report')" :options="SCHEDULE_REPORTS.map((r) => ({ value: r, label: t(`reports.tabs.${r}`) }))" />
        <UiSelect v-model="form.frequency" :label="t('reportEmails.schedules.frequency')" :options="SCHEDULE_FREQUENCIES.map((f) => ({ value: f, label: t(`reportEmails.frequency.${f}`) }))" :hint="t(`reportEmails.frequencyHint.${form.frequency}`)" />
        <fieldset>
          <legend class="text-sm font-semibold">{{ t('reportEmails.schedules.recipients') }}</legend>
          <p class="mt-0.5 text-caption text-muted">{{ t('reportEmails.schedules.recipientsHint') }}</p>
          <ul class="mt-2 max-h-56 space-y-1 overflow-y-auto">
            <li v-for="m in members" :key="m.user_id"><UiCheckbox :model-value="form.recipients.includes(m.user_id!)" :label="m.name ?? m.email ?? ''" :description="m.email ?? undefined" @update:model-value="(on: boolean) => toggle(m.user_id!, on)" /></li>
          </ul>
          <p v-if="attempted && problems.includes('recipients')" class="mt-2 text-sm text-danger" role="alert">{{ t('reportEmails.schedules.needRecipient') }}</p>
        </fieldset>
      </form>
      <template #footer>
        <UiButton variant="ghost" @click="open = false">{{ t('reportEmails.schedules.cancel') }}</UiButton>
        <UiButton type="submit" form="schedule-form" :loading="saving">{{ t('reportEmails.schedules.save') }}</UiButton>
      </template>
    </UiModal>
  </SettingsFrame>
</template>
