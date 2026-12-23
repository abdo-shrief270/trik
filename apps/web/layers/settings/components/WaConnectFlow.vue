<script setup lang="ts">
import { listenToWindowMessages, loadFacebookSdk } from '../utils/facebookSdk'
import {
  RETURN_PARAMS,
  clearPending,
  limitReached,
  localFailure,
  numberName,
  numberPhone,
  onboardingFailure,
  readOnboardingReturn,
  readPending,
  runMetaSignup,
  savePending,
  type NumberLimit,
  type OnboardingFailure,
  type WaNumber,
} from '../utils/whatsappSetup'

/**
 * "Connect WhatsApp" (#48): what is needed, the provider's signup (a redirect to 360dialog, Meta's Embedded Signup
 * when the API says Meta, or the demo provider outside production), the return with the one-time state, every way
 * it can fail with its next step, and the check that messages arrive.
 *
 *   intro → starting → provider (away, or the popup is open) → completing → connected
 *                                      ↘ demo (no real provider here) ↗        ↘ failed
 */
const props = defineProps<{
  /** The numbers used against the plan (or Trik's ceiling). */
  limit: NumberLimit | null
  /** The workspace has a real number already: the card can be closed. */
  closable: boolean
  /** The workspace has a test number already (the hint under the intro changes). */
  hasTestNumber?: boolean
}>()
const emit = defineEmits<{ connected: [number: WaNumber]; close: []; templates: [] }>()

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { reload, byId } = useWhatsAppNumbers()

type Stage = 'intro' | 'starting' | 'provider' | 'demo' | 'completing' | 'failed' | 'connected'
const stage = ref<Stage>('intro')
const failure = ref<OnboardingFailure | null>(null)
const provider = ref('')
const connected = ref<WaNumber | null>(null)
/** The last complete call, kept so "Try again" repeats it when the provider was down. */
let attempt: { id: string; body: Record<string, unknown> } | null = null

const store = () => (import.meta.client ? window.sessionStorage : null)
const ws = () => session.workspaceId ?? ''
const emailVerified = computed(() => session.user?.email_verified !== false)
const full = computed(() => limitReached(props.limit))
const step = computed(() => (stage.value === 'intro' ? 1 : stage.value === 'connected' ? 3 : 2))
const liveNumber = computed(() => (connected.value ? byId(connected.value.id) ?? connected.value : null))

function fail(f: OnboardingFailure) {
  failure.value = f
  stage.value = 'failed'
}
function failWith(e: unknown) {
  const f = onboardingFailure(e instanceof ApiError ? e.problem : toProblem(0, null))
  // a signup that can still be finished stays in this browser; anything else is over
  if (f.action !== 'retry') {
    clearPending(store(), ws())
    attempt = null
  }
  fail(f)
}

async function start() {
  if (stage.value === 'starting' || stage.value === 'completing') return
  stage.value = 'starting'
  failure.value = null
  attempt = null
  try {
    const { data } = await call(useApi().POST('/whatsapp/onboarding', { params: inWorkspaceOnce(), body: {} }))
    provider.value = data.provider
    savePending(store(), ws(), { id: data.id, state: data.state ?? '', provider: data.provider, expiresAt: data.expires_at ?? null })
    const launch = data.launch
    if (launch?.kind === 'redirect' && launch.url && /^https:\/\//i.test(launch.url)) {
      stage.value = 'provider'
      window.location.assign(launch.url)
    } else if (launch?.kind === 'embedded_signup') {
      stage.value = 'provider'
      await meta(data.id, data.state ?? '', launch.config ?? {})
    } else if (launch?.kind === 'instant') {
      stage.value = 'demo'
    } else {
      clearPending(store(), ws())
      fail(localFailure('sdk-blocked'))
    }
  } catch (e) {
    failWith(e)
  }
}

async function meta(id: string, state: string, config: Record<string, unknown>) {
  let result: Awaited<ReturnType<typeof runMetaSignup>>
  try {
    result = await runMetaSignup(config, { loadSdk: loadFacebookSdk, listen: listenToWindowMessages })
  } catch {
    clearPending(store(), ws())
    return fail(localFailure('sdk-blocked'))
  }
  await complete(id, result ? { state, ...result } : { state, error: 'cancelled' })
}

