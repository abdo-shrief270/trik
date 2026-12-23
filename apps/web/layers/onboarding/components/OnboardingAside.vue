<script setup lang="ts">
/** Beside every onboarding step: what the workspace gets once setup is done, and where to ask for help. */
const { t } = useI18n()
const card = ref<HTMLElement | null>(null)
useTilt(card)
const BENEFITS = ['confirm', 'deposits', 'profit', 'couriers'] as const
</script>

<template>
  <aside :aria-label="t('onboarding.after.title')" class="min-w-0">
    <div ref="card" class="ui-tilt rounded-card border border-line bg-surface p-4">
      <h2 class="text-title font-semibold">{{ t('onboarding.after.title') }}</h2>
      <ul class="mt-3 space-y-2.5 text-caption">
        <li v-for="b in BENEFITS" :key="b" class="flex gap-2">
          <UiIcon name="check" :size="14" class="mt-0.5 shrink-0 text-success" />
          <span class="min-w-0">{{ t(`onboarding.after.${b}`) }}</span>
        </li>
      </ul>
      <div class="mt-3.5 flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-line-soft pt-3.5">
        <span class="grid size-8 shrink-0 place-items-center rounded-pill bg-indigo-soft text-indigo-strong" aria-hidden="true"><UiIcon name="help" :size="16" /></span>
        <div class="min-w-0 flex-1 text-caption">
          <p class="font-semibold">{{ t('onboarding.help.title') }}</p>
          <p class="text-muted">{{ t('onboarding.help.body') }}</p>
        </div>
        <UiButton to="/support" variant="secondary" size="sm">{{ t('onboarding.help.action') }}</UiButton>
      </div>
    </div>
  </aside>
</template>
