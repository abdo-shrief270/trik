<script setup lang="ts">
import type { components } from '~/types/api'
import type { ActionRequest } from '~/components/ActionDialog.vue'

/** One workspace (H3 to H5, H25 to H29): its header with the account actions, and a tab per job. Account details, counts and statuses only: never a message or a customer. */
type Workspace = components['schemas']['AdminWorkspace']

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useAdminSession()
const { when, day } = useWhen()
const id = computed(() => String(route.params.id))
const ws = ref<Workspace | null>(null)
// after `ws`: the title is read at once, and reading `ws` before its declaration crashed the page
useHead({ title: () => `${ws.value?.name ?? t('nav.workspaces')} · Trik HQ` })
const failed = ref(false)
const loading = ref(false)
const toast = useToast()

const TABS = ['summary', 'start', 'members', 'channels', 'billing', 'features', 'support', 'audit', 'timeline'] as const
type Tab = typeof TABS[number]
// `?tab=billing` opens a tab directly (links from Codes, Features and the desk); the old "diagnostics" is part of Channels now
const tab = computed<string>({
  get: () => { const q = String(route.query.tab ?? ''); return q === 'diagnostics' ? 'channels' : (TABS as readonly string[]).includes(q) ? q : 'summary' },
  set: (v) => router.replace({ query: v === 'summary' ? {} : { tab: v } }),
})
const go = (v: Tab) => (tab.value = v)
const tabs = computed(() => TABS.map((k) => ({ id: k, label: t(`workspace.tabs.${k}`) })))

