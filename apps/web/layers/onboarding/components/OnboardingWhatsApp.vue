<script setup lang="ts">
import { limitReached, numberName, numberPhone, qualityKey, tierLimit } from '../../settings/utils/whatsappSetup'
import { miniSteps, nextOnboardingStep, type OnboardingStep } from '../utils/onboarding'

/**
 * Onboarding, step "Connect WhatsApp" (W51): what is needed, the provider's signup, every way it can stop with its
 * fix (the same failures as Settings › WhatsApp), the check that messages arrive, and the test number for someone
 * who is not ready. Where "Connect WhatsApp" is not turned on for the workspace, the step leads to Settings.
 */
const props = defineProps<{ steps: OnboardingStep[]; step: OnboardingStep }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn, pending: featuresPending } = useFeatures()
const { active, limit, loaded, reload } = useWhatsAppNumbers()
const flow = useWaConnect({ origin: 'onboarding' })
const { setup } = useOnboarding()

const canManage = computed(() => can('whatsapp.numbers.manage'))
const guided = computed(() => optIn('whatsapp_onboarding'))
const emailVerified = computed(() => session.user?.email_verified !== false)
const full = computed(() => limitReached(limit.value))
const real = computed(() => active.value.find((n) => !n.test) ?? null)
const testNumber = computed(() => active.value.find((n) => n.test) ?? null)
/** The number this step is about: the one just connected, else the workspace's real number. */
const number = computed(() => flow.connected.value ?? real.value)
const inFlow = computed(() => flow.stage.value !== 'intro')
/** Connected before this visit (or a moment ago): the step shows the number, not the signup. */
const done = computed(() => !!number.value && (flow.stage.value === 'intro' || flow.stage.value === 'connected'))
const verified = computed(() => !!number.value?.webhook_verified_at)
const states = computed(() => (done.value ? miniSteps('connected', null, verified.value) : miniSteps(flow.stage.value, flow.failure.value?.code ?? null)))
const next = computed(() => nextOnboardingStep(props.steps, 'whatsapp'))
const template = computed(() => setup.value.find((s) => s.id === 'template')?.state ?? 'unknown')

onMounted(() => {
  void reload()
  flow.handleReturn()
})
// a number was connected: the steps and the progress follow
watch(() => flow.stage.value, (s) => s === 'connected' && emit('changed'))

const resumable = ref(false)
onMounted(() => (resumable.value = flow.stage.value === 'intro' && flow.resumable()))

const providerName = computed(() => (flow.provider.value === 'meta_cloud' ? 'Meta' : flow.provider.value === '360dialog' ? '360dialog' : t('whatsapp.onboard.providerGeneric')))

// the demo provider (outside production)
const DEMO_OUTCOMES = ['success', 'cancelled', 'rejected', 'number_registered', 'token_invalid'] as const
const demo = reactive({ outcome: 'success' as string, phone: '' })
const demoOptions = computed(() => DEMO_OUTCOMES.map((o) => ({ value: o, label: t(`whatsapp.onboard.demo.outcomes.${o}`) })))

// the test number (#268): try everything without WhatsApp
const creating = ref(false)
async function createTest() {
  if (creating.value) return
  creating.value = true
  try {
    await call(useApi().POST('/whatsapp/test-number', { params: inWorkspaceOnce() }))
    toast.success(t('whatsapp.testNumber.created'))
    await reload()
    emit('changed')
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    creating.value = false
  }
}

const NEEDS = [['number', 'phone'], ['facebook', 'users'], ['details', 'note']] as const
/** "Quality: Green · 1,000 customers in 24 hours", from the number's health as WhatsApp reports it. */
const health = computed(() => {
  const h = number.value?.health
  if (!h) return []
  const parts: string[] = []
  if (h.quality_rating) parts.push(`${t('whatsapp.health.qualityLabel')}: ${t(`whatsapp.health.quality.${qualityKey(h.quality_rating)}`)}`)
  const tier = tierLimit(h.messaging_tier)
  if (typeof tier === 'number') parts.push(t('whatsapp.health.limitValue', { n: formatNumber(tier, locale.value) }))
  else if (tier === null) parts.push(t('whatsapp.health.limitNone'))
  return parts
})
</script>

