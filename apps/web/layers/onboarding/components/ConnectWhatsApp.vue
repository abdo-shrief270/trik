<script setup lang="ts">
import { problemAction } from '../utils/setupFlow'
import { numberName, numberPhone } from '../../settings/utils/whatsappSetup'

/**
 * Connect WhatsApp (W51), and when it stops, what happened, that nothing was lost, and the one next step (W53). `code`
 * opens it on that problem (the list of problems, a link from support) without anything having been tried here.
 */
const props = withDefaults(defineProps<{ code?: string | null; plain?: boolean }>(), { code: null, plain: false })
const emit = defineEmits<{ connected: []; failed: [f: { code: string; reference: string | null } | null] }>()
const { t, locale } = useI18n()
const { stage, failure, failedAt, reference, provider, number, limit, emailVerified, full, start, finishDemo, again, back } = useWhatsAppConnect()
watch(stage, (s) => { if (s === 'connected') emit('connected') })
watch(failure, (f) => emit('failed', f ? { code: f.code, reference: reference.value } : null))

const shown = computed(() => (stage.value === 'failed' && failure.value ? failure.value.code : stage.value === 'intro' ? props.code : null))
const step = computed(() => (stage.value === 'connected' ? 3 : stage.value === 'intro' && !shown.value ? 1 : 2))
const steps = computed(() => [1, 2, 3].map((n) => ({ n, label: t(`whatsapp.onboard.steps.${n}`), state: n < step.value ? 'done' : n > step.value ? 'todo' : shown.value ? 'failed' : 'current' })))
const words = computed(() => {
  const code = shown.value
  if (!code) return null
  const n = failure.value?.limit ?? limit.value?.limit
  const args = { n: formatNumber(n ?? 0, locale.value), plan: failure.value?.plan ?? limit.value?.plan ?? '' }
  // the numbers are only known from the API's answer or the plan: without them the row's general words
  if ((code === 'plan-number-limit' && (!args.plan || !n)) || (code === 'number-limit' && !n)) return { title: t(`setup.problems.general.${code}.title`), body: t(`setup.problems.general.${code}.body`), next: t(`whatsapp.onboard.failures.${code}.next`, args) }
  return { title: t(`whatsapp.onboard.failures.${code}.title`, args), body: t(`whatsapp.onboard.failures.${code}.body`, args), next: t(`whatsapp.onboard.failures.${code}.next`, args) }
})
const action = computed(() => (shown.value ? problemAction(shown.value) : null))
const providerName = computed(() => (provider.value === 'meta_cloud' ? 'Meta' : provider.value === '360dialog' ? '360dialog' : t('whatsapp.onboard.providerGeneric')))
const demo = reactive({ outcome: 'success', phone: '' })
const outcomes = computed(() => ['success', 'cancelled', 'rejected', 'number_registered', 'token_invalid'].map((o) => ({ value: o, label: t(`whatsapp.onboard.demo.outcomes.${o}`) })))
const NEED = [['number', 'phone'], ['facebook', 'users'], ['details', 'store']] as const
defineExpose({ start })
</script>

