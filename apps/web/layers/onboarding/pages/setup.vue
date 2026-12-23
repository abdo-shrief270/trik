<script setup lang="ts">
import { SetupStore, SetupWhatsApp } from '#components'
import { afterStep, type FlowStep, type SetupStepId } from '../utils/setupFlow'

/**
 * The guided setup (W50 to W52): the steps with what is done, one step open, and what the shop gets at the end. The open
 * step is in the address (?step=). It can be left at any moment and opened again: nothing is kept here, the steps are read
 * from what is really connected.
 */
definePageMeta({ layout: 'setup' })
const { t, locale } = useI18n()
const session = useSessionStore()
const { enabled } = useFeatures()
const { can } = usePermissions()
const { steps, current, done, pending, stateOf, go, reload } = useSetupFlow()
const { active } = useWhatsAppNumbers()
useHead({ title: () => `${t('setup.title')} · ${t('brand.name')}` })

const step = computed<FlowStep | null>(() => steps.value.find((s) => s.id === current.value) ?? null)
const next = computed(() => afterStep(steps.value, current.value))
const num = (n: number) => formatNumber(n, locale.value)
const ICON: Record<SetupStepId, IconName> = { whatsapp: 'chat', store: 'store', payments: 'card', couriers: 'truck', rules: 'rules', team: 'users' }
/** Under a finished step, what was connected when it is known here; else what the step is for. */
const sub = (s: FlowStep) => (s.id === 'whatsapp' && s.state === 'done' ? formatPhone(active.value.find((n) => !n.test)?.display_phone_number ?? active.value[0]?.display_phone_number ?? '') || t('setup.steps.whatsapp.sub') : t(`setup.steps.${s.id}.sub`))
const whatsapp = useRuntimeConfig().public.supportWhatsapp as string | undefined
const benefits = computed(() => ['confirm', ...(enabled('risk') ? ['risk'] : []), 'team', 'answers'])
const finished = computed(() => !pending.value && steps.value.length > 0 && done.value === steps.value.length)

watch(current, async () => {
  await nextTick()
  window.scrollTo({ top: 0 })
  document.querySelector<HTMLElement>('#setup-step h2')?.focus({ preventScroll: true })
})
</script>

