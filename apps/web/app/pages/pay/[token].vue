<script setup lang="ts">
/**
 * The page a payment link opens for the customer (A14), and what it shows once it was paid (C2), expired (C3),
 * cancelled, refunded or failed. Only what GET /pay/{token} gives: the shop, the order number and the money. Paying
 * happens on the payment company's own page; no card detail is ever typed here.
 */
definePageMeta({ layout: false, auth: 'public' })
const { t, locale } = useI18n()
const route = useRoute()
const page = useShopperPage<PaymentPage>('pay', String(route.params.token ?? ''), PAY_TOKEN, (): boolean => view.value === 'open')
const link = page.data
useHead({ title: () => t('payPage.title') })

// Back from the payment company's page while the link still reads "open": the shop may hear of the payment a little
// later. The page says so, and asks again every 5 seconds for a minute, so nobody pays twice.
const wentToPay = ref((performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming | undefined)?.type === 'back_forward')
let checks = 0
// The moment the link expires while it is open on screen, the page says so.
const now = ref(Date.now())
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => {
  now.value = Date.now()
  if (wentToPay.value && view.value === 'open' && checks < 12 && document.visibilityState === 'visible') {
    checks++
    void page.load()
  }
}, 5_000)))
onBeforeUnmount(() => clearInterval(timer))
const view = computed(() => (link.value ? payView(link.value, now.value, page.readAt.value) : null))
const checkout = computed(() => (view.value === 'open' ? outsideUrl(link.value?.checkout_url) : null))

const money = (amount: number | null) => shopperMoney(amount, link.value?.currency ?? 'EGP', locale.value)
const when = (iso: string | null) => formatDateTime(iso, locale.value)
const order = computed(() => orderTag(link.value?.order_number))
const card = 'rounded-card border border-line bg-surface'
const row = 'flex items-baseline justify-between gap-4 py-2'
const badge = 'grid size-12 place-items-center rounded-pill'
const heading = 'mt-4 font-display text-display font-bold tracking-[-0.02em] break-words'
</script>

