<script setup lang="ts">
import type { TableColumn } from '../../ui/components/UiTable.vue'
import type { components } from '~/types/api'

/**
 * S27, "Let Trik support see this workspace" (#428, ADR 0013 §6.1). The seller chooses how long and what support may do,
 * and can revoke it any time. A link from Trik support (`?support_request=…`) opens it with their request filled in.
 * Only for people who manage the team.
 */
type Access = components['schemas']['SupportAccess']
type Mode = 'view' | 'act'
type Duration = '1h' | '24h' | '7d'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()

// the link names its workspace: switch to it (only one of the seller's own) before anything loads
const session = useSessionStore()
const linked = typeof route.query.workspace === 'string' ? route.query.workspace : null
if (linked && linked !== session.workspaceId && session.workspaces.some((w) => w.id === linked)) session.selectWorkspace(linked)

const access = ref<Access | null>(null)
const mode = ref<Mode>('view')
const duration = ref<Duration>('1h')
const token = ref<string | null>(typeof route.query.support_request === 'string' ? route.query.support_request : null)
const asked = ref<{ requested_by: string; message: string | null } | null>(null)
const busy = ref(false)
const open = ref(false)

const when = (iso?: string | null) => formatDateTime(iso, locale.value)

async function load() {
  access.value = (await call(useApi().GET('/workspace/support-access', { params: { ...inWorkspace() } }))).data
}

onMounted(async () => {
  try {
    await load()
    if (token.value) {
      // a request from Trik support: open the screen with what they asked for
      const r = (await call(useApi().GET('/workspace/support-access/requests/{token}', { params: { ...inWorkspace(), path: { token: token.value } } }))).data
      mode.value = r.mode
      duration.value = r.duration
      asked.value = { requested_by: r.requested_by, message: r.message }
      open.value = true
    }
  } catch (e) {
    if (token.value) {
      token.value = null
      toast.error(t(e instanceof ApiError && e.code === 'support-request-expired' ? 'supportAccess.expired' : 'errors.generic'))
    }
  }
})

function forget() {
  token.value = null
  asked.value = null
  const { support_request: _s, workspace: _w, ...rest } = route.query
  void router.replace({ query: rest })
}

async function allow() {
  busy.value = true
  try {
    access.value = (await call(useApi().POST('/workspace/support-access', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() } },
      body: { mode: mode.value, duration: duration.value, ...(token.value ? { request: token.value } : {}) },
    }))).data
    toast.success(t('supportAccess.granted'))
    open.value = false
    forget()
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.code === 'support-request-expired' ? 'supportAccess.expired' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    busy.value = false
  }
}

async function revoke() {
  busy.value = true
  try {
    access.value = (await call(useApi().DELETE('/workspace/support-access', { params: { ...inWorkspace() } }))).data
    toast.success(t('supportAccess.revoked'))
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    busy.value = false
  }
}

const durations = computed(() => (['1h', '24h', '7d'] as const).map((d) => ({ value: d, label: t(`supportAccess.durations.${d}`) })))
const modes = computed(() => (['view', 'act'] as const).map((m) => ({ value: m, label: t(`supportAccess.modes.${m}`), hint: t(`supportAccess.${m}Hint`) })))
const columns = computed<TableColumn[]>(() => [{ id: 'mode', label: t('privacyPage.access'), primary: true }, { id: 'by', label: t('privacyPage.allowedBy') }, { id: 'from', label: t('privacyPage.allowedAt') }, { id: 'ended', label: t('privacyPage.ended') }])
const ended = (g: Access['history'][number]) => (g.revoked_at ? t('privacyPage.revokedAt', { when: when(g.revoked_at) }) : when(g.expires_at))
</script>

<template>
  <SettingsCard id="support" :title="t('privacyPage.support')">
    <template #actions><UiChip :tone="access?.active ? 'warn' : 'mute'">{{ access?.active ? t(`supportAccess.modes.${access.active.mode}`) : t('supportAccess.off') }}</UiChip></template>
    <SettingsRow :label="t(access?.active ? 'privacyPage.canSee' : 'privacyPage.cantSee')" :hint="access?.active ? t('supportAccess.until', { when: when(access.active.expires_at) }) : t('supportAccess.sub')" auto>
      <UiButton v-if="access?.active" size="sm" variant="danger-quiet" :loading="busy" @click="revoke">{{ t('supportAccess.revoke') }}</UiButton>
      <UiButton v-else size="sm" variant="secondary" @click="open = true">{{ t('supportAccess.allow') }}</UiButton>
    </SettingsRow>
    <UiTable v-if="access?.history.length" class="border-0" :caption="t('privacyPage.support')" :columns="columns" :rows="access.history" stack :stack-below="520">
      <template #cell-mode="{ row }"><span class="font-medium">{{ t(`supportAccess.modes.${row.mode}`) }}</span></template>
      <template #cell-by="{ row }"><bdi>{{ row.granted_by ?? '—' }}</bdi></template>
      <template #cell-from="{ row }">{{ when(row.granted_at) }}</template>
      <template #cell-ended="{ row }">{{ ended(row) }}</template>
    </UiTable>

    <UiModal v-model="open" size="sm" :title="t('supportAccess.modalTitle')" @update:model-value="(v: boolean) => !v && forget()">
      <div class="flex flex-col gap-4">
        <div v-if="asked" class="rounded-control bg-surface-sunken p-3">
          <p>{{ t('supportAccess.askedBy', { name: asked.requested_by }) }}</p>
          <p v-if="asked.message" class="mt-1 font-medium" dir="auto">“{{ asked.message }}”</p>
        </div>
        <div><p class="mb-1.5 text-caption font-medium">{{ t('supportAccess.duration') }}</p><UiSegmented v-model="duration" :label="t('supportAccess.duration')" :options="durations" /></div>
        <div><p class="mb-1.5 text-caption font-medium">{{ t('supportAccess.mode') }}</p><SettingsChoice v-model="mode" :label="t('supportAccess.mode')" :options="modes" /></div>
        <p class="text-caption text-muted">{{ t('supportAccess.explain') }}</p>
        <p class="text-caption text-muted">{{ t('supportAccess.never') }}</p>
      </div>
      <template #footer>
        <UiButton variant="secondary" @click="open = false">{{ t('supportAccess.notNow') }}</UiButton>
        <UiButton :loading="busy" @click="allow">{{ t('supportAccess.confirm') }}</UiButton>
      </template>
    </UiModal>
  </SettingsCard>
</template>