const api = useAdminApi()
async function load() {
  loading.value = true
  failed.value = false
  try {
    ws.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}', { params: { path: { workspace: id.value } } }))).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
/** Reads it again quietly, after something beside it changed. */
async function refresh() {
  try { ws.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}', { params: { path: { workspace: id.value } } }), false, true)).data } catch { /* what is on screen stays */ }
}
useLive(['workspaces', 'channels', 'billing', 'features', 'deletions'], refresh, { gap: 5_000 })

const owner = computed(() => ws.value?.members.find((m) => m.role === 'owner'))
const dialog = ref<ActionRequest | null>(null)
const { num } = useWhen()
function workspaceAction(action: 'suspend' | 'reactivate') {
  const w = ws.value!
  dialog.value = {
    title: t(action === 'suspend' ? 'actions.workspace.suspendTitle' : 'actions.workspace.reactivate', { name: w.name }),
    submit: t(`actions.workspace.${action}`),
    description: t(`actions.workspace.${action}Hint`),
    danger: action === 'suspend',
    impact: action === 'suspend' ? [{ n: num(w.inbox?.open), label: t('actions.impact.conversations') }, { n: num(w.members.length), label: t('actions.impact.members') }] : undefined,
    fields: action === 'suspend' ? { confirmText: w.name } : undefined,
    run: async ({ reason }) => {
      const path = { params: { path: { workspace: w.id } }, body: { reason } }
      ws.value = (await adminCall(() => (action === 'suspend' ? api.POST('/admin/workspaces/{workspace}/suspend', path) : api.POST('/admin/workspaces/{workspace}/reactivate', path)))).data
    },
  }
}
function replay() {
  const w = ws.value!
  dialog.value = {
    title: t('health.replay'),
    target: w.name,
    description: t('health.replayHint'),
    run: async ({ reason }) => {
      const res = await adminCall(() => api.POST('/admin/workspaces/{workspace}/webhooks/replay', { params: { path: { workspace: w.id } }, body: { source: 'all', reason } }))
      toast.success(t('health.replayDone', { w: res.data.whatsapp, c: res.data.commerce }))
      await refresh()
    },
  }
}
function requestDeletion() {
  const { id: workspace, name } = ws.value!
  dialog.value = {
    title: t('deletions.request'),
    target: name,
    description: t('deletions.requestHint', { name }),
    danger: true,
    fields: { confirmText: name },
    run: async ({ reason }) => {
      await adminCall(() => api.POST('/admin/workspaces/{workspace}/deletion', { params: { path: { workspace } }, body: { reason, confirm_name: name } }))
      await refresh()
    },
  }
}
function disconnect(kind: 'numbers' | 'stores', target: string, label: string) {
  const w = ws.value!
  dialog.value = {
    title: t(`actions.disconnect.${kind}`),
    target: w.name,
    description: t(`actions.disconnect.${kind}Hint`, { name: label }),
    danger: true,
    run: async ({ reason }) => {
      const args = { params: { path: { workspace: w.id, id: target } }, body: { reason } }
      ws.value = (await adminCall(() => (kind === 'numbers'
        ? api.POST('/admin/workspaces/{workspace}/numbers/{id}/disconnect', args)
        : api.POST('/admin/workspaces/{workspace}/stores/{id}/disconnect', args)))).data
    },
  }
}
const maySuspend = computed(() => session.can('platform.accounts.suspend'))
const mayReplay = computed(() => session.can('platform.maintenance.manage'))
const mayDelete = computed(() => session.can('platform.deletions.request') && !!ws.value && !ws.value.deletion)
const mayAsk = computed(() => session.can('platform.support.session'))
const asking = ref(false)
// on a phone the tabs scroll: keep the open one in sight (a link can open the last of them)
watch(tab, () => nextTick(() => document.getElementById(tabDomId('workspace', tab.value))?.scrollIntoView({ block: 'nearest', inline: 'nearest' })), { flush: 'post' })
onMounted(() => nextTick(() => document.getElementById(tabDomId('workspace', tab.value))?.scrollIntoView({ block: 'nearest', inline: 'nearest' })))
</script>

<template>
  <UiFrame flush>
    <template #topbar>
      <UiButton icon="arrowStart" :label="t('nav.workspaces')" variant="ghost" size="sm" to="/workspaces" class="max-md:-ms-1.5" />
      <UiAvatar v-if="ws" :id="ws.id" :name="ws.name" square size="md" class="max-md:hidden" />
      <div class="min-w-0 flex-1">
        <h1 class="flex flex-wrap items-center gap-x-2 gap-y-1 font-display text-h2 font-bold"><bdi class="min-w-0 break-words">{{ ws?.name ?? t('nav.workspaces') }}</bdi>
          <template v-if="ws"><UiChip v-if="ws.lab" tone="warn">{{ t('states.lab') }}</UiChip><UiChip v-if="ws.suspended_at" tone="bad">{{ t('actions.suspended') }}</UiChip></template>
        </h1>
        <p v-if="ws" class="truncate text-caption text-muted">{{ [ws.organization?.name, t('workspace.joined', { when: day(ws.created_at) }), owner ? t('workspace.ownerIs', { name: owner.name }) : null].filter(Boolean).join(' · ') }}</p>
      </div>
      <template v-if="ws">
        <UiButton v-if="mayAsk" size="sm" variant="secondary" class="max-md:hidden" @click="asking = true"><UiIcon name="lock" :size="14" />{{ t('access.request') }}</UiButton>
        <template v-if="maySuspend">
          <UiButton v-if="!ws.suspended_at" size="sm" variant="danger-quiet" class="max-md:hidden" data-suspend @click="workspaceAction('suspend')">{{ t('actions.suspendShort') }}</UiButton>
          <UiButton v-else-if="ws.deletion?.status !== 'scheduled'" size="sm" variant="secondary" class="max-md:hidden" @click="workspaceAction('reactivate')">{{ t('actions.reactivateShort') }}</UiButton>
        </template>
        <UiMenu v-if="mayAsk || maySuspend || mayReplay || mayDelete" :label="t('states.actions')" placement="end" :class="mayReplay || mayDelete ? '' : 'md:hidden'">
          <template #trigger="{ toggle, attrs }"><UiButton icon="more" :label="t('states.actions')" size="sm" variant="ghost" v-bind="attrs" @click="toggle" /></template>
          <template #default="{ close }">
            <UiMenuItem v-if="mayAsk" icon="lock" class="md:hidden" @click="close(); asking = true">{{ t('access.request') }}</UiMenuItem>
            <UiMenuItem v-if="mayReplay" icon="refresh" @click="close(); replay()">{{ t('health.replay') }}</UiMenuItem>
            <template v-if="maySuspend">
              <UiMenuItem v-if="!ws.suspended_at" icon="ban" tone="danger" class="md:hidden" data-suspend @click="close(); workspaceAction('suspend')">{{ t('actions.workspace.suspend') }}</UiMenuItem>
              <UiMenuItem v-else-if="ws.deletion?.status !== 'scheduled'" icon="undo" class="md:hidden" @click="close(); workspaceAction('reactivate')">{{ t('actions.workspace.reactivate') }}</UiMenuItem>
            </template>
            <UiMenuItem v-if="mayDelete" icon="trash" tone="danger" @click="close(); requestDeletion()">{{ t('deletions.request') }}</UiMenuItem>
          </template>
        </UiMenu>
      </template>
    </template>

    <div class="shrink-0 px-gutter pt-1"><UiTabs id="workspace" v-model="tab" :label="t('states.labels.workspaceTabs')" :tabs="tabs" /></div>
    <UiErrorState v-if="failed && !ws" :message="t('states.error.workspace')" :retrying="loading" @retry="load" />
    <div v-else-if="!ws" class="px-gutter py-5"><HqDetailSkeleton /></div>
    <template v-else>
      <HqStrip v-if="ws.deletion" tone="danger" icon="trash">
        {{ ws.deletion.status === 'scheduled' ? t('deletions.scheduledBanner', { when: when(ws.deletion.run_after) }) : t('deletions.requestedBanner', { by: ws.deletion.requested_by }) }}
        <template v-if="session.can('platform.deletions.request')" #action><UiButton to="/deletions" size="sm" variant="secondary">{{ t('nav.deletions') }}</UiButton></template>
      </HqStrip>
      <HqStrip v-if="ws.suspended_at" tone="danger"><strong class="font-semibold">{{ t('actions.suspended') }}</strong> · {{ t('actions.suspendedSince', { when: when(ws.suspended_at), reason: ws.suspended_reason ?? '' }) }}</HqStrip>

      <div :id="tabPanelId('workspace', tab)" role="tabpanel" :aria-labelledby="tabDomId('workspace', tab)" class="flex min-h-0 flex-1 flex-col">
        <WsSummary v-if="tab === 'summary'" :ws="ws" @go="go" />
        <WsStart v-else-if="tab === 'start'" :key="ws.id" :ws="ws" @go="go" @changed="refresh" />
        <WsMembers v-else-if="tab === 'members'" :ws="ws" />
        <WsChannels v-else-if="tab === 'channels'" :ws="ws" @disconnect="disconnect" @replay="replay" @go="go" />
        <WorkspaceBilling v-else-if="tab === 'billing'" :workspace-id="ws.id" :workspace-name="ws.name" />
        <WsFeatures v-else-if="tab === 'features'" :ws="ws" @changed="refresh" />
        <WsSupport v-else-if="tab === 'support'" :ws="ws" @changed="refresh" />
        <WsAudit v-else-if="tab === 'audit'" :ws="ws" />
        <WorkspaceTimeline v-else :ws="ws" />
      </div>
    </template>

    <UiSheet v-model="asking" :title="t('access.requestTo', { name: ws?.name ?? '' })" desktop="modal">
      <p class="mb-3 text-muted">{{ t('access.hint') }}</p>
      <AccessForm v-if="asking && ws" :workspace-id="ws.id" @done="refresh" />
    </UiSheet>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" @stale="refresh" />
  </UiFrame>
</template>