<template>
  <div :data-stage="stage">
    <ol class="flex flex-wrap gap-x-5 gap-y-2" :class="plain ? 'border-b border-line px-4 py-3' : 'rounded-card border border-line bg-surface-page px-3.5 py-2.5'" :aria-label="t('whatsapp.onboard.stepsLabel')">
      <li v-for="s in steps" :key="s.n" class="flex items-center gap-2" :aria-current="s.state === 'current' || s.state === 'failed' ? 'step' : undefined">
        <span
          class="grid size-6 shrink-0 place-items-center rounded-pill text-caption font-semibold"
          :class="s.state === 'done' ? 'bg-success-bg text-success' : s.state === 'failed' ? 'bg-danger-bg text-danger' : s.state === 'current' ? 'bg-indigo text-white' : 'bg-surface-sunken text-muted'"
        ><UiIcon v-if="s.state === 'done'" name="check" :size="14" /><UiIcon v-else-if="s.state === 'failed'" name="x" :size="14" /><template v-else>{{ s.n }}</template></span>
        <span :class="s.state === 'current' || s.state === 'failed' ? 'font-semibold' : 'text-muted'">{{ s.label }}</span>
      </li>
    </ol>

    <div :class="plain ? 'p-4' : 'mt-5'">
      <!-- it stopped: why, and what to do next -->
      <div v-if="words && shown" :role="stage === 'failed' ? 'alert' : undefined" :data-failure="shown">
        <div class="flex items-start gap-3">
          <span class="grid size-9 shrink-0 place-items-center rounded-pill bg-danger-bg text-danger"><UiIcon name="alert" :size="18" /></span>
          <div class="min-w-0 flex-1">
            <h3 class="font-semibold">{{ words.title }}</h3>
            <p class="mt-0.5">{{ words.body }}</p>
          </div>
        </div>
        <div class="mt-3 rounded-card border border-line bg-surface-page p-3.5 md:ms-12">
          <p class="font-semibold">{{ t('setup.problems.todo') }}</p>
          <p class="mt-1">{{ words.next }}</p>
        </div>
        <div class="mt-3 flex flex-wrap items-center gap-2 md:ms-12">
          <UiButton v-if="action === 'billing'" to="/settings/billing">{{ t('whatsapp.onboard.actions.billing') }}</UiButton>
          <UiButton v-else-if="action === 'support'" to="/support">{{ t('whatsapp.onboard.actions.support') }}</UiButton>
          <UiButton v-else-if="action === 'account'" to="/settings">{{ t('whatsapp.onboard.email.action') }}</UiButton>
          <UiButton v-else :disabled="!emailVerified || full" data-connect-again @click="stage === 'failed' ? again() : start()"><UiIcon name="refresh" :size="16" />{{ t(stage === 'failed' && action === 'retry' ? 'whatsapp.onboard.actions.retry' : 'whatsapp.onboard.actions.restart') }}</UiButton>
          <UiButton v-if="stage === 'failed'" variant="secondary" @click="back">{{ t('ui.back') }}</UiButton>
          <NuxtLink v-if="!plain" :to="{ path: '/settings/whatsapp-problems', query: { code: shown } }" class="relative ms-auto text-caption text-indigo hit-44 hover:underline">{{ t('whatsapp.onboard.problemsGuide') }}</NuxtLink>
        </div>
        <p v-if="failedAt && stage === 'failed'" class="mt-3 text-caption text-muted md:ms-12">{{ t('setup.problems.stopped', { at: formatTime(failedAt, locale) }) }}</p>
      </div>

      <!-- 1. what is needed -->
      <template v-else-if="stage === 'intro' || stage === 'starting'">
        <h3 class="text-title font-semibold">{{ t('whatsapp.onboard.need.title') }}</h3>
        <ul class="mt-3 flex flex-col gap-4">
          <li v-for="[k, icon] in NEED" :key="k" class="flex gap-3">
            <span class="grid size-8 shrink-0 place-items-center rounded-control bg-indigo-soft text-indigo-strong"><UiIcon :name="icon" :size="16" /></span>
            <span class="min-w-0"><span class="block font-semibold">{{ t(`whatsapp.onboard.need.${k}.title`) }}</span><span class="block text-caption text-muted">{{ t(`whatsapp.onboard.need.${k}.body`) }}</span></span>
          </li>
        </ul>
        <p class="mt-4 text-caption text-muted">{{ t('whatsapp.onboard.need.what') }}</p>
        <UiAlert v-if="!emailVerified" class="mt-4" tone="warning" :title="t('whatsapp.onboard.email.title')">
          {{ t('whatsapp.onboard.email.body') }}
          <template #action><UiButton to="/settings" variant="secondary" size="sm">{{ t('whatsapp.onboard.email.action') }}</UiButton></template>
        </UiAlert>
        <UiAlert v-else-if="full" class="mt-4" tone="warning">
          {{ t(limit?.source === 'plan' ? 'whatsapp.list.limitFullPlan' : 'whatsapp.list.limitFull') }}
          <template #action><UiButton :to="limit?.source === 'plan' ? '/settings/billing' : '/support'" variant="secondary" size="sm">{{ t(limit?.source === 'plan' ? 'whatsapp.onboard.actions.billing' : 'whatsapp.onboard.actions.support') }}</UiButton></template>
        </UiAlert>
        <div class="mt-5 flex flex-wrap items-center gap-3">
          <UiButton :loading="stage === 'starting'" :disabled="!emailVerified || full" data-connect-start @click="start"><UiIcon name="chat" :size="16" />{{ t('whatsapp.onboard.start') }}</UiButton>
          <a :href="helpUrl('connect-whatsapp', locale)" target="_blank" rel="noopener" class="relative inline-flex items-center gap-1.5 text-indigo hit-44 hover:underline"><UiIcon name="book" :size="16" />{{ t('whatsapp.onboard.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
          <UiChip v-if="emailVerified" tone="ok" icon="check" class="ms-auto">{{ t('setup.emailConfirmed') }}</UiChip>
        </div>
      </template>

      <!-- 2. at the provider -->
      <div v-else-if="stage === 'provider' || stage === 'completing'" class="flex items-start gap-3" role="status">
        <UiSpinner class="mt-0.5 shrink-0 text-indigo" />
        <div class="min-w-0">
          <p class="font-semibold">{{ t(stage === 'provider' ? 'whatsapp.onboard.provider.title' : 'whatsapp.onboard.completing.title', { provider: providerName }) }}</p>
          <p class="mt-1 text-muted">{{ t(stage === 'provider' ? 'whatsapp.onboard.provider.body' : 'whatsapp.onboard.completing.body') }}</p>
        </div>
      </div>
      <form v-else-if="stage === 'demo'" class="flex flex-col gap-4" novalidate @submit.prevent="finishDemo(demo.outcome, demo.phone)">
        <UiAlert tone="info" :title="t('whatsapp.onboard.demo.title')">{{ t('whatsapp.onboard.demo.body') }}</UiAlert>
        <div class="grid gap-3 md:grid-cols-2">
          <UiSelect v-model="demo.outcome" :label="t('whatsapp.onboard.demo.outcome')" :options="outcomes" />
          <UiInput v-model="demo.phone" type="tel" inputmode="tel" dir="ltr" :label="t('whatsapp.onboard.demo.phone')" placeholder="+20 10 1234 5678" />
        </div>
        <div class="flex gap-2"><UiButton type="submit">{{ t('whatsapp.onboard.demo.finish') }}</UiButton><UiButton variant="secondary" @click="back">{{ t('ui.back') }}</UiButton></div>
      </form>

      <!-- 3. connected: check that messages arrive -->
      <div v-else-if="stage === 'connected' && number">
        <UiAlert tone="success" :title="t('whatsapp.connected')" live="polite"><bdi>{{ numberName(number) }}</bdi><template v-if="number.label"> · <span dir="ltr">{{ numberPhone(number) }}</span></template></UiAlert>
        <h3 class="mt-4 font-semibold">{{ t('whatsapp.testMessage.title') }}</h3>
        <p class="mt-1 mb-3 text-muted">{{ t(number.webhook_verified_at ? 'whatsapp.testMessage.doneBody' : 'whatsapp.testMessage.body') }}</p>
        <WaTestMessage :number="number" />
      </div>
    </div>
  </div>
</template>
