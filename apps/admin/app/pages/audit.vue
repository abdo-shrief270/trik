<script setup lang="ts">
import type { components } from '~/types/api'

type Event = components['schemas']['AdminAuditEvent']

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useAdminSession()
useHead({ title: () => `${t('nav.audit')} · Trik admin` })

// the filters live in the URL (?target_type=user&target_id=…&action=…): a link from a user's page lands filtered,
// and a filtered log can be shared or reloaded
const filters = computed(() => auditFiltersFromQuery(route.query))
const action = ref(filters.value.action)
const items = ref<Event[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
let run = 0

async function load(cursor?: string) {
  const mine = ++run
  loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/audit', {
      params: { query: { per_page: 50, ...auditQuery(filters.value), ...(cursor ? { cursor } : {}) } },
    }))
    if (mine !== run) return // a newer filter answered first
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    if (mine !== run) return
    failed.value = true
    if (!cursor) {
      items.value = []
      next.value = null
    }
  } finally {
    if (mine === run) loading.value = false
  }
}
onMounted(() => load())
watch(() => JSON.stringify(auditQuery(filters.value)), () => {
  action.value = filters.value.action
  load()
})

function apply() {
  const query = auditQuery({ ...filters.value, action: action.value })
  if (JSON.stringify(query) === JSON.stringify(auditQuery(filters.value))) load() // the same filter: just refresh
  else router.replace({ query })
}
const hasTarget = computed(() => !!(filters.value.targetType || filters.value.targetId))
function clearTarget() {
  router.replace({ query: auditQuery({ action: filters.value.action }) })
}

