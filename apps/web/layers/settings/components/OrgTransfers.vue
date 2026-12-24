<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { OrgTransfer } from '../composables/useOrganisation'
import { isUuid, transferErrorKey } from '../utils/organisation'

/** S6: moving a brand between organisations (#373): both owners agree. Only for owners. */
const emit = defineEmits<{ count: [number]; moved: [] }>()
const { t } = useI18n()
const when = useWhen()
const { mine, org, params } = useOrganisation()
const session = useSessionStore()
const toast = useToast()
const confirm = useConfirm()
const { busy, run } = useSettingsAction()
const refused = (e: unknown) => { const k = transferErrorKey(e instanceof ApiError ? e.code : undefined); return k ? t(k) : undefined }

const { data: transfers, status, error, refresh } = useAsyncData(() => `org-transfers:${mine.value?.id}`, async (): Promise<OrgTransfer[]> => (await call(useApi().GET('/organization/transfers', { params: params() }))).data, { default: () => [] })
watch(transfers, (list) => emit('count', list.filter((x) => x.status === 'pending').length), { immediate: true })
const columns = computed<SettingsColumn[]>(() => [
  { id: 'brand', label: t('settingsUi.org.brand'), primary: true },
  { id: 'direction', label: t('settingsUi.org.direction') },
  { id: 'other', label: t('settingsUi.org.otherSide') },
  { id: 'asked', label: t('settingsUi.org.asked'), class: 'whitespace-nowrap' },
  { id: 'status', phone: 'chip', label: t('settingsUi.status') },
  { id: 'actions', phone: 'foot', label: t('settingsUi.actions'), hideLabel: true, align: 'end', class: 'w-px whitespace-nowrap' },
])
const other = (x: OrgTransfer) => (x.direction === 'incoming' ? x.from_organization.name : x.to_organization.name) ?? '—'
async function accept(x: OrgTransfer) {
  if (!(await confirm({ title: t('settingsUi.org.acceptTitle', { name: x.workspace.name ?? '' }), body: t('settingsUi.org.transfersFoot'), confirmLabel: t('settingsUi.org.accept') }))) return
  if (await run(x.id, () => call(useApi().POST('/organization/transfers/{transfer}/accept', { params: { ...params(), path: { transfer: x.id } } })), t('settingsUi.org.accepted'), refused)) {
    await session.load().catch(() => {})
    emit('moved')
  }
  await refresh()
}
async function drop(x: OrgTransfer) {
  if (!(await confirm({ title: t(x.direction === 'incoming' ? 'settingsUi.org.declineTitle' : 'settingsUi.org.cancelTitle', { name: x.workspace.name ?? '' }), confirmLabel: t(x.direction === 'incoming' ? 'settingsUi.org.decline' : 'settingsUi.org.cancel'), tone: 'danger' }))) return
  await run(x.id, () => call(useApi().DELETE('/organization/transfers/{transfer}', { params: { ...params(), path: { transfer: x.id } } })), t('settingsUi.org.dropped'), refused)
  await refresh()
}

// ---- send one out
const open = ref(false)
const form = reactive({ workspace: '', to: '', keep: true })
const toError = ref<string>()
const brands = computed(() => (mine.value?.workspaces ?? []).filter((w) => w.id).map((w) => ({ value: w.id!, label: w.name ?? '' })))
function start() {
  Object.assign(form, { workspace: session.workspaceId ?? '', to: '', keep: true })
  toError.value = undefined
  open.value = true
}
const send = useAttempt(async (key: string, body: { workspace: string; to: string; keep: boolean }) =>
  call(useApi().POST('/organization/workspaces/{workspace}/transfer', { params: { header: { ...params().header, 'Idempotency-Key': key }, path: { workspace: body.workspace } }, body: { to_organization_id: body.to, memberships: body.keep ? 'keep' : 'remove' } })))
