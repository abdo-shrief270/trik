<script setup lang="ts">
import { cancelDate, type Subscription } from '../utils/billing'

/** S33, the other way out: cancelling at the end of the period, with what keeps working and what stops. */
const props = defineProps<{ sub: Subscription }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t, locale } = useI18n()
const explain = useBillingError()
const { busy, run } = useSettingsAction()
const day = computed(() => formatDate(cancelDate(props.sub), locale.value, 'long'))
async function cancel() {
  if (await run('cancel', () => call(useApi().POST('/billing/subscription/cancel', { params: inWorkspace() })), t('billing.cancel.done', { date: day.value }), (e) => explain(e))) emit('changed')
}
</script>

<template>
  <SettingsCard id="cancel" :title="t('billing.cancel.title')" :description="t('billing.cancel.hint')" padded>
    <template #actions><UiButton icon="x" size="sm" variant="ghost" :label="t('ui.close')" @click="emit('close')" /></template>
    <p>{{ t('settingsUi.billing.cancelBody', { date: day }) }}</p>
    <div class="mt-4 grid gap-4 md:grid-cols-2">
      <section>
        <h3 class="text-caption font-semibold text-muted">{{ t('settingsUi.billing.keeps', { date: day }) }}</h3>
        <ul class="mt-1.5 flex flex-col gap-1.5"><li v-for="i in 3" :key="i" class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" />{{ t(`settingsUi.billing.keep${i}`) }}</li></ul>
      </section>
      <section>
        <h3 class="text-caption font-semibold text-muted">{{ t('settingsUi.billing.stops', { date: day }) }}</h3>
        <ul class="mt-1.5 flex flex-col gap-1.5"><li class="flex gap-2"><UiIcon name="x" :size="16" class="mt-0.5 shrink-0 text-danger" />{{ t('settingsUi.billing.stop1') }}</li></ul>
      </section>
    </div>
    <div class="mt-5 flex flex-wrap items-center gap-2">
      <UiButton variant="secondary" @click="emit('close')">{{ t('billing.cancel.keep') }}</UiButton>
      <UiButton variant="danger" :loading="busy === 'cancel'" @click="cancel">{{ t('billing.cancel.confirm') }}</UiButton>
    </div>
  </SettingsCard>
</template>
