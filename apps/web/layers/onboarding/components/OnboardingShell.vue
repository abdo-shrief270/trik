<script setup lang="ts">
import { onboardingStepView, type OnboardingStep, type OnboardingStepId } from '../utils/onboarding'

/**
 * The frame of an onboarding page (W50 to W52): the header with the progress, the steps at the start, the step's
 * content, and "After setup you get" at the end. On a phone (PhOnboarding): a compact header with one segment per
 * step, the content, the other steps as a list, and the step's main action pinned at the bottom (OnboardingCta).
 */
const props = defineProps<{
  steps: OnboardingStep[]
  /** The step this page shows (null: the "all done" page). */
  active: OnboardingStepId | null
  progress: { done: number; total: number }
  /** The reads have not answered yet: the header and the list show without numbers. */
  loading?: boolean
}>()
const { t, locale } = useI18n()
const router = useRouter()
const { active: numbers } = useWhatsAppNumbers()

const routeExists = (path: string) => router.resolve(path).matched.length > 0
const rows = computed(() => props.steps.map((s) => ({ ...s, view: onboardingStepView(s, props.active, routeExists) })))
const progressText = computed(() => t('onboarding.progress', { done: formatNumber(props.progress.done, locale.value), total: formatNumber(props.progress.total, locale.value) }))
/** The connected number under "Connect WhatsApp" once it is done (a real one before the test number). */
const number = computed(() => numbers.value.find((n) => !n.test) ?? numbers.value[0] ?? null)
function sub(step: OnboardingStep): { text: string; ltr?: boolean } {
  if (step.id === 'whatsapp' && step.state === 'done' && number.value?.display_phone_number) return { text: number.value.display_phone_number, ltr: true }
  return { text: t(`onboarding.steps.${step.id}.${step.state === 'done' ? 'done' : 'sub'}`) }
}
const NuxtLink = resolveComponent('NuxtLink')
</script>

