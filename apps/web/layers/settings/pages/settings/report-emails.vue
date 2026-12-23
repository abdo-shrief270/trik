<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type { components } from '~/types/api'
import { MAX_SCHEDULES, SCHEDULE_FREQUENCIES, SCHEDULE_REPORTS, scheduleProblems } from '../../../analytics/utils/reports'

/**
 * S26, report emails (#226, #227): your own summary, daily or weekly (saved at once), and for owners and admins the
 * reports sent to the team every week or month as a spreadsheet; one opens in the end panel.
 */
type Digest = components['schemas']['DigestPreference']
type Schedule = components['schemas']['ReportSchedule']
type Member = components['schemas']['Member']

const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const when = useWhen()
const session = useSessionStore()
const { can } = usePermissions()
useHead({ title: () => `${t('settingsNav.reportEmails')} · ${t('brand.name')}` })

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
const { busy: savingDigest, run } = useSettingsAction()
const setDigest = (on: boolean) => run('on', async () => { digest.value = (await call(useApi().PUT('/analytics/digest', { params: inWorkspace(), body: { enabled: on } }))).data }, t(on ? 'reportEmails.digest.on' : 'reportEmails.digest.off'))
const setFrequency = (v: string) => { if (v !== often.value) void run('often', async () => { digest.value = (await call(useApi().PUT('/analytics/digest', { params: inWorkspace(), body: { enabled: true, frequency: v as 'daily' | 'weekly' } }))).data }, t('settingsUi.saved')) }
const often = computed(() => digest.value?.frequency ?? 'daily')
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