<template>
  <ShopperPage :status="page.status.value" :store="link?.store" :about="link ? t(`payPage.for.${link.purpose}`, { number: order }) : ''" :by="t('shopper.by')" :retrying="page.working.value" @retry="page.load">
    <template v-if="link && view === 'open'">
      <p class="text-muted">{{ t('payPage.toPay') }}</p>
      <h1 class="font-display text-display font-bold tracking-[-0.02em]"><bdi>{{ money(link.amount) }}</bdi></h1>
      <p class="mt-1 text-muted">{{ t(link.purpose === 'deposit' ? 'payPage.depositLead' : 'payPage.orderLead', { when: when(link.expires_at) }) }}</p>

      <dl :class="card" class="mt-4 divide-y divide-line-soft px-3.5 py-1">
        <div :class="row"><dt>{{ t('payPage.orderTotal') }}</dt><dd><bdi>{{ money(link.order_total) }}</bdi></dd></div>
        <div v-if="link.discount > 0" :class="row"><dt>{{ t('payPage.discount') }}</dt><dd class="text-success"><bdi>{{ money(-link.discount) }}</bdi></dd></div>
        <div :class="row" class="font-semibold"><dt>{{ t(`payPage.now.${link.purpose}`) }}</dt><dd><bdi>{{ money(link.amount) }}</bdi></dd></div>
        <div v-if="link.remaining_on_delivery > 0" :class="row" class="text-muted"><dt>{{ t('payPage.onDelivery') }}</dt><dd><bdi>{{ money(link.remaining_on_delivery) }}</bdi></dd></div>
      </dl>

      <UiAlert v-if="wentToPay" tone="info" live="polite" class="mt-4">{{ t('payPage.justPaid') }}</UiAlert>
      <template v-if="checkout">
        <p :class="card" class="mt-4 flex items-start gap-2.5 px-3.5 py-3 text-caption"><UiIcon name="lock" :size="16" class="mt-px text-indigo" />{{ t('payPage.safe', { store: link.store }) }}</p>
        <UiButton :to="checkout" external rel="noreferrer" size="lg" block class="mt-4" data-pay @click="wentToPay = true"><i18n-t keypath="payPage.continue" tag="span"><template #amount><bdi>{{ money(link.amount) }}</bdi></template></i18n-t></UiButton>
        <p class="mt-3 text-center text-caption text-muted">{{ t('payPage.once', { when: when(link.expires_at) }) }}</p>
      </template>
      <UiAlert v-else tone="warning" class="mt-4">
        {{ t('payPage.noCheckout') }}
        <template #action><UiButton size="sm" variant="secondary" :loading="page.working.value" @click="page.load">{{ t('shopper.retry') }}</UiButton></template>
      </UiAlert>
    </template>

    <template v-else-if="link && view === 'paid'">
      <span :class="badge" class="bg-success-bg text-success"><UiIcon name="check" :size="22" /></span>
      <h1 :class="heading"><i18n-t keypath="payPage.paidTitle" tag="span"><template #amount><bdi>{{ money(link.paid_amount ?? link.amount) }}</bdi></template></i18n-t></h1>
      <p class="mt-1 text-muted">{{ t(link.purpose === 'deposit' ? 'payPage.paidDeposit' : 'payPage.paidOrder', { store: link.store }) }}</p>
      <dl :class="card" class="mt-4 divide-y divide-line-soft px-3.5 py-1">
        <div :class="row" class="font-semibold"><dt>{{ t(`payPage.paidRow.${link.purpose}`) }}</dt><dd><bdi>{{ money(link.paid_amount ?? link.amount) }}</bdi></dd></div>
        <div v-if="link.remaining_on_delivery > 0" :class="row"><dt>{{ t('payPage.left') }}</dt><dd><bdi>{{ money(link.remaining_on_delivery) }}</bdi></dd></div>
        <div v-if="link.paid_at" :class="row"><dt>{{ t('payPage.when') }}</dt><dd><bdi>{{ when(link.paid_at) }}</bdi></dd></div>
      </dl>
      <p v-if="link.remaining_on_delivery > 0" :class="card" class="mt-4 flex items-start gap-2.5 px-3.5 py-3"><UiIcon name="truck" :size="16" class="mt-0.5 text-muted" />{{ t('payPage.haveReady', { amount: money(link.remaining_on_delivery) }) }}</p>
      <p class="mt-4 text-center text-caption text-muted">{{ t('payPage.paidSafe', { store: link.store }) }}</p>
    </template>

    <template v-else-if="link && view === 'refunded'">
      <span :class="badge" class="bg-info-bg text-info"><UiIcon name="undo" :size="22" /></span>
      <h1 :class="heading">{{ t('payPage.refundedTitle') }}</h1>
      <p class="mt-1 text-muted">{{ t('payPage.refundedBody', { store: link.store }) }}</p>
      <dl :class="card" class="mt-4 px-3.5 py-1">
        <div :class="row"><dt>{{ t('payPage.refundedRow') }}</dt><dd class="flex items-center gap-2"><UiChip tone="info">{{ t('payPage.refundedChip') }}</UiChip><bdi>{{ money(link.paid_amount ?? link.amount) }}</bdi></dd></div>
      </dl>
    </template>

    <template v-else-if="link && view">
      <span :class="badge" class="bg-warning-bg text-warning"><UiIcon :name="view === 'expired' ? 'clock' : 'alert'" :size="22" /></span>
      <h1 :class="heading">{{ t(`payPage.${view}Title`) }}</h1>
      <p class="mt-1 text-muted">{{ t(`payPage.${view}Body`, { when: when(link.expires_at), store: link.store }) }}</p>
      <dl :class="card" class="mt-4 px-3.5 py-1">
        <div :class="row"><dt>{{ t(`payPage.amountRow.${link.purpose}`) }}</dt><dd class="flex items-center gap-2"><UiChip tone="warn">{{ t('payPage.notPaid') }}</UiChip><bdi>{{ money(link.amount) }}</bdi></dd></div>
      </dl>
      <p class="mt-4">{{ t('payPage.askNew', { store: link.store }) }}</p>
      <p :class="card" class="mt-4 flex items-start gap-2.5 px-3.5 py-3 text-caption"><UiIcon name="help" :size="16" class="mt-px text-muted" /><span><strong class="font-semibold">{{ t('payPage.already') }}</strong> {{ t('payPage.alreadyBody') }}</span></p>
    </template>
  </ShopperPage>
</template>