async function complete(id: string, body: Record<string, unknown>) {
  stage.value = 'completing'
  attempt = { id, body }
  try {
    const { data } = await call(useApi().POST('/whatsapp/onboarding/{onboarding}/complete', { params: { ...inWorkspaceOnce(), path: { onboarding: id } }, body: body as { state: string } }))
    clearPending(store(), ws())
    attempt = null
    await reload()
    connected.value = data.number ?? null
    stage.value = 'connected'
    if (data.number) emit('connected', data.number)
  } catch (e) {
    failWith(e)
  }
}

// The demo provider (outside production): nothing leaves Trik, so the person picks how the signup ends.
const DEMO_OUTCOMES = ['success', 'cancelled', 'rejected', 'number_registered', 'token_invalid'] as const
const demo = reactive({ outcome: 'success' as string, phone: '' })
const demoOptions = computed(() => DEMO_OUTCOMES.map((o) => ({ value: o, label: t(`whatsapp.onboard.demo.outcomes.${o}`) })))
function finishDemo() {
  const pending = readPending(store(), ws())
  if (!pending) return fail(localFailure('state-missing'))
  const phone = toWesternDigits(demo.phone).replace(/\D/g, '')
  void complete(pending.id, { state: pending.state, outcome: demo.outcome, ...(phone ? { phone } : {}) })
}

function again() {
  if (failure.value?.action === 'retry' && attempt) void complete(attempt.id, attempt.body)
  else void start()
}
function back() {
  failure.value = null
  stage.value = 'intro'
}

// The provider sent the person back here: believe the address only with the state this browser kept.
onMounted(() => {
  const back = readOnboardingReturn(route.query as Record<string, unknown>, readPending(store(), ws()))
  if (back.kind === 'none') return
  void router.replace({ query: Object.fromEntries(Object.entries(route.query).filter(([k]) => !(RETURN_PARAMS as readonly string[]).includes(k))) })
  if (back.kind === 'complete' || back.kind === 'cancelled') void complete(back.id, { ...back.body })
  else if (back.kind === 'expired') {
    clearPending(store(), ws())
    fail(localFailure('onboarding-expired'))
  } else fail(localFailure(back.kind === 'forged' ? 'state-forged' : 'state-missing'))
})

const providerName = computed(() => (provider.value === 'meta_cloud' ? 'Meta' : provider.value === '360dialog' ? '360dialog' : t('whatsapp.onboard.providerGeneric')))
const failureText = computed(() => {
  const f = failure.value
  if (!f) return { title: '', body: '', next: '' }
  const args = { n: formatNumber(f.limit ?? props.limit?.limit ?? 0, locale.value), plan: f.plan ?? props.limit?.plan ?? '' }
  // the plan's name is only known where billing is on
  const code = f.code === 'plan-number-limit' && !args.plan ? 'number-limit' : f.code
  return { title: t(`whatsapp.onboard.failures.${code}.title`, args), body: t(`whatsapp.onboard.failures.${code}.body`, args), next: t(`whatsapp.onboard.failures.${code}.next`, args) }
})
const steps = computed(() => [1, 2, 3].map((n) => ({ n, label: t(`whatsapp.onboard.steps.${n}`), state: n < step.value ? 'done' : n === step.value ? 'current' : 'todo' })))

defineExpose({ start })
</script>

