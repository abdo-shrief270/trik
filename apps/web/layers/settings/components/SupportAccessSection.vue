<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * "Let Trik support see this workspace" (#428, ADR 0013 §6.1). The seller chooses how long and what support may do,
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

const when = (iso?: string | null) => (iso ? new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso)) : '')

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
const modes = computed(() => (['view', 'act'] as const).map((m) => ({ value: m, label: t(`supportAccess.modes.${m}`) })))
</script>

<template>
  <section class="mt-6 rounded-2xl border border-line bg-white p-6" aria-labelledby="support-access">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div class="max-w-lg">
        <h2 id="support-access" class="flex items-center gap-2 text-lg font-bold">
          {{ t('supportAccess.title') }}
          <UiBadge :tone="access?.active ? 'warning' : 'neutral'">{{ access?.active ? t(`supportAccess.modes.${access.active.mode}`) : t('supportAccess.off') }}</UiBadge>
        </h2>
        <p class="mt-1 text-[15px] text-muted">
          {{ access?.active ? t('supportAccess.until', { when: when(access.active.expires_at) }) : t('supportAccess.sub') }}
        </p>
      </div>
      <div class="flex gap-2">
        <UiButton v-if="access?.active" variant="danger" :loading="busy" @click="revoke">{{ t('supportAccess.revoke') }}</UiButton>
        <UiButton v-else variant="secondary" @click="open = true">{{ t('supportAccess.allow') }}</UiButton>
      </div>
    </div>

    <ul v-if="access?.history.length" class="mt-4 divide-y divide-line text-sm text-muted">
      <li v-for="g in access.history.slice(0, 5)" :key="g.id" class="py-2">
        {{ t('supportAccess.historyRow', { mode: t(`supportAccess.modes.${g.mode}`), by: g.granted_by ?? '–', when: when(g.granted_at) }) }}
        <template v-if="g.revoked_at"> · {{ t('supportAccess.endedAt', { when: when(g.revoked_at) }) }}</template>
      </li>
    </ul>

    <UiModal v-model="open" size="sm" :title="t('supportAccess.modalTitle')" @update:model-value="(v: boolean) => !v && forget()">
      <div class="flex flex-col gap-4 text-[15px]">
        <p v-if="asked" class="rounded-xl bg-indigo-soft p-3">
          {{ t('supportAccess.askedBy', { name: asked.requested_by }) }}
          <span v-if="asked.message" class="mt-1 block font-medium" dir="auto">“{{ asked.message }}”</span>
        </p>
        <p>{{ t('supportAccess.explain') }}</p>
        <UiSelect v-model="duration" :label="t('supportAccess.duration')" :options="durations" />
        <UiSelect v-model="mode" :label="t('supportAccess.mode')" :options="modes" :hint="mode === 'act' ? t('supportAccess.actHint') : t('supportAccess.viewHint')" />
        <p class="text-sm text-muted">{{ t('supportAccess.never') }}</p>
      </div>
      <template #footer>
        <UiButton variant="ghost" @click="open = false">{{ t('supportAccess.notNow') }}</UiButton>
        <UiButton :loading="busy" @click="allow">{{ t('supportAccess.confirm') }}</UiButton>
      </template>
    </UiModal>
  </section>
</template>