<template>
  <div class="space-y-4" data-step-panel="whatsapp" :data-stage="flow.stage.value">
    <OnboardingBanner v-if="done && number" icon="chat" :title="t('onboarding.whatsapp.connectedTitle')">
      <bdi>{{ numberName(number) }}</bdi><template v-if="number.label || number.verified_name"> · <bdi dir="ltr">{{ numberPhone(number) }}</bdi></template>
      <template v-if="number.test"> · {{ t('whatsapp.list.testNote') }}</template>
      <template v-for="p in health" :key="p"> · {{ p }}</template>
    </OnboardingBanner>

    <section class="rounded-card border border-line bg-surface p-4 md:p-6 max-md:border-transparent max-md:bg-transparent max-md:p-0" aria-labelledby="onboarding-step-title">
      <p class="text-caption text-muted">{{ t('onboarding.stepOf', { n: formatNumber(step.n, locale), total: formatNumber(steps.length, locale) }) }}</p>
      <h1 id="onboarding-step-title" class="mt-1 font-display text-h1 font-bold tracking-tight">{{ t(done ? 'onboarding.whatsapp.doneTitle' : 'whatsapp.onboard.title') }}</h1>
      <p class="mt-1.5 max-w-2xl text-muted">{{ t(done ? 'onboarding.whatsapp.doneSub' : 'whatsapp.onboard.sub') }}</p>

      <OnboardingWaSteps v-if="guided || done" class="mt-4" :states="states" />

      <!-- connected: check that messages arrive, then on to the next step -->
      <div v-if="done && number" class="mt-5">
        <div v-if="!number.test && canManage && guided" class="rounded-card border border-line-soft bg-surface-page p-4 max-md:bg-surface">
          <h2 class="font-semibold">{{ t('whatsapp.testMessage.title') }}</h2>
          <p class="mt-1 mb-3 text-body text-muted">{{ t(verified ? 'whatsapp.testMessage.doneBody' : 'whatsapp.testMessage.body') }}</p>
          <WaTestMessage :number="number" />
        </div>
        <p v-if="template === 'pending' || template === 'todo'" class="mt-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-body">
          <UiChip :tone="template === 'pending' ? 'info' : 'warn'" :icon="template === 'pending' ? 'clock' : 'alert'">{{ t(template === 'pending' ? 'home.state.pending' : 'home.state.todo') }}</UiChip>
          <span class="text-muted">{{ t('home.steps.template.body') }}</span>
          <NuxtLink v-if="can('whatsapp.templates.view')" :to="{ path: '/settings/whatsapp', query: { tab: 'templates' } }" class="font-medium text-indigo hover:underline">{{ t('whatsapp.onboard.nextTemplates') }}</NuxtLink>
        </p>
        <div class="mt-5 flex flex-wrap items-center gap-2.5 max-md:hidden">
          <OnboardingCta>
            <UiButton v-if="next" :to="next.to" size="lg" data-continue>{{ t('onboarding.continue', { step: t(`onboarding.steps.${next.id}.short`) }) }}<UiIcon name="chevronRight" :size="16" /></UiButton>
            <UiButton v-else to="/onboarding" size="lg" data-continue>{{ t('onboarding.finish') }}</UiButton>
          </OnboardingCta>
          <UiButton to="/settings/whatsapp" variant="secondary" size="lg">{{ t('onboarding.whatsapp.manage') }}</UiButton>
        </div>
      </div>

      <!-- not turned on here: the number is connected in Settings, with the provider's details -->
      <div v-else-if="!guided" class="mt-5">
        <UiSkeletonRows v-if="featuresPending" shape="lines" :rows="3" />
        <template v-else>
          <p class="max-w-2xl text-body">{{ t(canManage ? 'onboarding.whatsapp.legacy' : 'whatsapp.list.noneReadOnly') }}</p>
          <div v-if="canManage" class="mt-4 max-md:hidden">
            <OnboardingCta><UiButton to="/settings/whatsapp" size="lg" icon="chat">{{ t('onboarding.whatsapp.legacyAction') }}</UiButton></OnboardingCta>
          </div>
        </template>
      </div>

      <!-- 1. what is needed -->
      <div v-else-if="flow.stage.value === 'intro' || flow.stage.value === 'starting'" class="mt-5">
        <div class="max-md:rounded-card max-md:border max-md:border-line max-md:bg-surface max-md:p-4">
          <h2 class="text-title font-semibold">{{ t('whatsapp.onboard.need.title') }}</h2>
          <ul class="mt-3 space-y-3.5 max-md:space-y-0 max-md:divide-y max-md:divide-line-soft">
            <li v-for="[k, icon] in NEEDS" :key="k" class="flex gap-3 max-md:py-3 max-md:first:pt-0">
              <span class="grid size-8 shrink-0 place-items-center rounded-control bg-indigo-soft text-indigo-strong max-md:bg-surface-sunken max-md:text-soft"><UiIcon :name="icon" :size="16" /></span>
              <span class="min-w-0">
                <span class="block font-semibold">{{ t(`whatsapp.onboard.need.${k}.title`) }}</span>
                <span class="block text-caption text-muted">{{ t(`whatsapp.onboard.need.${k}.body`) }}</span>
              </span>
            </li>
          </ul>
          <p class="mt-4 text-caption text-muted max-md:border-t max-md:border-line-soft max-md:pt-3">{{ t('whatsapp.onboard.need.what') }}</p>

          <UiAlert v-if="!canManage" class="mt-4" tone="info" :title="t('onboarding.noAccess.title')" data-no-access>{{ t('whatsapp.list.noneReadOnly') }}</UiAlert>
          <UiAlert v-else-if="!emailVerified" class="mt-4" tone="warning" :title="t('whatsapp.onboard.email.title')">
            {{ t('whatsapp.onboard.email.body') }}
            <template #action><UiButton to="/settings" variant="secondary" size="sm">{{ t('whatsapp.onboard.email.action') }}</UiButton></template>
          </UiAlert>
          <UiAlert v-else-if="full" class="mt-4" tone="warning" :title="t(limit?.plan ? 'whatsapp.list.limitPlan' : 'whatsapp.list.limit', { used: formatNumber(limit?.used ?? 0, locale), limit: formatNumber(limit?.limit ?? 0, locale), plan: limit?.plan ?? '' })" data-limit-full>
            {{ t(limit?.source === 'plan' ? 'whatsapp.list.limitFullPlan' : 'whatsapp.list.limitFull') }}
            <template #action>
              <UiButton v-if="limit?.source === 'plan'" to="/settings/billing" variant="secondary" size="sm">{{ t('whatsapp.onboard.actions.billing') }}</UiButton>
              <UiButton v-else to="/support" variant="secondary" size="sm">{{ t('whatsapp.onboard.actions.support') }}</UiButton>
            </template>
          </UiAlert>
          <p v-else-if="resumable" class="mt-4 text-caption text-muted">{{ t('whatsapp.onboard.resumable') }}</p>

          <div class="mt-5 flex flex-wrap items-center gap-x-4 gap-y-2.5 max-md:mt-4">
            <div v-if="canManage" class="max-md:hidden">
              <OnboardingCta>
                <UiButton size="lg" icon="chat" :loading="flow.stage.value === 'starting'" :disabled="!emailVerified || full || !loaded" data-connect-start @click="flow.start">{{ t('whatsapp.onboard.start') }}</UiButton>
              </OnboardingCta>
            </div>
            <a :href="helpUrl('connect-whatsapp', locale)" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-1.5 text-body font-medium text-indigo hover:underline max-md:order-2 max-md:rounded-control max-md:border max-md:border-outline max-md:px-3.5 max-md:text-ink">
              <UiIcon name="book" :size="14" />{{ t('whatsapp.onboard.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
            </a>
            <UiChip v-if="session.user?.email_verified" tone="ok" icon="check" class="ms-auto max-md:order-1 max-md:ms-0 max-md:me-auto">{{ t('onboarding.whatsapp.emailConfirmed') }}</UiChip>
          </div>
        </div>
      </div>

      <!-- 2. at the provider -->
      <div v-else-if="flow.stage.value === 'provider' || flow.stage.value === 'completing'" class="mt-5 flex items-start gap-3" role="status">
        <UiSpinner class="mt-0.5 shrink-0 text-indigo" />
        <div class="min-w-0">
          <p class="font-semibold">{{ t(flow.stage.value === 'provider' ? 'whatsapp.onboard.provider.title' : 'whatsapp.onboard.completing.title', { provider: providerName }) }}</p>
          <p class="mt-0.5 text-body text-muted">{{ t(flow.stage.value === 'provider' ? 'whatsapp.onboard.provider.body' : 'whatsapp.onboard.completing.body') }}</p>
        </div>
      </div>

      <form v-else-if="flow.stage.value === 'demo'" class="mt-5 space-y-4" novalidate @submit.prevent="flow.finishDemo(demo.outcome, demo.phone)">
        <UiAlert tone="info" :title="t('whatsapp.onboard.demo.title')">{{ t('whatsapp.onboard.demo.body') }}</UiAlert>
        <div class="grid gap-4 sm:grid-cols-2">
          <UiSelect v-model="demo.outcome" :label="t('whatsapp.onboard.demo.outcome')" :options="demoOptions" />
          <UiInput v-model="demo.phone" type="tel" inputmode="tel" dir="ltr" :label="t('whatsapp.onboard.demo.phone')" placeholder="+20 10 1234 5678" />
        </div>
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit">{{ t('whatsapp.onboard.demo.finish') }}</UiButton>
          <UiButton variant="secondary" @click="flow.back">{{ t('ui.back') }}</UiButton>
        </div>
      </form>

      <!-- it did not work: why, and what to do next -->
      <OnboardingWaFailure v-else-if="flow.stage.value === 'failed' && flow.failure.value" class="mt-5" :failure="flow.failure.value" :limit="limit" :can-manage="canManage" problems-link @again="flow.again" @back="flow.back" />
    </section>

    <!-- not ready yet: the test number -->
    <section v-if="guided && !real && !inFlow && (canManage || testNumber)" class="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-card border border-line bg-surface p-4" aria-labelledby="onboarding-test-title" data-test-number>
      <span class="grid size-9 shrink-0 place-items-center rounded-card bg-surface-sunken text-soft max-md:hidden"><UiIcon name="flask" :size="18" /></span>
      <div class="min-w-0 flex-1 basis-64">
        <h2 id="onboarding-test-title" class="font-semibold">{{ t('onboarding.whatsapp.notReady') }}</h2>
        <p class="mt-0.5 text-caption text-muted">{{ t(testNumber ? 'onboarding.whatsapp.testHave' : 'onboarding.whatsapp.testBody') }}</p>
      </div>
      <UiButton v-if="testNumber" to="/settings/whatsapp" variant="secondary" class="max-md:w-full">{{ t('onboarding.whatsapp.testOpen') }}</UiButton>
      <UiButton v-else variant="secondary" icon="flask" class="max-md:w-full" :loading="creating" data-create-test @click="createTest">{{ t('whatsapp.testNumber.create') }}</UiButton>
    </section>

    <OnboardingMetaNote />
  </div>
</template>
