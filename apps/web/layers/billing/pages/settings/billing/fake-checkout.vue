<script setup lang="ts">
import { forgetCheckout, isFakeCheckout } from '../../../utils/billing'

/**
 * The fake gateway's checkout (development, demos and the System Lab): where the API sends the browser when its
 * gateway is `fake`. No money moves. It shows only for a payment the API has just said went through the fake
 * gateway (remembered for this tab by `goToCheckout`); the API refuses it in production either way.
 */
const { t } = useI18n()
const route = useRoute()
const explain = useBillingError()
const { refresh } = useBilling()
useHead({ title: () => `${t('billing.fake.title')} · ${t('brand.name')}` })

const payment = computed(() => (typeof route.query.payment === 'string' ? route.query.payment : ''))
const known = ref<boolean | null>(null)
onMounted(() => { known.value = isFakeCheckout(sessionStorage, payment.value) })

const save = ref(true)
const busy = ref<'paid' | 'failed' | null>(null)
const error = ref<string | null>(null)
async function finish(outcome: 'paid' | 'failed') {
  if (busy.value) return
  busy.value = outcome
  error.value = null
  try {
    await call(useApi().POST('/billing/payments/{payment}/fake-complete', { params: { ...inWorkspace(), path: { payment: payment.value } }, body: { outcome, save_method: outcome === 'paid' && save.value } }))
    forgetCheckout(sessionStorage)
    await refresh()
    await navigateTo({ path: '/settings/billing', query: { paid: outcome === 'paid' ? '1' : '0' } }, { replace: true })
  } catch (e) {
    error.value = e instanceof ApiError && e.status === 404 ? t('billing.fake.gone') : explain(e)
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <UiPage width="form">
    <UiPageHeader :title="t('billing.fake.title')" back-to="/settings/billing" :back-label="t('settingsNav.billing')" />
    <UiSkeleton v-if="known === null" class="h-48 w-full !rounded-card" />
    <UiEmptyState v-else-if="!known" icon="info" :title="t('billing.fake.unavailableTitle')" :body="t('billing.fake.unavailableBody')">
      <UiButton to="/settings/billing" variant="secondary">{{ t('billing.fake.back') }}</UiButton>
    </UiEmptyState>
    <UiCard v-else>
      <UiAlert tone="warning" :title="t('billing.fake.bannerTitle')">{{ t('billing.fake.bannerBody') }}</UiAlert>
      <p class="mt-4 text-caption text-muted">{{ t('billing.fake.payment') }} <bdi class="font-mono break-all" dir="ltr">{{ payment }}</bdi></p>
      <UiCheckbox v-model="save" class="mt-4" :label="t('billing.fake.save')" :description="t('billing.fake.saveHint')" />
      <UiAlert v-if="error" tone="danger" live="assertive" class="mt-4">{{ error }}</UiAlert>
      <div class="mt-5 flex flex-wrap gap-2">
        <UiButton :loading="busy === 'paid'" :disabled="busy !== null" @click="finish('paid')">{{ t('billing.fake.pay') }}</UiButton>
        <UiButton variant="secondary" :loading="busy === 'failed'" :disabled="busy !== null" @click="finish('failed')">{{ t('billing.fake.decline') }}</UiButton>
      </div>
    </UiCard>
  </UiPage>
</template>
