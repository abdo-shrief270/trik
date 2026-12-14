<script setup lang="ts">
import type { components } from '~/types/api'

type Workspace = components['schemas']['AdminWorkspace']
type Flag = components['schemas']['AdminFeatureFlag']

const { t, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const id = computed(() => String(route.params.id))
const ws = ref<Workspace | null>(null)
// after `ws`: the title is read at once, and reading `ws` before its declaration crashed the page
useHead({ title: () => `${ws.value?.name ?? t('nav.workspaces')} · Trik admin` })
const failed = ref(false)
const loading = ref(false)
const toast = useToast()
const editing = ref<{ flag: Flag; to: boolean | null } | null>(null)
const reason = ref('')
const saving = ref(false)
const notice = ref<string | null>(null)
type Tab = 'summary' | 'billing' | 'timeline' | 'diagnostics'
// `?tab=billing` opens a tab directly (links from the Codes page and from support notes)
const tab = ref<string>(['billing', 'timeline'].includes(String(route.query.tab)) ? String(route.query.tab) : 'summary')
type Dialog = { title: string; description: string; danger?: boolean; fields?: { confirmText?: string; email?: boolean; identityChecks?: boolean }; run: (input: { reason: string; email?: string; identity_checks?: { email_code: boolean; whatsapp_code: boolean } }) => Promise<void> }
const dialog = ref<Dialog | null>(null)

const api = useAdminApi()
function workspaceAction(action: 'suspend' | 'reactivate') {
  dialog.value = {
    title: t(`actions.workspace.${action}`),
    description: t(`actions.workspace.${action}Hint`),
    danger: action === 'suspend',
    fields: action === 'suspend' ? { confirmText: ws.value!.name } : undefined,
    run: async ({ reason }) => {
      const path = { params: { path: { workspace: id.value } }, body: { reason } }
      ws.value = (await adminCall(() => (action === 'suspend' ? api.POST('/admin/workspaces/{workspace}/suspend', path) : api.POST('/admin/workspaces/{workspace}/reactivate', path)))).data
    },
  }
}
function replay() {
  dialog.value = {
    title: t('health.replay'),
    description: t('health.replayHint'),
    run: async ({ reason }) => {
      const res = await adminCall(() => api.POST('/admin/workspaces/{workspace}/webhooks/replay', { params: { path: { workspace: id.value } }, body: { source: 'all', reason } }))
      toast.success(t('health.replayDone', { w: res.data.whatsapp, c: res.data.commerce }))
    },
  }
}
// asking the seller for support access (#428): a link to copy into WhatsApp or email
const ask = reactive({ open: false, mode: 'view' as 'view' | 'act', duration: '1h' as '1h' | '24h' | '7d', message: '', reason: '', busy: false, link: '', error: '' })
async function askAccess() {
  ask.busy = true
  ask.error = ''
  try {
    const res = await adminCall(() => api.POST('/admin/workspaces/{workspace}/support-access/request', { params: { path: { workspace: id.value } },
      body: { mode: ask.mode, duration: ask.duration, message: ask.message.trim() || null, reason: ask.reason.trim() } }))
    ask.link = res.data.link
    ws.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}', { params: { path: { workspace: id.value } } }))).data
  } catch (e) {
    ask.error = e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    ask.busy = false
  }
}
async function copyLink() {
  try {
    await navigator.clipboard.writeText(ask.link)
    ask.error = ''
    toast.success(t('states.copied'))
  } catch {
    ask.error = t('states.copyFailed')
  }
}
function requestDeletion() {
  const name = ws.value!.name
  dialog.value = {
    title: t('deletions.request'),
    description: t('deletions.requestHint', { name }),
    danger: true,
    fields: { confirmText: name },
    run: async ({ reason }) => {
      await adminCall(() => api.POST('/admin/workspaces/{workspace}/deletion', { params: { path: { workspace: id.value } }, body: { reason, confirm_name: name } }))
      ws.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}', { params: { path: { workspace: id.value } } }))).data
    },
  }
}
function disconnect(kind: 'numbers' | 'stores', target: string, label: string) {
  dialog.value = {
    title: t(`actions.disconnect.${kind}`),
    description: t(`actions.disconnect.${kind}Hint`, { name: label }),
    danger: true,
    run: async ({ reason }) => {
      const args = { params: { path: { workspace: id.value, id: target } }, body: { reason } }
      ws.value = (await adminCall(() => (kind === 'numbers'
        ? api.POST('/admin/workspaces/{workspace}/numbers/{id}/disconnect', args)
        : api.POST('/admin/workspaces/{workspace}/stores/{id}/disconnect', args)))).data
    },
  }
}
const tabs = computed(() => ((session.can('platform.diagnostics.view') ? ['summary', 'billing', 'timeline', 'diagnostics'] : ['summary', 'billing', 'timeline']) as Tab[]).map((k) => ({ id: k, label: t(`workspace.tabs.${k}`) })))