<template>
  <div class="flex min-h-0 flex-1 flex-col" data-onboarding>
    <header class="sticky top-0 z-sticky border-b border-line bg-surface">
      <div class="flex h-topbar items-center gap-3 px-4 md:gap-5 md:px-5">
        <NuxtLink to="/" class="flex shrink-0 items-center gap-2.5 rounded-control" dir="ltr" :aria-label="t('onboarding.home')">
          <BrandMark tone="tile" :size="28" />
          <span class="font-display text-h2 font-bold tracking-[-0.03em] max-md:hidden" lang="en">trik</span>
        </NuxtLink>
        <div class="min-w-0 flex-1 md:flex md:flex-none md:items-center md:gap-3">
          <p class="text-body max-md:font-semibold md:text-muted">
            {{ t('onboarding.setup') }}<template v-if="!loading"><span class="max-md:hidden"> · {{ progressText }}</span></template>
          </p>
          <p v-if="!loading" class="text-caption text-muted md:hidden">{{ progressText }}</p>
          <UiProgress v-if="!loading" class="w-40 max-md:hidden" :value="progress.done" :max="Math.max(progress.total, 1)" :label="t('onboarding.setup')" :value-text="progressText" />
        </div>
        <NuxtLink to="/" class="ms-auto inline-flex min-h-11 shrink-0 items-center text-body font-medium text-indigo hover:underline">{{ t('onboarding.skip') }}</NuxtLink>
      </div>
      <!-- phone: one segment per step -->
      <ol v-if="!loading && rows.length" class="flex gap-1.5 px-4 pb-2.5 md:hidden" :aria-label="progressText">
        <li v-for="s in rows" :key="s.id" class="h-1 flex-1 rounded-pill" :class="s.view.mark === 'done' ? 'bg-success' : s.view.mark === 'current' ? 'bg-indigo' : 'bg-surface-sunken'">
          <span class="sr-only">{{ t(`onboarding.steps.${s.id}.title`) }}: {{ t(s.view.mark === 'done' ? 'home.state.done' : 'home.state.todo') }}</span>
        </li>
      </ol>
    </header>

    <div class="mx-auto grid w-full max-w-[90rem] flex-1 content-start gap-6 px-4 py-4 md:grid-cols-[17.5rem_minmax(0,1fr)] md:px-8 md:py-8 desk:grid-cols-[17.5rem_minmax(0,1fr)_19.5rem] desk:px-12">
      <!-- the steps (from md: beside the content) -->
      <nav class="max-md:hidden" :aria-label="t('onboarding.stepsLabel')">
        <UiSkeletonRows v-if="loading" shape="list" :rows="6" />
        <ol v-else class="flex flex-col gap-1">
          <li v-for="s in rows" :key="s.id">
            <component
              :is="s.view.link ? NuxtLink : 'div'"
              :to="s.view.link ? s.to : undefined"
              :aria-current="s.id === active ? 'step' : undefined"
              class="flex items-start gap-3 rounded-card px-2.5 py-2.5"
              :class="[s.id === active ? 'bg-indigo-soft' : '', s.view.link && s.id !== active ? 'transition-colors duration-fast hover:bg-surface-hover' : '']"
              :data-step="s.id"
              :data-state="s.state"
            >
              <span
                class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-pill text-caption font-semibold"
                :class="s.view.mark === 'done' ? 'bg-success-bg text-success' : s.view.mark === 'current' ? 'bg-indigo text-white' : 'border border-outline text-muted'"
              >
                <UiIcon v-if="s.view.mark === 'done'" name="check" :size="14" />
                <span v-else dir="ltr">{{ formatNumber(s.n, locale) }}</span>
              </span>
              <span class="min-w-0">
                <span class="block font-semibold" :class="s.id === active ? 'text-indigo-strong' : ''">{{ t(`onboarding.steps.${s.id}.title`) }}<span v-if="s.view.mark === 'done'" class="sr-only"> ({{ t('home.state.done') }})</span></span>
                <span class="block text-caption text-muted"><bdi :dir="sub(s).ltr ? 'ltr' : undefined">{{ sub(s).text }}</bdi></span>
                <span v-if="s.view.note" class="mt-1 block"><UiChip :tone="s.view.note === 'pending' ? 'info' : 'mute'" :icon="s.view.note === 'pending' ? 'clock' : 'lock'">{{ t(`home.state.${s.view.note}`) }}</UiChip></span>
              </span>
            </component>
          </li>
        </ol>
      </nav>

      <div class="min-w-0 space-y-4"><slot /></div>

      <!-- phone: the other steps, as a list -->
      <section v-if="!loading && rows.length" class="-mx-4 md:hidden" :aria-label="t('onboarding.rest')">
        <h2 class="px-4 pb-2 text-caption text-muted">{{ t('onboarding.rest') }}</h2>
        <ol class="border-y border-line bg-surface">
          <li v-for="s in rows.filter((r) => r.id !== active)" :key="s.id" class="border-b border-line-soft last:border-b-0">
            <component :is="s.view.link ? NuxtLink : 'div'" :to="s.view.link ? s.to : undefined" class="flex min-h-14 items-center gap-3 px-4 py-2.5" :data-step="s.id">
              <span
                class="grid size-7 shrink-0 place-items-center rounded-control border text-caption font-semibold"
                :class="s.view.mark === 'done' ? 'border-success bg-success-bg text-success' : 'border-dashed border-outline text-muted'"
              >
                <UiIcon v-if="s.view.mark === 'done'" name="check" :size="14" />
                <span v-else dir="ltr">{{ formatNumber(s.n, locale) }}</span>
              </span>
              <span class="min-w-0 flex-1">
                <span class="block font-medium">{{ t(`onboarding.steps.${s.id}.title`) }}<span v-if="s.view.mark === 'done'" class="sr-only"> ({{ t('home.state.done') }})</span></span>
                <span class="block text-caption text-muted"><bdi :dir="sub(s).ltr ? 'ltr' : undefined">{{ sub(s).text }}</bdi><template v-if="s.view.note"> · {{ t(`home.state.${s.view.note}`) }}</template></span>
              </span>
              <UiIcon v-if="s.view.link" name="chevronRight" :size="16" class="shrink-0 text-muted rtl:-scale-x-100" />
            </component>
          </li>
        </ol>
      </section>

      <OnboardingAside class="md:col-start-2 desk:col-start-3" />
    </div>

    <!-- phone: the step's main action (OnboardingCta moves it here) -->
    <div id="onboarding-cta" class="sticky bottom-0 z-sticky border-t border-line bg-surface px-4 py-2.5 empty:hidden md:hidden [&>*]:w-full" />
  </div>
</template>