async function submit() {
  const to = form.to.trim()
  toError.value = !to ? t('forms.required') : !isUuid(to) || to === org.value?.id ? t('settingsUi.org.badId') : undefined
  if (toError.value) return
  if (await run('send', () => send.run({ workspace: form.workspace, to, keep: form.keep }), t('settingsUi.org.sent'), (e) => {
    if (e instanceof ApiError && (e.field('to_organization_id') || e.status === 404)) { toError.value = t('settingsUi.org.badId'); return true }
    return refused(e)
  })) {
    open.value = false
    await refresh()
  }
}
async function copyId() {
  try { await navigator.clipboard.writeText(org.value?.id ?? ''); toast.success(t('settingsUi.secret.copied')) } catch { toast.error(t('settingsUi.secret.copyFailed')) }
}
</script>

<template>
  <SettingsCard id="transfers" :title="t('settingsUi.org.transfers')" :description="t('settingsUi.org.transfersSub')">
    <template #actions><UiButton size="sm" variant="secondary" @click="start">{{ t('settingsUi.org.sendOut') }}</UiButton></template>
    <SettingsTable :caption="t('settingsUi.org.transfers')" :columns="columns" :rows="transfers" :stack-below="760" :loading="status === 'pending'" :skeleton-rows="1" :error="!!error">
      <template #cell-brand="{ row }"><bdi class="font-medium">{{ row.workspace.name ?? '—' }}</bdi></template>
      <template #cell-direction="{ row }">{{ t(`settingsUi.org.${row.direction}`) }}</template>
      <template #cell-other="{ row }"><bdi>{{ other(row) }}</bdi></template>
      <template #cell-asked="{ row }">{{ when(row.created_at) || '—' }}</template>
      <template #cell-status="{ row }"><UiChip :tone="row.status === 'pending' ? 'info' : row.status === 'accepted' ? 'ok' : 'mute'">{{ row.status === 'pending' && row.direction === 'incoming' ? t('settingsUi.org.waitingYou') : t(`settingsUi.org.transferStatus.${row.status}`) }}</UiChip></template>
      <template #cell-actions="{ row }">
        <span v-if="row.status === 'pending'" class="inline-flex items-center gap-1">
          <UiButton v-if="row.direction === 'incoming'" size="sm" :loading="busy === row.id" @click="accept(row)">{{ t('settingsUi.org.accept') }}</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="busy === row.id" @click="drop(row)">{{ t(row.direction === 'incoming' ? 'settingsUi.org.decline' : 'settingsUi.org.cancel') }}</UiButton>
        </span>
        <span v-else />
      </template>
      <template #empty><UiEmptyState compact :title="t('settingsUi.org.noTransfers')" :body="t('settingsUi.org.noTransfersBody')" /></template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
    </SettingsTable>
    <SettingsRow :label="t('settingsUi.org.id')" :hint="t('settingsUi.org.idHint')">
      <span class="flex min-w-0 items-center gap-1 md:justify-end"><code class="min-w-0 truncate text-caption" dir="ltr">{{ org?.id }}</code><UiButton icon="copy" size="sm" variant="ghost" :label="t('settingsUi.org.copyId')" @click="copyId" /></span>
    </SettingsRow>
    <template #footer>{{ t('settingsUi.org.transfersFoot') }}</template>

    <UiModal v-model="open" :title="t('settingsUi.org.sendOut')">
      <form id="org-transfer" class="flex flex-col gap-4" novalidate @submit.prevent="submit">
        <UiSelect v-model="form.workspace" :label="t('settingsUi.org.brand')" :options="brands" />
        <UiInput v-model="form.to" dir="ltr" :label="t('settingsUi.org.toId')" :hint="t('settingsUi.org.toIdHint')" :error="toError" autocomplete="off" />
        <UiCheckbox v-model="form.keep" :label="t('settingsUi.org.keep')" :description="t('settingsUi.org.keepHint')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="open = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="org-transfer" :loading="busy === 'send'">{{ t('settingsUi.org.ask') }}</UiButton>
      </template>
    </UiModal>
  </SettingsCard>
</template>
