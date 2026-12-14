<script setup lang="ts">
import type { ChecklistItem } from '../../layers/ui/components/UiChecklist.vue'

/** Home: where work is waiting in each workspace, and what's left to set up in this one. */
const { t, locale } = useI18n()
const session = useSessionStore()
useHead({ title: () => `${t('nav.home')} · ${t('brand.name')}` })

type Step = StepState

/**
 * One step's state from an API read: done/todo from the data. A 403 is either an unverified email (these
 * features refuse unverified accounts, even the owner's) or a missing permission (agents).
 */
async function probe(read: () => Promise<boolean>): Promise<Step> {
  try {
    return (await read()) ? 'done' : 'todo'
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) return 'soon' // not rolled out for this workspace yet
    if (!(e instanceof ApiError) || e.status !== 403) return 'unknown'
    return e.code === 'email-not-verified' ? 'needsEmail' : 'noAccess'
  }
}

const { data: setup, status } = useAsyncData(
  () => `setup:${session.workspaceId}`,
  async () => {
    const api = useApi()
    const numbers = await call(api.GET('/whatsapp/numbers', { params: inWorkspace() }))
      .then((r) => (r.data ?? []).filter((n) => n.status === 'active'))
      .catch((e: unknown) => e)
    const whatsapp = await probe(async () => {
      if (numbers instanceof Error || !Array.isArray(numbers)) throw numbers
      return numbers.length > 0
    })
    const [template, confirmation, store, team] = await Promise.all([
      // the step after a number: an approved template on one of them (Meta reviews it first)
      whatsapp !== 'done'
        ? Promise.resolve<Step>(whatsapp === 'todo' ? 'todo' : whatsapp)
        : (async (): Promise<Step> => {
            try {
              const lists = await Promise.all((numbers as { id?: string }[]).map((n) =>
                call(api.GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: n.id ?? '' } } })).then((r) => r.data ?? []),
              ))
              return templateState(lists.flat().map((tpl) => tpl.status ?? ''))
            } catch (e) {
              return probe(() => Promise.reject(e))
            }
          })(),
      probe(async () => !!(await call(api.GET('/confirmation/settings', { params: inWorkspace() }))).data?.enabled),
      probe(async () => ((await call(api.GET('/commerce/stores', { params: inWorkspace() }))).data ?? []).some((s) => s.status === 'active')),
      probe(async () => ((await call(api.GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 2 } } }))).data?.length ?? 0) > 1),
    ])
    return { whatsapp, template, confirmation, store, team }
  },
  { watch: [() => session.workspaceId, () => session.user?.email_verified] },
)

const steps = computed(() => setupSteps({ email: session.user?.email_verified ? 'done' : 'todo', ...setup.value }))
const doneCount = computed(() => steps.value.filter((s) => s.state === 'done').length)
const complete = computed(() => setupComplete(steps.value))
const showAll = ref(false)

// The kit's checklist: the next step opens with its one action; a step someone else must unblock says who.
const checklist = computed<ChecklistItem[]>(() => steps.value.map((s) => {
  const waiting = status.value === 'pending' && s.state === 'unknown'
  const note = s.state === 'noAccess' || s.state === 'needsEmail' || s.state === 'soon' || s.state === 'pending' ? t(`home.state.${s.state}`) : s.optional && s.state !== 'done' ? t('home.optional') : undefined
  return {
    id: s.id,
    title: t(`home.steps.${s.id}.title`),
    body: t(`home.steps.${s.id}.body`),
    state: s.state === 'done' ? 'done' : s.state === 'pending' ? 'pending' : s.state === 'todo' ? 'todo' : 'blocked',
    meta: waiting ? t('ui.loading') : note,
    actionLabel: s.state === 'todo' ? t(`home.steps.${s.id}.action`) : undefined,
    to: s.to,
  }
}))

const firstName = computed(() => session.user?.name?.split(/\s+/)[0] ?? '')
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('home.hello', { name: firstName })" :subtitle="t('home.sub', { workspace: session.workspace?.name ?? '' })" />

    <!-- Setup comes first until the workspace can confirm orders -->
    <UiCard v-if="!complete" class="mb-8" :aria-label="t('home.setupTitle')">
      <UiChecklist :title="t('home.setupTitle')" :steps="checklist" />
      <p class="mt-4 text-sm text-muted">
        {{ t('home.setupSub') }}
        <a :href="helpUrl('getting-started', locale)" target="_blank" rel="noopener" class="font-semibold text-indigo hover:underline">{{ t('shell.help.start') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </p>
    </UiCard>

    <ResultsCard class="mb-8" />

    <!-- Where work is waiting -->
    <section aria-labelledby="waiting">
      <h2 id="waiting" class="text-sm font-semibold text-muted">{{ t('home.waiting') }}</h2>
      <ul class="mt-3 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <li v-for="w in session.workspaces" :key="w.id">
          <button
            type="button"
            class="flex w-full items-center gap-4 rounded-card border bg-surface p-4 text-start transition-colors duration-fast hover:border-indigo/40 sm:p-5"
            :class="w.id === session.workspaceId ? 'border-indigo ring-4 ring-indigo/10' : 'border-line'"
            :aria-current="w.id === session.workspaceId ? 'true' : undefined"
            @click="session.selectWorkspace(w.id!)"
          >
            <UiAvatar :id="w.id" :name="w.name ?? '?'" size="lg" square />
            <span class="min-w-0 flex-1">
              <span class="block truncate text-title font-bold">{{ w.name }}</span>
              <span class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted">
                <span><strong class="font-semibold text-ink tabular-nums">{{ formatNumber(w.badges?.unread ?? 0, locale) }}</strong> {{ t('home.unread') }}</span>
                <span><strong class="font-semibold text-ink tabular-nums">{{ formatNumber(w.badges?.assigned_to_me ?? 0, locale) }}</strong> {{ t('home.mine') }}</span>
              </span>
            </span>
          </button>
        </li>
      </ul>
    </section>

    <!-- Setup, once done: folded away -->
    <UiCard v-if="complete" class="mt-8" :aria-label="t('home.setupTitle')">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="flex items-center gap-2 font-semibold"><UiIcon name="checkCircle" :size="18" class="text-success" />{{ t('home.setupTitle') }}<span class="text-sm font-normal text-muted tabular-nums">{{ t('ui.checklist.progress', { done: doneCount, total: steps.length }) }}</span></p>
        <UiButton variant="ghost" size="sm" :aria-expanded="showAll" @click="showAll = !showAll">{{ showAll ? t('home.hideSteps') : t('home.showSteps') }}</UiButton>
      </div>
      <UiChecklist v-if="showAll" class="mt-4" :steps="checklist" />
    </UiCard>
  </UiPage>
</template>
