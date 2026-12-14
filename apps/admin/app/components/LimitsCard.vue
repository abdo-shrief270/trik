<script setup lang="ts">
/**
 * A workspace's limits and its organization's (#424): the effective value, the default and the ceiling, and who set
 * an override, when and why. Staff with platform.accounts.manage change one through LimitDialog (reason always;
 * above the ceiling only the owner); everyone else reads.
 */
const props = defineProps<{ workspaceId: string; organization?: { id: string; name: string } | null }>()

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

async function load(scope: LimitScope) {
  const s = sections[scope]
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
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-5 sm:p-6" :aria-label="t('limits.title')">
    <div class="flex flex-wrap items-baseline gap-2">
      <h2 class="text-title font-bold">{{ t('limits.title') }}</h2>
      <p v-if="!canEdit" class="ms-auto text-xs text-muted">{{ t('limits.readOnly') }}</p>
    </div>
    <p class="text-xs text-muted">{{ t('limits.hint') }}</p>
    <p v-if="notice" role="status" class="mt-2 text-sm text-success">{{ notice }}</p>

    <div class="mt-3 grid gap-6 lg:grid-cols-2">
      <div v-for="scope in (['workspace', 'organization'] as const)" :key="scope">
        <h3 class="text-sm font-semibold">{{ scope === 'workspace' ? t('limits.workspace') : t('limits.organization', { name: organization?.name ?? '–' }) }}</h3>
        <p class="text-xs text-muted">{{ scope === 'workspace' ? t('limits.workspaceHint') : t('limits.organizationHint') }}</p>

        <p v-if="scope === 'organization' && !organization" class="mt-3 text-sm text-muted">{{ t('limits.noOrganization') }}</p>
        <div v-else-if="sections[scope].error" class="mt-3 flex flex-wrap items-center gap-2 text-sm">
          <p role="alert" class="text-danger">{{ show(sections[scope].error!) }}</p>
          <UiButton size="sm" variant="ghost" @click="load(scope)">{{ t('limits.retry') }}</UiButton>
        </div>
        <UiSpinner v-else-if="!sections[scope].limits" class="mt-3" />
        <p v-else-if="!sections[scope].limits!.length" class="mt-3 text-sm text-muted">{{ t('limits.none') }}</p>
        <ul v-else class="mt-2 divide-y divide-line">
          <li v-for="l in sections[scope].limits!" :key="l.key" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-3 text-sm">
            <div class="min-w-0 basis-full sm:flex-1 sm:basis-0">
              <p class="font-medium">{{ label(l.key) }} <span v-if="!limitText(l.key)" class="sr-only">{{ l.key }}</span></p>
              <p v-if="limitText(l.key)" class="text-xs text-muted">{{ t(limitText(l.key)!.hint) }}</p>
              <p class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted">
                <UiBadge :tone="l.source === 'override' ? 'indigo' : 'neutral'">{{ t(`limits.source.${l.source}`) }}</UiBadge>
                <UiBadge v-if="aboveCeiling(l.value, l.ceiling)" tone="warning">{{ t('limits.aboveCeilingBadge') }}</UiBadge>
                <UiBadge v-if="l.value === 0" tone="warning">{{ t('limits.off') }}</UiBadge>
                <span>{{ source(l) }}</span>
              </p>
              <p v-if="l.source === 'override' && l.reason" class="mt-0.5 text-xs text-muted">“{{ l.reason }}”</p>
            </div>
            <div class="text-end">
              <p class="font-display text-xl font-bold tabular-nums" dir="ltr">{{ fmt(l.value) }}</p>
              <p class="text-xs whitespace-nowrap text-muted">{{ t('limits.defaultCeiling', { d: fmt(l.default), c: fmt(l.ceiling) }) }}</p>
            </div>
            <UiButton v-if="canEdit" size="sm" variant="secondary" :aria-label="t('limits.editLabel', { label: label(l.key) })" @click="edit(l)">{{ t('limits.edit') }}</UiButton>
          </li>
        </ul>
      </div>
    </div>
    <LimitDialog
v-if="editing" :limit="editing.limit" :label="editing.label" :run="(body) => put(editing!.limit, body)"
      @close="editing = null" @done="done" />
  </section>
</template>