// Cairo time, like the timeline and the user page that links here
const fmt = (iso: string) => new Intl.DateTimeFormat(intlLocale(locale.value), { dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Africa/Cairo' }).format(new Date(iso))
const typeLabel = (type?: string | null) => {
  const key = targetTypeKey(type)
  return key ? t(key) : (type ?? '')
}
const checkLabel = (check: string) => {
  const key = checkLabelKey(check)
  return key ? t(key) : check
}
const targetLink = (e: Event) => auditTargetLink(e.target, session.staff.value?.permissions)
</script>

<template>
  <div class="mx-auto max-w-7xl px-4 py-10 sm:px-8">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.audit') }}</h1>
    <p class="mt-2 text-muted">{{ t('audit.sub') }}</p>

    <form class="mt-6 flex flex-wrap items-end gap-3" @submit.prevent="apply">
      <div class="w-full sm:w-72"><UiInput v-model="action" :label="t('audit.action')" :hint="t('audit.actionHint')" dir="ltr" /></div>
      <UiButton type="submit" variant="secondary" :loading="loading">{{ t('audit.filter') }}</UiButton>
    </form>

    <div v-if="hasTarget" class="mt-4 flex flex-wrap items-center gap-2 text-sm">
      <span class="text-muted">{{ t('audit.filteredBy') }}</span>
      <span class="inline-flex max-w-full items-center gap-1 rounded-full bg-indigo-soft py-1 ps-3 pe-1 font-medium text-indigo-strong">
        <span class="truncate">
          {{ t('audit.target') }}<template v-if="filters.targetType">: {{ typeLabel(filters.targetType) }}</template>{{ ' ' }}<bdi v-if="filters.targetId" class="font-mono text-[13px]" dir="ltr">{{ filters.targetId }}</bdi>
        </span>
        <button
          type="button" class="grid size-6 shrink-0 place-items-center rounded-full hover:bg-indigo/10 focus-visible:outline-2 focus-visible:outline-indigo"
          :aria-label="t('audit.clearTarget')" :title="t('audit.clearTarget')" @click="clearTarget">
          <UiIcon name="x" :size="14" />
        </button>
      </span>
    </div>

    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <div class="mt-6 overflow-x-auto rounded-2xl border border-line bg-white" :aria-busy="loading">
      <table class="w-full min-w-[56rem] text-start text-sm">
        <caption class="sr-only">{{ t('nav.audit') }}</caption>
        <thead class="border-b border-line text-muted">
          <tr>
            <th scope="col" class="px-4 py-3 text-start font-semibold">{{ t('audit.when') }}</th>
            <th scope="col" class="px-4 py-3 text-start font-semibold">{{ t('audit.who') }}</th>
            <th scope="col" class="px-4 py-3 text-start font-semibold">{{ t('audit.what') }}</th>
            <th scope="col" class="px-4 py-3 text-start font-semibold">{{ t('audit.target') }}</th>
            <th scope="col" class="px-4 py-3 text-start font-semibold">{{ t('audit.details') }}</th>
            <th scope="col" class="px-4 py-3 text-start font-semibold">{{ t('audit.where') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-line">
          <tr v-for="e in items" :key="e.id" class="align-top">
            <td class="px-4 py-3 whitespace-nowrap text-muted">{{ fmt(e.at) }}</td>
            <td class="px-4 py-3"><template v-if="e.actor === 'system'">{{ t('users.sec.system') }}</template><span v-else dir="ltr">{{ e.actor }}</span></td>
            <td class="px-4 py-3 font-mono text-[13px]"><span dir="ltr">{{ auditSummary(e) }}</span></td>
            <td class="px-4 py-3 whitespace-nowrap">
              <template v-if="e.target?.id">
                <NuxtLink v-if="targetLink(e)" :to="targetLink(e)!" class="font-medium text-indigo-strong hover:underline" :title="e.target.id">
                  {{ typeLabel(e.target.type) }} <bdi class="font-mono text-[13px]" dir="ltr">{{ shortId(e.target.id) }}</bdi>
                </NuxtLink>
                <span v-else :title="e.target.id">{{ typeLabel(e.target.type) }} <bdi class="font-mono text-[13px] text-muted" dir="ltr">{{ shortId(e.target.id) }}</bdi></span>
              </template>
              <span v-else class="text-muted" aria-hidden="true">–</span>
            </td>
            <td class="px-4 py-3">
              <ul v-if="summaryParts(e.data_summary).length" class="flex flex-col gap-0.5">
                <li v-for="p in summaryParts(e.data_summary)" :key="p.kind">
                  <template v-if="p.kind === 'change'">
                    <span class="sr-only">{{ t('audit.detail.change', { from: p.from, to: p.to }) }}</span>
                    <bdi aria-hidden="true" dir="ltr" class="break-words">{{ p.from }} → {{ p.to }}</bdi>
                  </template>
                  <template v-else-if="p.kind === 'checks'"><span class="text-muted">{{ t('audit.detail.checks') }}</span> {{ p.checks.map(checkLabel).join(t('audit.detail.sep')) }}</template>
                  <template v-else><span class="text-muted">{{ t(`audit.detail.${p.kind}`) }}</span> <bdi dir="ltr" class="break-words">{{ p.value }}</bdi></template>
                </li>
              </ul>
              <p v-if="e.reason" class="text-muted" dir="auto">“{{ e.reason }}”</p>
            </td>
            <td class="px-4 py-3 font-mono text-[13px] text-muted"><span dir="ltr">{{ (e.request as Record<string, unknown>)?.ip ?? '' }}</span></td>
          </tr>
          <tr v-if="!items.length && loading">
            <td colspan="6" class="px-4 py-8"><UiSpinner class="mx-auto" /></td>
          </tr>
          <tr v-else-if="!items.length && !failed">
            <td colspan="6" class="px-4 py-8 text-center text-muted">{{ hasTarget || filters.action ? t('audit.noneFiltered') : t('audit.none') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="next" class="mt-4 flex justify-center">
      <UiButton variant="secondary" :loading="loading" @click="load(next)">{{ t('audit.more') }}</UiButton>
    </div>
  </div>
</template>
