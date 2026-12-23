<script setup lang="ts">
import type { NumberLimit } from '../../settings/utils/whatsappSetup'
import type { ConnectFailure } from '../composables/useWaConnect'
import { problemAction, problemRow } from '../utils/onboarding'

/**
 * Why connecting the number stopped, and the one next step (W53's card; also inside onboarding's WhatsApp step).
 * The words are the connect flow's own (`whatsapp.onboard.failures.*`), so Settings and onboarding say the same.
 */
const props = defineProps<{
  failure: ConnectFailure
  limit: NumberLimit | null
  /** May this person start again (`whatsapp.numbers.manage`)? Without it the failure is explained, with no button. */
  canManage: boolean
  /** Link to the list of every problem (not on the problems page itself). */
  problemsLink?: boolean
}>()
const emit = defineEmits<{ again: []; back: [] }>()
const { t, locale } = useI18n()
const { enabled } = useFeatures()

const text = computed(() => {
  const f = props.failure
  const args = { n: formatNumber(f.limit ?? props.limit?.limit ?? 0, locale.value), plan: f.plan ?? props.limit?.plan ?? '' }
  // the plan's name is only known where billing is on
  const code = f.code === 'plan-number-limit' && !args.plan ? 'number-limit' : f.code
  return { title: t(`whatsapp.onboard.failures.${code}.title`, args), body: t(`whatsapp.onboard.failures.${code}.body`, args), next: t(`whatsapp.onboard.failures.${code}.next`, args) }
})
const action = computed(() => {
  const a = problemAction(props.failure.code)
  // "See plans" needs the billing pages
  return a === 'billing' && !enabled('billing') ? 'support' : a
})
const stopped = computed(() => t('onboarding.problems.stoppedAt', { time: shortTime(props.failure.at, locale.value) }))
</script>

<template>
  <!-- one stable sentence is announced (the title); the time below it is outside the live region -->
  <div :data-failure="failure.code">
    <div class="flex items-start gap-3">
      <span class="grid size-9 shrink-0 place-items-center rounded-pill bg-danger-bg text-danger"><UiIcon name="alert" :size="18" /></span>
      <div class="min-w-0 flex-1">
        <p class="font-semibold" role="alert">{{ text.title }}</p>
        <p class="mt-0.5 text-body">{{ text.body }}</p>
        <div class="mt-3 rounded-card border border-line-soft bg-surface-page px-3.5 py-3">
          <p class="font-semibold">{{ t('onboarding.problems.whatToDo') }}</p>
          <p class="mt-1 text-body">{{ text.next }}</p>
        </div>
        <div class="mt-3.5 flex flex-wrap items-center gap-2">
          <UiButton v-if="action === 'billing'" to="/settings/billing">{{ t('whatsapp.onboard.actions.billing') }}</UiButton>
          <UiButton v-else-if="action === 'support'" to="/support">{{ t('whatsapp.onboard.actions.support') }}</UiButton>
          <UiButton v-else-if="action === 'account'" to="/settings">{{ t('whatsapp.onboard.email.action') }}</UiButton>
          <UiButton v-else-if="canManage" icon="refresh" data-connect-again @click="emit('again')">{{ t(action === 'retry' ? 'whatsapp.onboard.actions.retry' : 'whatsapp.onboard.actions.restart') }}</UiButton>
          <UiButton v-if="canManage" variant="secondary" @click="emit('back')">{{ t('onboarding.problems.otherNumber') }}</UiButton>
          <NuxtLink v-if="problemsLink" :to="{ path: '/settings/whatsapp/problems', query: { code: problemRow(failure.code) ?? undefined } }" class="ms-auto inline-flex min-h-11 items-center gap-1.5 text-body font-medium text-indigo hover:underline">
            <UiIcon name="book" :size="14" />{{ t('whatsapp.onboard.problemsGuide') }}
          </NuxtLink>
        </div>
      </div>
    </div>
    <p class="mt-4 border-t border-line-soft pt-3 text-caption text-muted">{{ stopped }} · {{ t('onboarding.problems.nothingChanged') }}</p>
  </div>
</template>
