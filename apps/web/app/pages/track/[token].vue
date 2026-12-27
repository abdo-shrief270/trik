<script setup lang="ts">
/**
 * Where an order is, for the customer who holds its link (C1). Only what GET /track/{token} gives: the number, the
 * steps with their times, the courier, the items and the total; never a name, a phone or an address.
 */
definePageMeta({ layout: false, auth: 'public' })
const { t, locale } = useI18n()
const route = useRoute()
const page = useShopperPage<TrackingPage>('track', String(route.params.token ?? ''), TRACK_TOKEN, (): boolean => !over.value)
const order = page.data
useHead({ title: () => (order.value ? t('trackPage.order', { number: orderTag(order.value.number) }) : t('trackPage.title')) })

const steps = computed(() => trackSteps((order.value?.steps ?? []).map((s) => ({ key: s.key, at: s.at }))))
const head = computed(() => (order.value ? trackHead(order.value, steps.value) : 'placed'))
const lead = computed(() => {
  const o = order.value
  if (!o) return ''
  return t(`trackPage.lead.${head.value === 'shipped' && !o.courier ? 'shippedPlain' : head.value}`, { store: o.store, courier: o.courier ?? '' })
})
const over = computed(() => ['delivered', 'cancelled', 'returned'].includes(head.value))
const label = (key: string) => (key === 'shipped' && order.value?.courier ? t('trackPage.steps.shippedWith', { courier: order.value.courier }) : t(`trackPage.steps.${key}`))
const courierUrl = computed(() => outsideUrl(order.value?.tracking_url))
const chatUrl = computed(() => outsideUrl(order.value?.whatsapp_url))

const copied = ref(false)
async function copy() {
  try {
    await navigator.clipboard.writeText(order.value?.tracking_number ?? '')
    copied.value = true
    setTimeout(() => (copied.value = false), 2000)
  } catch { /* no clipboard in this browser: the number can still be selected by hand */ }
}
const card = 'mt-4 rounded-card border border-line bg-surface px-3.5 py-3'
</script>

<template>
  <ShopperPage :status="page.status.value" :store="order?.store" :about="order ? t('trackPage.order', { number: orderTag(order.number) }) : ''" :by="t('shopper.trackedBy')" :retrying="page.working.value" @retry="page.load">
    <template v-if="order">
      <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t(`trackPage.head.${head}`) }}</h1>
      <p class="mt-1 text-muted">{{ lead }}</p>

      <ol v-if="steps.length" :class="card" :aria-label="t('trackPage.steps.label')">
        <li v-for="(s, i) in steps" :key="s.key" class="relative flex gap-3 pb-4 last:pb-0" :aria-current="s.state === 'current' ? 'step' : undefined">
          <span v-if="i < steps.length - 1" class="absolute start-[11px] top-6 bottom-0 w-0.5" :class="steps[i + 1]!.state === 'next' ? 'bg-line' : 'bg-success'" aria-hidden="true" />
          <span
            class="grid size-6 shrink-0 place-items-center rounded-pill"
            :class="s.state === 'done' ? (['cancelled', 'returned'].includes(s.key) ? 'bg-warning-bg text-warning' : 'bg-success-bg text-success') : s.state === 'current' ? 'bg-indigo text-white' : 'border border-outline'"
            aria-hidden="true"
          >
            <UiIcon v-if="s.state === 'done'" :name="['cancelled', 'returned'].includes(s.key) ? 'x' : 'check'" :size="13" />
            <span v-else-if="s.state === 'current'" class="size-2 rounded-pill bg-current" />
          </span>
          <div class="min-w-0 pt-px">
            <p :class="s.state === 'next' ? 'text-muted' : 'font-medium'">{{ label(s.key) }}<span v-if="s.state !== 'current'" class="sr-only">: {{ t(s.state === 'done' ? 'trackPage.steps.done' : 'trackPage.steps.next') }}</span></p>
            <p v-if="s.at" class="text-caption text-muted"><bdi>{{ formatDateTime(s.at, locale) }}</bdi></p>
          </div>
        </li>
      </ol>

      <div v-if="order.tracking_number" :class="card" class="flex items-center gap-3">
        <UiIcon name="truck" :size="18" class="text-muted" />
        <div class="min-w-0 flex-1">
          <p class="text-caption text-muted">{{ order.courier ? t('trackPage.number', { courier: order.courier }) : t('trackPage.numberPlain') }}</p>
          <p class="font-mono font-semibold break-all select-all" dir="ltr"><span class="rtl:block rtl:text-right">{{ order.tracking_number }}</span></p>
        </div>
        <UiButton variant="secondary" @click="copy"><UiIcon :name="copied ? 'check' : 'copy'" :size="16" />{{ copied ? t('trackPage.copied') : t('trackPage.copy') }}</UiButton>
        <span role="status" class="sr-only">{{ copied ? t('trackPage.copied') : '' }}</span>
      </div>
      <UiButton v-if="courierUrl && !over" :to="courierUrl" external target="_blank" rel="noopener noreferrer" size="lg" block class="mt-4">
        {{ order.courier ? t('trackPage.trackOn', { courier: order.courier }) : t('trackPage.trackPlain') }}<UiIcon name="externalLink" :size="16" /><span class="sr-only">{{ t('ui.newTab') }}</span>
      </UiButton>

      <div :class="card">
        <div class="flex items-baseline justify-between gap-4">
          <h2 class="font-semibold">{{ t('trackPage.total') }}</h2>
          <p class="text-h2 font-bold"><bdi>{{ shopperMoney(order.total, order.currency, locale) }}</bdi></p>
        </div>
        <p v-if="order.payment_method === 'cod'" class="text-caption text-muted">{{ t('trackPage.cod') }}</p>
        <div v-if="order.remaining_on_delivery > 0" class="mt-2.5 flex items-baseline justify-between gap-4 border-t border-line-soft pt-2.5" data-remaining>
          <p class="font-medium">{{ t('trackPage.remaining') }}</p>
          <p class="text-title font-bold"><bdi>{{ shopperMoney(order.remaining_on_delivery, order.currency, locale) }}</bdi></p>
        </div>
        <p v-else-if="!over" class="mt-2.5 border-t border-line-soft pt-2.5 text-muted" data-remaining>{{ t('trackPage.nothingLeft') }}</p>
        <ul v-if="order.items.length" class="mt-2.5 divide-y divide-line-soft border-t border-line-soft">
          <li v-for="(item, i) in order.items" :key="i" class="pt-2.5 pb-2 last:pb-0">
            <p class="font-medium break-words"><bdi>{{ item.title }}</bdi></p>
            <p class="text-caption text-muted"><bdi v-if="item.variant">{{ item.variant }}</bdi><template v-if="item.variant"> · </template><bdi dir="ltr">×{{ formatNumber(item.quantity, locale) }}</bdi></p>
          </li>
        </ul>
      </div>

      <UiButton v-if="chatUrl" :to="chatUrl" external target="_blank" rel="noopener noreferrer" variant="secondary" size="lg" block class="mt-4"><UiIcon name="chat" :size="16" /><span class="min-w-0 truncate">{{ t('trackPage.ask', { store: order.store }) }}</span><span class="sr-only">{{ t('ui.newTab') }}</span></UiButton>
      <p class="mt-4 text-center text-caption text-muted">{{ t('trackPage.private') }}</p>
    </template>
  </ShopperPage>
</template>
