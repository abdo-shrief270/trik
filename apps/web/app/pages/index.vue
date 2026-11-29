<script setup lang="ts">
/** Home: where work is waiting in each workspace, and what's left to set up in this one. */
const { t } = useI18n()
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
const next = computed(() => nextStep(steps.value))
const complete = computed(() => setupComplete(steps.value))
const showAll = ref(false)

const firstName = computed(() => session.user?.name?.split(/\s+/)[0] ?? '')
</script>

<template>
  <div class="mx-auto w-full max-w-6xl px-8 py-10">
    <h1 class="font-display text-4xl font-bold tracking-[-0.03em]">{{ t('home.hello', { name: firstName }) }}</h1>
    <p class="mt-2 text-lg text-muted">{{ t('home.sub', { workspace: session.workspace?.name ?? '' }) }}</p>

    <!-- Where work is waiting -->
    <ResultsCard class="mt-10" />

    <section class="mt-10" :aria-labelledby="'waiting'">
      <h2 id="waiting" class="text-sm font-semibold text-muted">{{ t('home.waiting') }}</h2>
      <ul class="mt-3 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <li v-for="w in session.workspaces" :key="w.id">
          <button
            type="button"
            class="flex w-full items-center gap-4 rounded-2xl border bg-white p-5 text-start transition-colors hover:border-indigo/40"
            :class="w.id === session.workspaceId ? 'border-indigo ring-4 ring-indigo/10' : 'border-line'"
            :aria-current="w.id === session.workspaceId ? 'true' : undefined"
            @click="session.selectWorkspace(w.id!)"
          >
            <UiAvatar :id="w.id" :name="w.name ?? '?'" size="lg" square />
            <span class="min-w-0 flex-1">
              <span class="block truncate text-lg font-bold">{{ w.name }}</span>
              <span class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted">
                <span><strong class="font-semibold text-ink tabular-nums">{{ w.badges?.unread ?? 0 }}</strong> {{ t('home.unread') }}</span>
                <span><strong class="font-semibold text-ink tabular-nums">{{ w.badges?.assigned_to_me ?? 0 }}</strong> {{ t('home.mine') }}</span>
              </span>
            </span>
          </button>
        </li>
      </ul>
    </section>

    <!-- Setup -->
    <section class="mt-12 rounded-2xl border border-line bg-white" aria-labelledby="setup">
      <header class="flex flex-wrap items-center justify-between gap-4 border-b border-line px-6 py-5">
        <div>
          <h2 id="setup" class="text-xl font-bold">{{ t('home.setupTitle') }}</h2>
          <p class="mt-1 text-muted">{{ t('home.setupSub') }}</p>
        </div>
        <div class="flex items-center gap-3" :aria-label="t('home.progress', { done: doneCount, total: steps.length })">
          <span class="text-sm font-semibold tabular-nums">{{ doneCount }}/{{ steps.length }}</span>
          <span class="h-2 w-32 overflow-hidden rounded-full bg-line"><span class="block h-full rounded-full bg-indigo transition-[width] duration-500" :style="{ width: `${(doneCount / steps.length) * 100}%` }" /></span>
          <UiButton v-if="complete" variant="ghost" size="sm" :aria-expanded="showAll" @click="showAll = !showAll">{{ showAll ? t('home.hideSteps') : t('home.showSteps') }}</UiButton>
        </div>
      </header>
      <ol v-if="!complete || showAll" class="divide-y divide-line">
        <li v-for="s in steps" :key="s.id" class="flex flex-wrap items-center gap-4 px-6 py-4">
          <span class="grid size-10 shrink-0 place-items-center rounded-xl" :class="s.state === 'done' ? 'bg-success-bg text-success' : 'bg-paper text-muted'">
            <UiIcon :name="s.state === 'done' ? 'check' : s.icon" :size="20" />
          </span>
          <div class="min-w-0 flex-1">
            <NuxtLink :to="s.to" class="font-semibold hover:text-indigo">
              {{ t(`home.steps.${s.id}.title`) }}<span v-if="s.optional" class="ms-1 text-sm font-normal text-muted">({{ t('home.optional') }})</span>
            </NuxtLink>
            <p class="text-sm text-muted">{{ t(`home.steps.${s.id}.body`) }}</p>
          </div>
          <UiButton v-if="next?.id === s.id" :to="s.to" size="sm">{{ t(`home.steps.${s.id}.action`) }}</UiButton>
          <UiSkeleton v-if="status === 'pending' && s.state === 'unknown'" class="h-6 w-20" />
          <UiBadge v-else-if="s.state === 'done'" tone="success">{{ t('home.state.done') }}</UiBadge>
          <UiBadge v-else-if="s.state === 'noAccess'">{{ t('home.state.noAccess') }}</UiBadge>
          <UiBadge v-else-if="s.state === 'needsEmail'" tone="warning">{{ t('home.state.needsEmail') }}</UiBadge>
          <UiBadge v-else-if="s.state === 'soon'">{{ t('home.state.soon') }}</UiBadge>
          <UiBadge v-else-if="s.state === 'pending'" tone="indigo">{{ t('home.state.pending') }}</UiBadge>
          <UiBadge v-else-if="s.state === 'todo' && next?.id !== s.id" tone="warning">{{ t('home.state.todo') }}</UiBadge>
        </li>
      </ol>
    </section>
  </div>
</template>
