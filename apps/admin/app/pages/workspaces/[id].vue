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
const editing = ref<{ flag: Flag; to: boolean | null } | null>(null)
const reason = ref('')
const saving = ref(false)
const notice = ref<string | null>(null)
type Tab = 'summary' | 'timeline' | 'diagnostics'
const tab = ref<Tab>('summary')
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
const replayed = ref<string | null>(null)
function replay() {
  dialog.value = {
    title: t('health.replay'),
    description: t('health.replayHint'),
    run: async ({ reason }) => {
      const res = await adminCall(() => api.POST('/admin/workspaces/{workspace}/webhooks/replay', { params: { path: { workspace: id.value } }, body: { source: 'all', reason } }))
      replayed.value = t('health.replayDone', { w: res.data.whatsapp, c: res.data.commerce })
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
  await navigator.clipboard.writeText(ask.link)
  ask.error = ''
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
const tabs = computed<Tab[]>(() => (session.can('platform.diagnostics.view') ? ['summary', 'timeline', 'diagnostics'] : ['summary', 'timeline']))

async function load() {
  try {
    ws.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}', { params: { path: { workspace: id.value } } }))).data
  } catch {
    failed.value = true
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
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <NuxtLink to="/workspaces" class="text-sm text-indigo-strong hover:underline">← {{ t('nav.workspaces') }}</NuxtLink>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <UiSpinner v-if="!ws && !failed" class="mt-8" />

    <template v-if="ws">
      <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="font-display text-3xl font-bold">{{ ws.name }}</h1>
        <UiBadge v-if="ws.lab" tone="warning">LAB</UiBadge>
        <UiBadge v-if="ws.suspended_at" tone="danger">{{ t('actions.suspended') }}</UiBadge>
        <span class="text-sm text-muted" dir="ltr">{{ ws.slug }} · {{ ws.id }}</span>
        <span class="ms-auto flex gap-2">
          <template v-if="session.can('platform.accounts.suspend')">
            <UiButton v-if="!ws.suspended_at" variant="danger" size="sm" @click="workspaceAction('suspend')">{{ t('actions.workspace.suspend') }}</UiButton>
            <UiButton v-else-if="ws.deletion?.status !== 'scheduled'" variant="secondary" size="sm" @click="workspaceAction('reactivate')">{{ t('actions.workspace.reactivate') }}</UiButton>
          </template>
          <UiButton v-if="session.can('platform.maintenance.manage')" variant="ghost" size="sm" @click="replay">{{ t('health.replay') }}</UiButton>
          <UiButton v-if="session.can('platform.deletions.request') && !ws.deletion" variant="ghost" size="sm" class="text-danger" @click="requestDeletion">{{ t('deletions.request') }}</UiButton>
        </span>
      </div>
      <p v-if="replayed" role="status" class="mt-3 text-sm text-success">{{ replayed }}</p>
      <p v-if="ws.deletion" role="status" class="mt-3 rounded-xl bg-danger-bg px-4 py-2 text-sm font-semibold text-danger">
        {{ ws.deletion.status === 'scheduled' ? t('deletions.scheduledBanner', { when: ago(ws.deletion.run_after) }) : t('deletions.requestedBanner', { by: ws.deletion.requested_by }) }}
        <NuxtLink to="/deletions" class="ms-2 underline">{{ t('nav.deletions') }}</NuxtLink>
      </p>
      <p v-if="ws.suspended_at" role="status" class="mt-3 rounded-xl bg-danger-bg px-4 py-2 text-sm text-danger">{{ t('actions.suspendedSince', { when: ago(ws.suspended_at), reason: ws.suspended_reason ?? '' }) }}</p>
      <p class="mt-1 text-sm text-muted">{{ ws.organization?.name }} · {{ t('workspace.created', { when: ago(ws.created_at) }) }}</p>

      <div class="mt-6 flex gap-4 border-b border-line text-sm" role="tablist">
        <button
v-for="k in tabs" :key="k" type="button" role="tab" :aria-selected="tab === k"
          class="-mb-px border-b-2 px-1 py-2" :class="tab === k ? 'border-indigo font-semibold' : 'border-transparent text-muted'" @click="tab = k">{{ t(`workspace.tabs.${k}`) }}</button>
      </div>
      <div v-if="tab === 'timeline'" class="mt-6"><WorkspaceTimeline :workspace-id="ws.id" /></div>
      <div v-if="tab === 'diagnostics'" class="mt-6"><WorkspaceDiagnostics :workspace-id="ws.id" /></div>

      <template v-if="tab === 'summary'">
      <div class="mt-6 grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-line bg-white p-5">
          <div class="flex items-center gap-2">
            <h2 class="font-display text-lg font-bold">{{ t('access.title') }}</h2>
            <UiBadge :tone="ws.support_access.active ? 'warning' : 'neutral'">{{ ws.support_access.active ? t(`access.modes.${ws.support_access.active.mode}`) : t('access.none') }}</UiBadge>
          </div>
          <p class="mt-2 text-sm text-muted">
            <template v-if="ws.support_access.active">{{ t('access.until', { when: ago(ws.support_access.active.expires_at), by: ws.support_access.active.granted_by ?? '–' }) }}</template>
            <template v-else-if="ws.support_access.pending_request">{{ t('access.pending', { by: ws.support_access.pending_request.requested_by, when: ago(ws.support_access.pending_request.expires_at) }) }}</template>
            <template v-else>{{ t('access.hint') }}</template>
          </p>
          <UiButton v-if="session.can('platform.support.session') && !ask.open" class="mt-3" size="sm" variant="secondary" @click="ask.open = true">{{ t('access.request') }}</UiButton>
          <form v-if="ask.open && !ask.link" class="mt-3 grid gap-2 rounded-xl bg-paper p-3 text-sm" @submit.prevent="askAccess">
            <label class="flex flex-col gap-1 font-semibold">{{ t('access.duration') }}
              <select v-model="ask.duration" class="rounded-lg border border-line bg-white px-2 py-1 font-normal"><option v-for="d in (['1h', '24h', '7d'] as const)" :key="d" :value="d">{{ t(`access.durations.${d}`) }}</option></select>
            </label>
            <label class="flex flex-col gap-1 font-semibold">{{ t('access.mode') }}
              <select v-model="ask.mode" class="rounded-lg border border-line bg-white px-2 py-1 font-normal"><option v-for="m in (['view', 'act'] as const)" :key="m" :value="m">{{ t(`access.modes.${m}`) }}</option></select>
            </label>
            <UiInput v-model="ask.message" :label="t('access.message')" :hint="t('access.messageHint')" />
            <UiInput v-model="ask.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" />
            <p v-if="ask.error" role="alert" class="text-danger">{{ ask.error }}</p>
            <div class="flex justify-end gap-2">
              <UiButton variant="ghost" size="sm" @click="ask.open = false">{{ t('workspace.cancel') }}</UiButton>
              <UiButton type="submit" size="sm" :loading="ask.busy" :disabled="ask.reason.trim().length < 3">{{ t('access.create') }}</UiButton>
            </div>
          </form>
          <div v-if="ask.link" class="mt-3 rounded-xl bg-paper p-3 text-sm">
            <p>{{ t('access.linkHint') }}</p>
            <code class="mt-2 block break-all text-xs" dir="ltr">{{ ask.link }}</code>
            <div class="mt-2 flex gap-2"><UiButton size="sm" @click="copyLink">{{ t('access.copy') }}</UiButton><UiButton size="sm" variant="ghost" @click="Object.assign(ask, { open: false, link: '', reason: '', message: '' })">{{ t('access.done') }}</UiButton></div>
          </div>
        </section>
        <NotesPanel subject-type="workspace" :subject-id="ws.id" />
      </div>
      <div class="mt-4 grid gap-4 lg:grid-cols-3">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('workspace.checklist') }}</h2>
          <ul class="mt-3 flex flex-col gap-1.5 text-sm">
            <li v-for="c in checklist" :key="c.key" class="flex items-center gap-2">
              <span :class="c.done ? 'text-success' : 'text-muted'" aria-hidden="true">{{ c.done ? '✓' : '○' }}</span>
              <span>{{ t(`workspace.steps.${c.key}`) }}</span><span class="sr-only">{{ c.done ? t('workspace.done') : t('workspace.todo') }}</span>
            </li>
          </ul>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('workspace.orders') }}</h2>
          <dl class="mt-3 grid grid-cols-3 gap-2 text-center">
            <div><dt class="text-xs text-muted">{{ t('workspace.total') }}</dt><dd class="font-display text-xl font-bold">{{ ws.orders.total }}</dd></div>
            <div><dt class="text-xs text-muted">{{ t('workspace.last30') }}</dt><dd class="font-display text-xl font-bold">{{ ws.orders.last_30d }}</dd></div>
            <div><dt class="text-xs text-muted">COD</dt><dd class="font-display text-xl font-bold">{{ ws.orders.cod_30d }}</dd></div>
          </dl>
          <ul class="mt-3 flex flex-wrap gap-1.5 text-xs">
            <li v-for="(n, k) in ws.confirmations_30d" :key="k"><UiBadge>{{ k }} · {{ n }}</UiBadge></li>
          </ul>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('workspace.inbox') }}</h2>
          <p class="mt-3 text-sm">{{ t('workspace.inboxLine', { open: ws.inbox?.open ?? 0, total: ws.inbox?.total ?? 0 }) }}</p>
          <p class="text-xs text-muted">{{ t('workspace.lastMessage', { when: ago(ws.inbox?.last_message_at) }) }}</p>
          <p class="mt-3 text-sm">{{ ws.confirmation?.enabled ? t('workspace.confirmationOn', { template: ws.confirmation?.template_name ?? '' }) : t('workspace.confirmationOff') }}</p>
        </section>
      </div>

      <section class="mt-4 rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t('workspace.numbers') }}</h2>
        <p v-if="!ws.numbers.length" class="mt-2 text-sm text-muted">{{ t('workspace.noNumbers') }}</p>
        <div v-else class="overflow-x-auto"><table class="mt-3 w-full min-w-[44rem] text-sm">
          <thead class="text-muted"><tr><th class="py-1 text-start">{{ t('workspace.number') }}</th><th class="text-start">{{ t('workspace.status') }}</th><th class="text-start">{{ t('workspace.connected') }}</th><th class="text-start">{{ t('workspace.last') }}</th><th class="text-start">{{ t('workspace.sent24') }}</th><th class="text-start">{{ t('workspace.backlog') }}</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="n in ws.numbers" :key="n.id">
              <td class="py-2"><span dir="ltr">{{ n.display_phone_number ?? '–' }}</span> <span class="text-xs text-muted">{{ n.verified_name }} · {{ n.provider }}</span></td>
              <td><UiBadge :tone="n.status === 'active' ? 'success' : 'neutral'">{{ n.status }}</UiBadge></td>
              <td class="whitespace-nowrap text-muted"><span v-if="n.connected_at" :title="ago(n.connected_at)">{{ dateTime(n.connected_at, locale) }}</span><span v-else>{{ t('workspace.notConnected') }}</span></td>
              <td class="text-muted">{{ ago(n.last_message_at) }}</td>
              <td>
                {{ n.sent_24h }} <span v-if="n.failed_24h" class="text-danger">· {{ t('workspace.failed', { n: n.failed_24h }) }}</span>
                <span v-for="(c, code) in n.failure_codes_24h" :key="code" class="ms-1 font-mono text-xs text-muted" dir="ltr">{{ code }}×{{ c }}</span>
              </td>
              <td><UiBadge :tone="n.webhook_backlog > 50 ? 'warning' : 'neutral'">{{ n.webhook_backlog }}</UiBadge></td>
              <td class="text-end"><UiButton v-if="n.status === 'active' && session.can('platform.accounts.manage')" size="sm" variant="ghost" @click="disconnect('numbers', n.id, n.display_phone_number ?? n.id)">{{ t('actions.disconnect.short') }}</UiButton></td>
            </tr>
          </tbody>
        </table></div>
      </section>

      <section class="mt-4 rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t('workspace.stores') }}</h2>
        <p v-if="!ws.stores.length" class="mt-2 text-sm text-muted">{{ t('workspace.noStores') }}</p>
        <table v-else class="mt-3 w-full text-sm">
          <thead class="text-muted"><tr><th class="py-1 text-start">{{ t('workspace.store') }}</th><th class="text-start">{{ t('workspace.status') }}</th><th class="text-start">{{ t('workspace.lastWebhook') }}</th><th class="text-start">{{ t('workspace.backfill') }}</th><th class="text-start">{{ t('workspace.problems7') }}</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="s in ws.stores" :key="s.id">
              <td class="py-2"><span dir="ltr">{{ s.shop_domain }}</span> <span class="text-xs text-muted">{{ s.platform }}</span></td>
              <td><UiBadge :tone="s.status === 'active' ? 'success' : 'neutral'">{{ s.status }}</UiBadge></td>
              <td class="text-muted">{{ ago(s.last_webhook_at) }}</td>
              <td>{{ s.backfill_status ?? '–' }}</td>
              <td :class="s.errors_7d || s.skipped_7d ? 'text-danger' : 'text-muted'">{{ t('workspace.problems', { e: s.errors_7d, s: s.skipped_7d, b: s.webhook_backlog }) }}</td>
              <td class="text-end"><UiButton v-if="s.status === 'active' && session.can('platform.accounts.manage')" size="sm" variant="ghost" @click="disconnect('stores', s.id, s.shop_domain)">{{ t('actions.disconnect.short') }}</UiButton></td>
            </tr>
          </tbody>
        </table>
      </section>

      <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('workspace.features') }}</h2>
          <p class="text-xs text-muted">{{ t('workspace.featuresHint') }}</p>
          <ul class="mt-3 divide-y divide-line">
            <li v-for="f in ws.features" :key="f.feature" class="flex flex-wrap items-center gap-2 py-2 text-sm">
              <span class="w-24 font-mono" dir="ltr">{{ f.feature }}</span>
              <UiBadge :tone="f.enabled ? 'success' : 'neutral'">{{ f.enabled ? t('workspace.on') : t('workspace.off') }}</UiBadge>
              <span class="text-xs text-muted">{{ t(`workspace.source.${f.source}`) }}<template v-if="f.reason"> · “{{ f.reason }}”</template></span>
              <span v-if="session.can('platform.flags.manage')" class="ms-auto flex gap-1">
                <UiButton v-if="!f.enabled" size="sm" variant="secondary" @click="change(f, true)">{{ t('workspace.turnOn') }}</UiButton>
                <UiButton v-if="f.enabled" size="sm" variant="secondary" @click="change(f, false)">{{ t('workspace.turnOff') }}</UiButton>
                <UiButton v-if="f.source === 'override'" size="sm" variant="ghost" @click="change(f, null)">{{ t('workspace.useDefault') }}</UiButton>
              </span>
            </li>
          </ul>
          <form v-if="editing" class="mt-3 rounded-xl bg-paper p-3" @submit.prevent="save">
            <p class="text-sm font-medium">{{ t(editing.to === null ? 'workspace.confirmDefault' : editing.to ? 'workspace.confirmOn' : 'workspace.confirmOff', { feature: editing.flag.feature }) }}</p>
            <div class="mt-2"><UiInput v-model="reason" :label="t('workspace.reason')" :hint="t('workspace.reasonHint')" /></div>
            <p v-if="notice" role="alert" class="mt-2 text-sm text-danger">{{ notice }}</p>
            <div class="mt-2 flex gap-2"><UiButton type="submit" :loading="saving" :disabled="reason.trim().length < 3">{{ t('workspace.apply') }}</UiButton><UiButton variant="ghost" @click="editing = null">{{ t('workspace.cancel') }}</UiButton></div>
          </form>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('workspace.membersTitle') }}</h2>
          <ul class="mt-3 divide-y divide-line">
            <li v-for="m in ws.members" :key="m.user_id" class="flex flex-wrap items-center gap-2 py-2 text-sm">
              <NuxtLink v-if="session.can('platform.users.view')" :to="`/users/${m.user_id}`" class="font-medium text-indigo-strong hover:underline">{{ m.name }}</NuxtLink>
              <span v-else class="font-medium">{{ m.name }}</span>
              <span class="text-muted" dir="ltr">{{ m.email }}</span>
              <UiBadge>{{ m.role }}</UiBadge>
              <UiBadge v-if="!m.two_factor" tone="warning">{{ t('workspace.no2fa') }}</UiBadge>
            </li>
          </ul>
        </section>
      </div>
      <LimitsCard class="mt-4" :workspace-id="ws.id" :organization="ws.organization" />
      </template>
    </template>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