const { item: editing, panel, dirty, open } = useDirtyPanel<Schedule>()
const form = reactive({ report: 'dashboard' as Schedule['report'], frequency: 'weekly' as Schedule['frequency'], recipients: [] as string[] })
const original = ref('')
const attempted = ref(false)
const saving = ref(false)
const problems = computed(() => scheduleProblems(form))
watch(editing, (s) => {
  Object.assign(form, { report: s?.report ?? 'dashboard', frequency: s?.frequency ?? 'weekly', recipients: [...(s?.recipients ?? (session.user?.id ? [session.user.id] : []))] })
  original.value = JSON.stringify(form)
  attempted.value = false
})
watch(form, () => { dirty.value = editing.value !== undefined && JSON.stringify(form) !== original.value })
/** Someone who left the team stays in the list until they are taken off it. */
const gone = computed(() => form.recipients.filter((id) => !members.value.some((m) => m.user_id === id)))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'report', label: t('reportEmails.schedules.report'), primary: true }, { id: 'often', label: t('reportEmails.schedules.frequency') }, { id: 'to', phoneLabel: true, label: t('reportsPage.to') }, { id: 'next', phoneLabel: true, label: t('reportsPage.next') }, { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') },
])
const toggle = (id: string, on: boolean) => (form.recipients = on ? [...new Set([...form.recipients, id])] : form.recipients.filter((r) => r !== id))
async function save() {
  attempted.value = true
  if (problems.value.length || saving.value) return
  saving.value = true
  try {
    const body = { report: form.report, frequency: form.frequency, recipients: form.recipients }
    if (editing.value) await call(useApi().PATCH('/analytics/schedules/{schedule}', { params: { ...inWorkspace(), path: { schedule: editing.value.id } }, body }))
    else await call(useApi().POST('/analytics/schedules', { params: inWorkspace(), body }))
    await open(undefined, true)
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
    await open(undefined, true)
    toast.success(t('reportEmails.schedules.deleted'))
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('reportEmails.sub')" panel feature="reports" permission="analytics.reports.view" :aside-label="t('reportEmails.schedules.one')">
    <UiErrorState v-if="error && !digest" :message="t(loadError ? problemMessageKey(loadError.problem) : 'errors.generic')" :request-id="loadError?.problem.requestId" :retrying="status === 'pending'" support-to="/support" @retry="refresh()" />
    <template v-else-if="!digest"><UiSkeleton class="h-32" /><UiSkeleton class="h-56" /></template>
    <template v-else>
      <SettingsCard :title="t('reportsPage.mine')" :description="t('reportsPage.mineSub')">
        <template #actions>{{ t('settingsUi.savedAtOnce') }}</template>
        <SettingsRow :label="t('reportsPage.email')" :hint="t('reportEmails.digest.sub', { hour, zone: digest.timezone })" inline><UiSwitch :model-value="digest.enabled" :label="t('reportsPage.email')" hide-label :loading="savingDigest === 'on'" @update:model-value="setDigest" /></SettingsRow>
        <SettingsRow v-if="digest.enabled" :label="t('reportEmails.schedules.frequency')" :hint="t(`reportsPage.oftenHint.${often}`)" auto><UiSegmented :model-value="often" :label="t('reportEmails.schedules.frequency')" :options="(['daily', 'weekly'] as const).map((v) => ({ value: v, label: t(`reportsPage.often.${v}`), disabled: savingDigest !== null }))" @update:model-value="setFrequency" /></SettingsRow>
        <template #footer>{{ t(digest.default ? 'reportEmails.digest.default' : 'reportEmails.digest.note', { email: session.user?.email ?? '' }) }}</template>
      </SettingsCard>

      <SettingsCard v-if="canManage" :title="t('reportEmails.schedules.title')" :description="t('reportEmails.schedules.sub')">
        <template #actions><UiButton size="sm" variant="secondary" data-add-schedule :disabled="schedules.length >= MAX_SCHEDULES" @click="open(null)"><UiIcon name="plus" :size="14" />{{ t('reportEmails.schedules.add') }}</UiButton></template>
        <SettingsTable :caption="t('reportEmails.schedules.title')" :columns="columns" :rows="schedules" :stack-below="560" clickable :current="editing?.id" :loading="listStatus === 'pending' && !schedules.length" :error="listStatus === 'error'" :skeleton-rows="3" @row-click="open($event)">
          <template #cell-report="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" data-schedule @click="open(row)">{{ t(`reports.tabs.${row.report}`) }}</button><span class="block text-caption font-normal text-muted">{{ t('reportsPage.csv') }}</span></template>
          <template #cell-often="{ row }">{{ t(`reportEmails.frequency.${row.frequency}`) }}</template>
          <template #phone-to="{ row }"><bdi>{{ names(row.recipients) }}</bdi></template>
          <template #cell-to="{ row }"><bdi class="line-clamp-2">{{ names(row.recipients) }}</bdi></template>
          <template #cell-next="{ row }">{{ row.enabled ? when(row.next_run_at) : t('reportEmails.schedules.paused') }}</template>
          <template #cell-on="{ row }"><UiSwitch :model-value="row.enabled" hide-label :label="t('reportEmails.schedules.enabled', { report: t(`reports.tabs.${row.report}`) })" :loading="busy === row.id" @update:model-value="setEnabled(row, $event)" /></template>
          <template #empty><UiEmptyState compact icon="mail" :title="t('reportEmails.schedules.emptyTitle')" :body="t('reportEmails.schedules.emptyBody')" /></template>
          <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refreshList()" /></template>
        </SettingsTable>
        <template #footer>{{ schedules.length >= MAX_SCHEDULES ? t('reportEmails.schedules.limit', { n: MAX_SCHEDULES }) : t('reportsPage.note', { n: formatNumber(schedules.length, locale), max: MAX_SCHEDULES }) }}</template>
      </SettingsCard>
      <p v-else class="text-caption text-muted">{{ t('reportEmails.schedules.ownersOnly') }}</p>
    </template>

    <template v-if="editing !== undefined" #aside>
      <UiEndPanel :key="editing?.id ?? 'new'" :title="editing ? t(`reports.tabs.${editing.report}`) : t('reportEmails.schedules.addTitle')" :subtitle="editing ? t(`reportEmails.frequency.${editing.frequency}`) : undefined" @close="open(undefined)">
        <SettingsCard :title="t('reportEmails.schedules.one')" :level="3" padded>
          <form id="schedule-form" class="flex flex-col gap-3.5" novalidate @submit.prevent="save">
            <UiSelect v-model="form.report" :label="t('reportEmails.schedules.report')" :options="SCHEDULE_REPORTS.map((r) => ({ value: r, label: t(`reports.tabs.${r}`) }))" />
            <div>
              <p class="mb-1.5 text-caption font-medium">{{ t('reportEmails.schedules.frequency') }}</p>
              <UiSegmented v-model="form.frequency" :label="t('reportEmails.schedules.frequency')" :options="SCHEDULE_FREQUENCIES.map((f) => ({ value: f, label: t(`reportEmails.frequency.${f}`) }))" />
              <p class="mt-1.5 text-caption text-muted">{{ t(`reportEmails.frequencyHint.${form.frequency}`) }}</p>
            </div>
            <fieldset>
              <legend class="text-caption font-medium">{{ t('reportEmails.schedules.recipients') }}</legend>
              <ul class="mt-2 flex flex-col gap-2.5">
                <li v-for="m in members" :key="m.user_id"><UiCheckbox :model-value="form.recipients.includes(m.user_id!)" :label="m.name ?? m.email ?? ''" :description="m.email ?? undefined" @update:model-value="(on: boolean) => toggle(m.user_id!, on)" /></li>
                <li v-for="id in gone" :key="id"><UiCheckbox :model-value="true" :label="t('reportEmails.schedules.formerMember')" @update:model-value="toggle(id, false)" /></li>
              </ul>
              <p v-if="attempted && problems.includes('recipients')" class="mt-2 text-caption text-danger" role="alert">{{ t('reportEmails.schedules.needRecipient') }}</p>
              <p class="mt-2.5 text-caption text-muted">{{ t('reportEmails.schedules.recipientsHint') }}</p>
            </fieldset>
          </form>
        </SettingsCard>
        <template #footer>
          <UiButton size="sm" type="submit" form="schedule-form" :disabled="!!editing && !dirty" :loading="saving">{{ t('reportEmails.schedules.save') }}</UiButton>
          <UiButton size="sm" variant="secondary" @click="open(undefined)">{{ t('ui.cancel') }}</UiButton>
          <UiButton v-if="editing" class="ms-auto" size="sm" variant="danger-quiet" :disabled="busy === editing.id" @click="remove(editing)">{{ t('reportEmails.schedules.delete') }}</UiButton>
        </template>
      </UiEndPanel>
    </template>
  </SettingsFrame>
</template>
