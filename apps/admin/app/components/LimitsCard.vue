<script setup lang="ts">
/**
 * A workspace's limits and its organization's (#424): the effective value, the default and the ceiling, and who set
 * an override, when and why. Staff with platform.accounts.manage change one through LimitDialog (reason always;
 * above the ceiling only the owner); everyone else reads.
 */
const props = defineProps<{ workspaceId: string; workspaceName: string; organization?: { id: string; name: string } | null }>()

const { t, locale } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const canEdit = computed(() => session.can('platform.accounts.manage'))

interface Section { scope: LimitScope; limits: LimitView[] | null; error: LimitMessage | null }
const sections = reactive<Record<LimitScope, Section>>({
  workspace: { scope: 'workspace', limits: null, error: null },
  organization: { scope: 'organization', limits: null, error: null },
})
const editing = ref<{ limit: LimitView; label: string } | null>(null)
const notice = ref<string | null>(null)

const fmt = (n: number) => formatLimit(n, locale.value)
const ago = (iso: string) => relativeTime(iso, locale.value)
const label = (key: string) => (limitText(key) ? t(limitText(key)!.label) : key)
const show = (m: LimitMessage) => ('text' in m ? m.text : t(m.key, m.params ?? {}))
const source = (l: LimitView) => { const s = limitSource(l, ago); return t(s.key, s.params) }

async function fetchScope(scope: LimitScope): Promise<LimitView[]> {
  const res = scope === 'workspace'
    ? await adminCall(() => api.GET('/admin/workspaces/{workspace}/limits', { params: { path: { workspace: props.workspaceId } } }))
    : await adminCall(() => api.GET('/admin/organizations/{organization}/limits', { params: { path: { organization: props.organization!.id } } }))
  return sortLimits(res.data, scope)
}

async function load(scope: LimitScope, quiet = false) {
  const s = sections[scope]
  if (quiet && s.limits) return void (s.limits = await fetchScope(scope))
  s.error = null
  s.limits = null
  try {
    s.limits = await fetchScope(scope)
  } catch (e) {
    s.error = e instanceof ApiError ? limitError(e.problem) : { key: 'errors.generic' }
  }
}

function edit(l: LimitView) {
  notice.value = null
  editing.value = { limit: l, label: label(l.key) }
}

async function put(l: LimitView, body: { value: number | null; reason: string }) {
  const res = l.scope === 'workspace'
    ? await adminCall(() => api.PUT('/admin/workspaces/{workspace}/limits/{key}', { params: { path: { workspace: props.workspaceId, key: l.key } }, body }))
    : await adminCall(() => api.PUT('/admin/organizations/{organization}/limits/{key}', { params: { path: { organization: props.organization!.id, key: l.key } }, body }))
  sections[l.scope].limits = sortLimits(res.data, l.scope)
}

function done(reset: boolean) {
  notice.value = t(reset ? 'limits.dialog.resetDone' : 'limits.dialog.saved')
  editing.value = null
}

onMounted(() => {
  load('workspace')
  if (props.organization) load('organization')
})
useLive('workspaces', async () => {
  await load('workspace', true)
  if (props.organization) await load('organization', true)
}, { gap: 10_000 })
</script>

<template>
  <HqCard :title="t('limits.title')">
    <p class="text-caption text-muted">{{ t(canEdit ? 'limits.hint' : 'limits.readOnly') }}</p>
    <p v-if="notice" role="status" class="mt-2 text-success">{{ notice }}</p>
    <section v-for="scope in (['workspace', 'organization'] as const)" :key="scope" class="mt-3 border-t border-line-soft pt-3">
      <h3 class="text-caption font-semibold text-muted">{{ scope === 'workspace' ? t('limits.workspace') : t('limits.organization', { name: organization?.name ?? '–' }) }}</h3>
      <p v-if="scope === 'organization' && !organization" class="mt-1.5 text-muted">{{ t('limits.noOrganization') }}</p>
      <div v-else-if="sections[scope].error" class="mt-1.5 flex flex-wrap items-center gap-2">
        <p role="alert" class="text-danger">{{ show(sections[scope].error!) }}</p>
        <UiButton size="sm" variant="ghost" @click="load(scope)">{{ t('limits.retry') }}</UiButton>
      </div>
      <UiSkeletonRows v-else-if="!sections[scope].limits" class="mt-2" shape="lines" :rows="2" />
      <p v-else-if="!sections[scope].limits!.length" class="mt-1.5 text-muted">{{ t('limits.none') }}</p>
      <ul v-else class="divide-y divide-line-soft">
        <li v-for="l in sections[scope].limits!" :key="l.key" class="py-2.5 last:pb-0">
          <div class="flex items-start justify-between gap-2">
            <p class="min-w-0 font-medium">{{ label(l.key) }}<UiHelp v-if="limitText(l.key)" class="ms-1 align-middle" :title="label(l.key)">{{ t(limitText(l.key)!.hint) }}</UiHelp></p>
            <p class="flex shrink-0 items-center gap-2 font-semibold tabular-nums"><bdi>{{ fmt(l.value) }}</bdi><button v-if="canEdit" type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" :aria-label="t('limits.editLabel', { label: label(l.key) })" @click="edit(l)">{{ t('limits.edit') }}</button></p>
          </div>
          <p class="mt-0.5 text-caption text-muted">{{ source(l) }} · {{ t('limits.defaultCeiling', { d: fmt(l.default), c: fmt(l.ceiling) }) }}</p>
          <p v-if="aboveCeiling(l.value, l.ceiling) || l.value === 0" class="mt-1 flex gap-1.5"><UiChip v-if="aboveCeiling(l.value, l.ceiling)" tone="warn">{{ t('limits.aboveCeilingBadge') }}</UiChip><UiChip v-if="l.value === 0" tone="warn">{{ t('limits.off') }}</UiChip></p>
          <p v-if="l.source === 'override' && l.reason" class="mt-0.5 text-caption text-muted"><bdi>“{{ l.reason }}”</bdi></p>
        </li>
      </ul>
    </section>
    <LimitDialog v-if="editing" :target="editing.limit.scope === 'workspace' ? workspaceName : organization?.name ?? ''" :limit="editing.limit" :label="editing.label" :run="(body) => put(editing!.limit, body)" @close="editing = null" @done="done" />
  </HqCard>
</template>