<template>
  <section class="rounded-card border border-line bg-surface" aria-labelledby="wa-connect-title" :data-stage="stage">
    <header class="flex flex-wrap items-start justify-between gap-3 px-5 pt-5 sm:px-4">
      <div class="min-w-0">
        <h3 id="wa-connect-title" class="text-title font-semibold">{{ t('whatsapp.onboard.title') }}</h3>
        <p class="mt-1 text-body text-muted">{{ t('whatsapp.onboard.sub') }}</p>
      </div>
      <UiButton v-if="closable && (stage === 'intro' || stage === 'failed')" variant="ghost" size="sm" @click="emit('close')">{{ t('ui.close') }}</UiButton>
    </header>

    <ol class="mt-4 flex flex-wrap gap-x-5 gap-y-2 border-b border-line px-5 pb-4 text-caption sm:px-4" :aria-label="t('whatsapp.onboard.stepsLabel')">
      <li v-for="s in steps" :key="s.n" class="flex items-center gap-2" :aria-current="s.state === 'current' ? 'step' : undefined">
        <span
          class="grid size-6 shrink-0 place-items-center rounded-chip text-caption font-semibold"
          :class="s.state === 'done' ? 'bg-success-bg text-success' : s.state === 'current' ? 'bg-indigo text-white' : 'bg-surface-sunken text-muted'"
        >
          <UiIcon v-if="s.state === 'done'" name="check" :size="14" />
          <span v-else dir="ltr">{{ s.n }}</span>
        </span>
        <span :class="s.state === 'current' ? 'font-semibold text-ink' : 'text-muted'">{{ s.label }}</span>
      </li>
    </ol>

    <div class="px-5 py-5 sm:px-4">
      <!-- 1. what is needed -->
      <template v-if="stage === 'intro' || stage === 'starting'">
        <h4 class="font-semibold">{{ t('whatsapp.onboard.need.title') }}</h4>
        <ul class="mt-3 space-y-3">
          <li v-for="k in ['number', 'facebook', 'details'] as const" :key="k" class="flex gap-3">
            <span class="grid size-9 shrink-0 place-items-center rounded-control bg-indigo-soft text-indigo"><UiIcon :name="k === 'number' ? 'phone' : k === 'facebook' ? 'building' : 'note'" :size="16" /></span>
            <span class="min-w-0">
              <span class="block font-semibold">{{ t(`whatsapp.onboard.need.${k}.title`) }}</span>
              <span class="block text-body text-muted">{{ t(`whatsapp.onboard.need.${k}.body`) }}</span>
            </span>
          </li>
        </ul>
        <p class="mt-4 text-body text-muted">{{ t('whatsapp.onboard.need.what') }}</p>

        <UiAlert v-if="!emailVerified" class="mt-4" tone="warning" :title="t('whatsapp.onboard.email.title')">
          {{ t('whatsapp.onboard.email.body') }}
          <template #action><UiButton to="/settings/profile" variant="secondary" size="sm">{{ t('whatsapp.onboard.email.action') }}</UiButton></template>
        </UiAlert>
        <UiAlert v-else-if="full" class="mt-4" tone="warning" :title="t(limit?.plan ? 'whatsapp.list.limitPlan' : 'whatsapp.list.limit', { used: formatNumber(limit?.used ?? 0, locale), limit: formatNumber(limit?.limit ?? 0, locale), plan: limit?.plan ?? '' })" data-limit-full>
          {{ t(limit?.source === 'plan' ? 'whatsapp.list.limitFullPlan' : 'whatsapp.list.limitFull') }}
          <template #action>
            <UiButton v-if="limit?.source === 'plan'" to="/settings/billing" variant="secondary" size="sm">{{ t('whatsapp.onboard.actions.billing') }}</UiButton>
            <UiButton v-else to="/support" variant="secondary" size="sm">{{ t('whatsapp.onboard.actions.support') }}</UiButton>
          </template>
        </UiAlert>
        <div class="mt-5 flex flex-wrap items-center gap-3">
          <UiButton :loading="stage === 'starting'" :disabled="!emailVerified || full" data-connect-start @click="start">{{ t('whatsapp.onboard.start') }}</UiButton>
          <a :href="helpUrl('connect-whatsapp', locale)" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-1.5 text-body font-semibold text-indigo hover:underline">
            {{ t('whatsapp.onboard.guide') }}<UiIcon name="externalLink" :size="14" /><span class="sr-only">{{ t('ui.newTab') }}</span>
          </a>
        </div>
        <p class="mt-3 text-caption text-muted">{{ t(hasTestNumber ? 'whatsapp.onboard.tryTestHave' : 'whatsapp.onboard.tryTest') }}</p>
      </template>

      <!-- 2. at the provider -->
      <div v-else-if="stage === 'provider' || stage === 'completing'" class="flex items-start gap-3" role="status">
        <UiSpinner class="mt-0.5 shrink-0 text-indigo" />
        <div class="min-w-0">
          <p class="font-semibold">{{ t(stage === 'provider' ? 'whatsapp.onboard.provider.title' : 'whatsapp.onboard.completing.title', { provider: providerName }) }}</p>
          <p class="mt-1 text-body text-muted">{{ t(stage === 'provider' ? 'whatsapp.onboard.provider.body' : 'whatsapp.onboard.completing.body') }}</p>
        </div>
      </div>

      <form v-else-if="stage === 'demo'" class="space-y-4" novalidate @submit.prevent="finishDemo">
        <UiAlert tone="info" :title="t('whatsapp.onboard.demo.title')">{{ t('whatsapp.onboard.demo.body') }}</UiAlert>
        <div class="grid gap-4 sm:grid-cols-2">
          <UiSelect v-model="demo.outcome" :label="t('whatsapp.onboard.demo.outcome')" :options="demoOptions" />
          <UiInput v-model="demo.phone" type="tel" inputmode="tel" dir="ltr" :label="t('whatsapp.onboard.demo.phone')" placeholder="+20 10 1234 5678" />
        </div>
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit">{{ t('whatsapp.onboard.demo.finish') }}</UiButton>
          <UiButton variant="secondary" @click="back">{{ t('ui.back') }}</UiButton>
        </div>
      </form>

      <!-- it did not work: why, and what to do next -->
      <div v-else-if="stage === 'failed' && failure" role="alert" :data-failure="failure.code">
        <div class="flex items-start gap-3">
          <span class="grid size-9 shrink-0 place-items-center rounded-control bg-danger-bg text-danger"><UiIcon name="alert" :size="16" /></span>
          <div class="min-w-0">
            <p class="font-semibold">{{ failureText.title }}</p>
            <p class="mt-1 text-body">{{ failureText.body }}</p>
            <p class="mt-2 text-body text-muted"><span class="font-semibold text-ink">{{ t('whatsapp.onboard.next') }}</span> {{ failureText.next }}</p>
          </div>
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-2 ps-12">
          <UiButton v-if="failure.action === 'billing'" to="/settings/billing">{{ t('whatsapp.onboard.actions.billing') }}</UiButton>
          <UiButton v-else-if="failure.action === 'support'" to="/support">{{ t('whatsapp.onboard.actions.support') }}</UiButton>
          <UiButton v-else data-connect-again @click="again">{{ t(failure.action === 'retry' ? 'whatsapp.onboard.actions.retry' : 'whatsapp.onboard.actions.restart') }}</UiButton>
          <UiButton variant="secondary" @click="back">{{ t('ui.back') }}</UiButton>
          <a :href="helpUrl('whatsapp-problems', locale)" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-1.5 px-2 text-body font-semibold text-indigo hover:underline">
            {{ t('whatsapp.onboard.problemsGuide') }}<UiIcon name="externalLink" :size="14" /><span class="sr-only">{{ t('ui.newTab') }}</span>
          </a>
        </div>
      </div>

      <!-- 3. connected: check that messages arrive -->
      <div v-else-if="stage === 'connected'">
        <div class="flex items-start gap-3" role="status">
          <span class="grid size-9 shrink-0 place-items-center rounded-control bg-success-bg text-success"><UiIcon name="checkCircle" :size="16" /></span>
          <div class="min-w-0">
            <p class="font-semibold">{{ t('whatsapp.connected') }}</p>
            <p v-if="liveNumber" class="mt-1 text-body text-muted">
              <bdi>{{ numberName(liveNumber) }}</bdi>
              <template v-if="liveNumber.label"> · <span dir="ltr">{{ numberPhone(liveNumber) }}</span></template>
            </p>
          </div>
        </div>
        <div v-if="liveNumber" class="mt-5 rounded-control border border-line bg-surface-sunken p-4">
          <h4 class="font-semibold">{{ t('whatsapp.testMessage.title') }}</h4>
          <p class="mt-1 mb-3 text-body text-muted">{{ t(liveNumber.webhook_verified_at ? 'whatsapp.testMessage.doneBody' : 'whatsapp.testMessage.body') }}</p>
          <WaTestMessage :number="liveNumber" />
        </div>
        <div class="mt-5 flex flex-wrap gap-2">
          <UiButton data-connect-done @click="emit('templates')">{{ t('whatsapp.onboard.nextTemplates') }}</UiButton>
          <UiButton variant="secondary" @click="emit('close')">{{ t('whatsapp.done') }}</UiButton>
        </div>
      </div>
    </div>
  </section>
</template>