<template>
  <div class="flex flex-1 flex-col">
    <header class="flex min-h-topbar shrink-0 items-center gap-3 border-line bg-surface px-gutter py-2 md:gap-5 md:border-b">
      <span class="flex items-center gap-2.5" dir="ltr"><BrandMark tone="tile" :size="32" /><span class="font-display text-h1 font-bold tracking-[-0.03em] max-md:hidden" lang="en">trik</span></span>
      <div class="min-w-0 md:flex md:items-center md:gap-3">
        <h1 class="font-semibold md:font-normal md:text-muted">{{ t('setup.title') }}<span class="max-md:hidden"> · {{ t('setup.progress', { done: num(done), total: num(steps.length) }) }}</span></h1>
        <p class="text-caption text-muted md:hidden">{{ t('setup.progress', { done: num(done), total: num(steps.length) }) }}</p>
        <UiProgress class="w-40 max-md:hidden" :value="done" :max="steps.length" :label="t('setup.title')" :value-text="t('setup.progress', { done: num(done), total: num(steps.length) })" />
      </div>
      <NuxtLink to="/" class="relative ms-auto text-indigo hit-44 hover:underline max-md:text-muted">{{ t(finished ? 'setup.finish' : 'setup.skip') }}</NuxtLink>
    </header>
    <div class="grid auto-cols-fr grid-flow-col gap-1 px-gutter md:hidden" aria-hidden="true"><span v-for="s in steps" :key="s.id" class="h-1 rounded-pill" :class="s.state === 'done' ? 'bg-success' : s.id === current ? 'bg-indigo' : 'bg-line'" /></div>

    <div class="mx-auto flex w-full max-w-[86rem] flex-1 flex-col gap-6 px-gutter py-5 md:grid md:grid-cols-[14rem_minmax(0,1fr)] md:content-start md:py-8 desk:grid-cols-[17.5rem_minmax(0,1fr)_19.5rem]">
      <nav class="max-md:order-2" :aria-label="t('setup.stepsLabel')">
        <p class="mb-1 text-caption text-muted md:hidden">{{ t('setup.others') }}</p>
        <ol class="flex flex-col md:gap-1">
          <li v-for="s in steps" :key="s.id" class="max-md:border-t max-md:border-line-soft">
            <button type="button" class="flex w-full items-start gap-3 text-start md:rounded-card md:px-2.5 max-md:py-3 md:py-2.5" :class="s.id === current ? 'md:bg-indigo-soft' : 'md:hover:bg-surface-hover'" :aria-current="s.id === current ? 'step' : undefined" @click="go(s.id)">
              <span class="grid size-7 shrink-0 place-items-center rounded-pill text-caption font-semibold" :class="s.state === 'done' ? 'bg-success text-[var(--trik-color-white)]' : s.id === current ? 'bg-indigo text-white' : 'border border-line-strong text-muted'">
                <UiIcon v-if="s.state === 'done'" name="check" :size="14" :label="t('ui.checklist.state.done')" /><template v-else>{{ num(s.n) }}</template>
              </span>
              <span class="min-w-0 flex-1"><span class="block font-medium">{{ t(`setup.steps.${s.id}.title`) }}</span><span class="block text-caption text-muted"><bdi>{{ sub(s) }}</bdi></span></span>
              <UiIcon name="chevronRight" :size="16" class="mt-1 text-muted md:hidden" />
            </button>
          </li>
        </ol>
      </nav>

      <div id="setup-step" class="min-w-0 max-md:order-1">
        <UiSkeletonRows v-if="pending" shape="cards" :rows="2" />
        <component :is="current === 'whatsapp' ? SetupWhatsApp : SetupStore" v-else-if="step && (current === 'whatsapp' || current === 'store')" @changed="reload">
          <template #head>
            <p class="text-caption text-muted">{{ t('setup.stepOf', { n: num(step.n), total: num(steps.length) }) }}</p>
            <h2 tabindex="-1" class="font-display text-h1 font-bold outline-none">{{ t(`setup.steps.${step.id}.title`) }}</h2>
            <p class="mt-1 max-w-2xl text-muted">{{ t(`setup.steps.${step.id}.body`) }}</p>
          </template>
          <template #next><UiButton v-if="next" @click="go(next.id)">{{ t('setup.continue', { step: t(`setup.steps.${next.id}.title`) }) }}<UiIcon name="chevronRight" :size="16" /></UiButton></template>
        </component>

        <!-- the other steps are done on their own settings page: said plainly, with the way there and on -->
        <section v-else-if="step" class="rounded-card border-line bg-surface md:border md:p-6">
          <p class="text-caption text-muted">{{ t('setup.stepOf', { n: num(step.n), total: num(steps.length) }) }}</p>
          <h2 tabindex="-1" class="font-display text-h1 font-bold outline-none">{{ t(`setup.steps.${step.id}.title`) }}</h2>
          <p class="mt-1 max-w-2xl text-muted">{{ t(`setup.steps.${step.id}.body`) }}</p>
          <UiAlert v-if="step.state === 'done'" class="mt-4" tone="success">{{ t(`setup.steps.${step.id}.done`) }}</UiAlert>
          <UiAlert v-else-if="step.state === 'noAccess'" class="mt-4">{{ t('setup.askAdmin') }}</UiAlert>
          <UiAlert v-else-if="step.state === 'needsEmail'" class="mt-4" tone="warning">{{ t('home.state.needsEmail') }}</UiAlert>
          <!-- the rules need an approved message first (#51) -->
          <UiAlert v-else-if="step.id === 'rules' && (stateOf('template') === 'todo' || stateOf('template') === 'pending')" class="mt-4" tone="warning" :title="t('home.steps.template.title')">
            {{ stateOf('template') === 'pending' ? t('home.state.pending') : t('home.steps.template.body') }}
            <template v-if="stateOf('template') === 'todo' && can('whatsapp.templates.manage')" #action><UiButton size="sm" variant="secondary" to="/settings/whatsapp?tab=library">{{ t('home.steps.template.action') }}</UiButton></template>
          </UiAlert>
          <div class="mt-5 flex flex-wrap items-center gap-3">
            <UiButton v-if="step.state !== 'noAccess'" :variant="step.state === 'done' ? 'secondary' : 'primary'" :to="SETUP_PAGES[step.id]"><UiIcon :name="ICON[step.id]" :size="16" />{{ t(`setup.steps.${step.id}.action`) }}</UiButton>
            <UiButton v-if="next" :variant="step.state === 'done' ? 'primary' : 'ghost'" @click="go(next.id)">{{ t(step.state === 'done' ? 'setup.continue' : 'setup.later', { step: t(`setup.steps.${next.id}.title`) }) }}</UiButton>
            <UiButton v-else to="/" :variant="step.state === 'done' ? 'primary' : 'ghost'">{{ t('setup.finish') }}</UiButton>
          </div>
        </section>
      </div>

      <aside class="max-md:order-3 md:col-start-2 desk:col-start-auto" :aria-label="t('setup.after.title')">
        <div class="rounded-card border border-line bg-surface p-4">
          <h2 class="text-title font-semibold">{{ t('setup.after.title') }}</h2>
          <ul class="mt-2.5 flex flex-col gap-2.5 text-caption"><li v-for="b in benefits" :key="b" class="flex items-start gap-2.5"><UiIcon name="check" :size="14" class="mt-0.5 text-success" />{{ t(`setup.after.${b}`) }}</li></ul>
          <div class="mt-3.5 border-t border-line pt-3.5 text-caption">
            <p class="font-semibold">{{ t('setup.help.title') }}</p>
            <a v-if="whatsapp" :href="`https://wa.me/${whatsapp}`" target="_blank" rel="noopener" class="relative text-indigo hit-44 hover:underline">{{ t('setup.help.whatsapp') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
            <NuxtLink v-else to="/support" class="relative text-indigo hit-44 hover:underline">{{ t('setup.help.support') }}</NuxtLink>
          </div>
        </div>
        <p v-if="session.workspaces.length > 1" class="mt-2 text-caption text-muted">{{ t('setup.workspace') }} <bdi>{{ session.workspace?.name }}</bdi></p>
      </aside>
    </div>
  </div>
</template>