async function load() {
  loading.value = true
  failed.value = false
  try {
    ws.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}', { params: { path: { workspace: id.value } } }))).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

function change(flag: Flag, to: boolean | null) {
  editing.value = { flag, to }
  reason.value = ''
}

async function save() {
  if (!editing.value || reason.value.trim().length < 3) return
  saving.value = true
  notice.value = null
  try {
    const flags = (await adminCall(() => useAdminApi().PUT('/admin/workspaces/{workspace}/features/{feature}', {
      params: { path: { workspace: id.value, feature: editing.value!.flag.feature } },
      body: { enabled: editing.value!.to, reason: reason.value.trim() },
    }))).data
    if (ws.value) ws.value = { ...ws.value, features: flags }
    editing.value = null
  } catch (e) {
    notice.value = e instanceof ApiError && e.problem.detail ? e.problem.detail : t('errors.generic')
  } finally {
    saving.value = false
  }
}

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const checklist = computed(() => (ws.value ? (['email', 'whatsapp', 'store', 'confirmation', 'team'] as const).map((k) => ({ key: k, done: ws.value!.checklist[k] })) : []))
const n = (v: number | null | undefined) => formatNumber(v ?? 0, locale.value)
const durations = computed(() => (['1h', '24h', '7d'] as const).map((d) => ({ value: d, label: t(`access.durations.${d}`) })))
const modes = computed(() => (['view', 'act'] as const).map((m) => ({ value: m, label: t(`access.modes.${m}`) })))
const numberColumns = computed<HqColumn[]>(() => [
  { id: 'number', label: t('workspace.number'), primary: true },
  { id: 'status', label: t('workspace.status') },
  { id: 'connected_at', label: t('workspace.connected'), class: 'text-muted' },
  { id: 'last_message_at', label: t('workspace.last'), class: 'text-muted' },
  { id: 'sent_24h', label: t('workspace.sent24') },
  { id: 'webhook_backlog', label: t('workspace.backlog') },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
const storeColumns = computed<HqColumn[]>(() => [
  { id: 'store', label: t('workspace.store'), primary: true },
  { id: 'status', label: t('workspace.status') },
  { id: 'last_webhook_at', label: t('workspace.lastWebhook'), class: 'text-muted' },
  { id: 'backfill_status', label: t('workspace.backfill') },
  { id: 'problems', label: t('workspace.problems7') },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="ws?.name ?? t('nav.workspaces')" back-to="/workspaces" :back-label="t('nav.workspaces')">
      <template v-if="ws" #badge>
        <UiBadge v-if="ws.lab" tone="warning">{{ t('states.lab') }}</UiBadge>
        <UiBadge v-if="ws.suspended_at" tone="danger">{{ t('actions.suspended') }}</UiBadge>
      </template>
      <template v-if="ws" #actions>
        <template v-if="session.can('platform.accounts.suspend')">
          <UiButton v-if="!ws.suspended_at" variant="danger" size="sm" @click="workspaceAction('suspend')">{{ t('actions.workspace.suspend') }}</UiButton>
          <UiButton v-else-if="ws.deletion?.status !== 'scheduled'" variant="secondary" size="sm" @click="workspaceAction('reactivate')">{{ t('actions.workspace.reactivate') }}</UiButton>
        </template>
        <UiButton v-if="session.can('platform.maintenance.manage')" variant="secondary" size="sm" @click="replay">{{ t('health.replay') }}</UiButton>
        <UiButton v-if="session.can('platform.deletions.request') && !ws.deletion" variant="ghost" size="sm" class="text-danger" @click="requestDeletion">{{ t('deletions.request') }}</UiButton>
      </template>
      <template v-if="ws">
        <p class="text-sm text-muted">{{ ws.organization?.name }} · {{ t('workspace.created', { when: ago(ws.created_at) }) }}</p>
        <p class="mt-1 text-caption text-muted"><bdi class="font-mono break-all" dir="ltr">{{ ws.slug }} · {{ ws.id }}</bdi></p>
      </template>
    </UiPageHeader>

    <UiCard v-if="failed && !ws"><UiErrorState :message="t('states.error.workspace')" :retrying="loading" @retry="load" /></UiCard>
    <HqDetailSkeleton v-else-if="!ws" />

    <template v-else>
      <div class="mb-4 flex flex-col gap-3 empty:hidden">
        <UiAlert v-if="ws.deletion" tone="danger">
          {{ ws.deletion.status === 'scheduled' ? t('deletions.scheduledBanner', { when: ago(ws.deletion.run_after) }) : t('deletions.requestedBanner', { by: ws.deletion.requested_by }) }}
          <template #action><UiButton to="/deletions" size="sm" variant="secondary">{{ t('nav.deletions') }}</UiButton></template>
        </UiAlert>
        <UiAlert v-if="ws.suspended_at" tone="danger">{{ t('actions.suspendedSince', { when: ago(ws.suspended_at), reason: ws.suspended_reason ?? '' }) }}</UiAlert>
      </div>

      <UiTabs id="workspace" v-model="tab" :label="t('states.labels.workspaceTabs')" :tabs="tabs" class="mb-6" />
      <div :id="tabPanelId('workspace', tab)" role="tabpanel" :aria-labelledby="tabDomId('workspace', tab)">
        <WorkspaceBilling v-if="tab === 'billing'" :workspace-id="ws.id" />
        <WorkspaceTimeline v-if="tab === 'timeline'" :workspace-id="ws.id" />
        <WorkspaceDiagnostics v-if="tab === 'diagnostics'" :workspace-id="ws.id" />

        <div v-if="tab === 'summary'" class="flex flex-col gap-4">
          <div class="grid gap-4 lg:grid-cols-2">
            <UiCard :title="t('access.title')">
              <template #actions>
                <UiBadge :tone="ws.support_access.active ? 'warning' : 'neutral'">{{ ws.support_access.active ? t(`access.modes.${ws.support_access.active.mode}`) : t('access.none') }}</UiBadge>
              </template>
              <p class="text-sm text-muted">
                <template v-if="ws.support_access.active">{{ t('access.until', { when: ago(ws.support_access.active.expires_at), by: ws.support_access.active.granted_by ?? '–' }) }}</template>
                <template v-else-if="ws.support_access.pending_request">{{ t('access.pending', { by: ws.support_access.pending_request.requested_by, when: ago(ws.support_access.pending_request.expires_at) }) }}</template>
                <template v-else>{{ t('access.hint') }}</template>
              </p>
              <UiButton v-if="session.can('platform.support.session') && !ask.open" class="mt-3" size="sm" variant="secondary" @click="ask.open = true">{{ t('access.request') }}</UiButton>
              <form v-if="ask.open && !ask.link" class="mt-3 grid gap-3 rounded-control bg-paper p-3" @submit.prevent="askAccess">
                <div class="grid gap-3 sm:grid-cols-2">
                  <UiSelect v-model="ask.duration" :label="t('access.duration')" :options="durations" />
                  <UiSelect v-model="ask.mode" :label="t('access.mode')" :options="modes" />
                </div>
                <UiInput v-model="ask.message" :label="t('access.message')" :hint="t('access.messageHint')" />
                <UiInput v-model="ask.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" />
                <UiAlert v-if="ask.error" tone="danger" live="assertive">{{ ask.error }}</UiAlert>
                <div class="flex flex-wrap justify-end gap-2">
                  <UiButton variant="ghost" size="sm" @click="ask.open = false">{{ t('workspace.cancel') }}</UiButton>
                  <UiButton type="submit" size="sm" :loading="ask.busy" :disabled="ask.reason.trim().length < 3">{{ t('access.create') }}</UiButton>
                </div>
              </form>
              <div v-if="ask.link" class="mt-3 rounded-control bg-paper p-3 text-sm">
                <p>{{ t('access.linkHint') }}</p>
                <code class="mt-2 block text-xs break-all" dir="ltr">{{ ask.link }}</code>
                <UiAlert v-if="ask.error" class="mt-2" tone="danger" live="assertive">{{ ask.error }}</UiAlert>
                <div class="mt-2 flex flex-wrap gap-2"><UiButton size="sm" @click="copyLink"><UiIcon name="copy" :size="16" />{{ t('access.copy') }}</UiButton><UiButton size="sm" variant="ghost" @click="Object.assign(ask, { open: false, link: '', reason: '', message: '', error: '' })">{{ t('access.done') }}</UiButton></div>
              </div>
            </UiCard>
            <NotesPanel subject-type="workspace" :subject-id="ws.id" />
          </div>

          <div class="grid gap-4 lg:grid-cols-3">
            <UiCard :title="t('workspace.checklist')">
              <ul class="flex flex-col gap-2 text-sm">
                <li v-for="c in checklist" :key="c.key" class="flex items-center gap-2">
                  <UiIcon :name="c.done ? 'checkCircle' : 'minus'" :size="16" class="shrink-0" :class="c.done ? 'text-success' : 'text-muted'" />
                  <span :class="c.done ? '' : 'text-muted'">{{ t(`workspace.steps.${c.key}`) }}</span><span class="sr-only">{{ c.done ? t('workspace.done') : t('workspace.todo') }}</span>
                </li>
              </ul>
            </UiCard>
            <UiCard :title="t('workspace.orders')">
              <dl class="grid grid-cols-3 gap-2 text-center">
                <div><dt class="text-caption text-muted">{{ t('workspace.total') }}</dt><dd class="font-display text-h2 font-bold tabular-nums">{{ n(ws.orders.total) }}</dd></div>
                <div><dt class="text-caption text-muted">{{ t('workspace.last30') }}</dt><dd class="font-display text-h2 font-bold tabular-nums">{{ n(ws.orders.last_30d) }}</dd></div>
                <div><dt class="text-caption text-muted">{{ t('states.cod') }}</dt><dd class="font-display text-h2 font-bold tabular-nums">{{ n(ws.orders.cod_30d) }}</dd></div>
              </dl>
              <ul class="mt-3 flex flex-wrap gap-1.5">
                <li v-for="(count, k) in ws.confirmations_30d" :key="k"><UiBadge><bdi>{{ k }} · {{ n(count) }}</bdi></UiBadge></li>
              </ul>
            </UiCard>
            <UiCard :title="t('workspace.inbox')">
              <p class="text-sm">{{ t('workspace.inboxLine', { open: n(ws.inbox?.open), total: n(ws.inbox?.total) }) }}</p>
              <p class="text-caption text-muted">{{ t('workspace.lastMessage', { when: ago(ws.inbox?.last_message_at) }) }}</p>
              <p class="mt-3 text-sm">{{ ws.confirmation?.enabled ? t('workspace.confirmationOn', { template: ws.confirmation?.template_name ?? '' }) : t('workspace.confirmationOff') }}</p>
            </UiCard>
          </div>

          <UiCard :title="t('workspace.numbers')" flush>
            <UiEmptyState v-if="!ws.numbers.length" compact icon="phone" :title="t('workspace.noNumbers')" :body="t('states.empty.numbersBody')" />
            <div v-else class="max-md:p-4">
              <UiTable :caption="t('workspace.numbers')" :columns="numberColumns" :rows="ws.numbers" stack class="md:rounded-none md:border-0">
                <template #cell-number="{ row }"><bdi dir="ltr">{{ row.display_phone_number ?? '–' }}</bdi> <span class="text-caption font-normal text-muted">{{ row.verified_name }} · {{ row.provider }}</span></template>
                <template #cell-status="{ row }"><UiBadge :tone="row.status === 'active' ? 'success' : 'neutral'">{{ row.status }}</UiBadge></template>
                <template #cell-connected_at="{ row }"><span v-if="row.connected_at" :title="ago(row.connected_at)">{{ dateTime(row.connected_at, locale) }}</span><span v-else>{{ t('workspace.notConnected') }}</span></template>
                <template #cell-last_message_at="{ row }">{{ ago(row.last_message_at) }}</template>
                <template #cell-sent_24h="{ row }">
                  <span>{{ n(row.sent_24h) }} <span v-if="row.failed_24h" class="text-danger">· {{ t('workspace.failed', { n: n(row.failed_24h) }) }}</span>
                    <bdi v-for="(c, code) in row.failure_codes_24h" :key="code" class="ms-1 font-mono text-xs text-muted" dir="ltr">{{ code }}×{{ c }}</bdi></span>
                </template>
                <template #cell-webhook_backlog="{ row }"><UiBadge :tone="row.webhook_backlog > 50 ? 'warning' : 'neutral'">{{ n(row.webhook_backlog) }}</UiBadge></template>
                <template #cell-actions="{ row }"><UiButton v-if="row.status === 'active' && session.can('platform.accounts.manage')" size="sm" variant="ghost" @click="disconnect('numbers', row.id, row.display_phone_number ?? row.id)">{{ t('actions.disconnect.short') }}</UiButton></template>
              </UiTable>
            </div>
          </UiCard>

          <UiCard :title="t('workspace.stores')" flush>
            <UiEmptyState v-if="!ws.stores.length" compact icon="store" :title="t('workspace.noStores')" :body="t('states.empty.storesBody')" />
            <div v-else class="max-md:p-4">
              <UiTable :caption="t('workspace.stores')" :columns="storeColumns" :rows="ws.stores" stack class="md:rounded-none md:border-0">
                <template #cell-store="{ row }"><bdi class="break-all" dir="ltr">{{ row.shop_domain }}</bdi> <span class="text-caption font-normal text-muted">{{ row.platform }}</span></template>
                <template #cell-status="{ row }"><UiBadge :tone="row.status === 'active' ? 'success' : 'neutral'">{{ row.status }}</UiBadge></template>
                <template #cell-last_webhook_at="{ row }">{{ ago(row.last_webhook_at) }}</template>
                <template #cell-backfill_status="{ row }">{{ row.backfill_status ?? '–' }}</template>
                <template #cell-problems="{ row }"><span :class="row.errors_7d || row.skipped_7d ? 'text-danger' : 'text-muted'">{{ t('workspace.problems', { e: n(row.errors_7d), s: n(row.skipped_7d), b: n(row.webhook_backlog) }) }}</span></template>
                <template #cell-actions="{ row }"><UiButton v-if="row.status === 'active' && session.can('platform.accounts.manage')" size="sm" variant="ghost" @click="disconnect('stores', row.id, row.shop_domain)">{{ t('actions.disconnect.short') }}</UiButton></template>
              </UiTable>
            </div>
          </UiCard>

          <div class="grid gap-4 lg:grid-cols-2">
            <UiCard :title="t('workspace.features')" :description="t('workspace.featuresHint')">
              <ul class="divide-y divide-line">
                <li v-for="f in ws.features" :key="f.feature" class="flex flex-wrap items-center gap-2 py-2.5 text-sm">
                  <bdi class="min-w-24 font-mono" dir="ltr">{{ f.feature }}</bdi>
                  <UiBadge :tone="f.enabled ? 'success' : 'neutral'">{{ f.enabled ? t('workspace.on') : t('workspace.off') }}</UiBadge>
                  <span class="text-caption text-muted">{{ t(`workspace.source.${f.source}`) }}<template v-if="f.reason"> · “{{ f.reason }}”</template></span>
                  <span v-if="session.can('platform.flags.manage')" class="ms-auto flex flex-wrap gap-1">
                    <UiButton v-if="!f.enabled" size="sm" variant="secondary" @click="change(f, true)">{{ t('workspace.turnOn') }}</UiButton>
                    <UiButton v-if="f.enabled" size="sm" variant="secondary" @click="change(f, false)">{{ t('workspace.turnOff') }}</UiButton>
                    <UiButton v-if="f.source === 'override'" size="sm" variant="ghost" @click="change(f, null)">{{ t('workspace.useDefault') }}</UiButton>
                  </span>
                </li>
              </ul>
              <form v-if="editing" class="mt-3 rounded-control bg-paper p-3" @submit.prevent="save">
                <p class="text-sm font-medium">{{ t(editing.to === null ? 'workspace.confirmDefault' : editing.to ? 'workspace.confirmOn' : 'workspace.confirmOff', { feature: editing.flag.feature }) }}</p>
                <div class="mt-2"><UiInput v-model="reason" :label="t('workspace.reason')" :hint="t('workspace.reasonHint')" /></div>
                <UiAlert v-if="notice" class="mt-2" tone="danger" live="assertive">{{ notice }}</UiAlert>
                <div class="mt-3 flex flex-wrap gap-2"><UiButton type="submit" :loading="saving" :disabled="reason.trim().length < 3">{{ t('workspace.apply') }}</UiButton><UiButton variant="ghost" @click="editing = null">{{ t('workspace.cancel') }}</UiButton></div>
              </form>
            </UiCard>
            <UiCard :title="t('workspace.membersTitle')">
              <ul class="divide-y divide-line">
                <li v-for="m in ws.members" :key="m.user_id" class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2.5 text-sm">
                  <NuxtLink v-if="session.can('platform.users.view')" :to="`/users/${m.user_id}`" class="font-semibold text-indigo hover:underline">{{ m.name }}</NuxtLink>
                  <span v-else class="font-semibold">{{ m.name }}</span>
                  <bdi class="break-all text-muted" dir="ltr">{{ m.email }}</bdi>
                  <UiBadge>{{ m.role }}</UiBadge>
                  <UiBadge v-if="!m.two_factor" tone="warning">{{ t('workspace.no2fa') }}</UiBadge>
                </li>
              </ul>
            </UiCard>
          </div>
          <LimitsCard :workspace-id="ws.id" :organization="ws.organization" />
        </div>
      </div>
    </template>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </UiPage>
</template>
