<script setup lang="ts">
const { t, locale } = useI18n()
const { list } = useCopy()
const price = usePrice()

const lowest = { price: price(PLANS[0]!.monthlyPrice), n: formatNumber(PLANS[0]!.includedOrders), days: TRIAL.days }
usePageSeo('pricing', { title: t('meta.pricing.title', lowest), description: t('meta.pricing.description', lowest) })

/** "1 person", "Up to 5 people": Arabic has a form for each kind of number. */
const count = (key: 'people' | 'numbers', n: number) => t(`pricing.${key}.${new Intl.PluralRules(locale.value).select(n)}`, { n: formatNumber(n) })

const plans = computed(() => {
  const copy = list<{ name: string; for: string }>('pricing.plans')
  return PLANS.map((terms, i) => {
    const { name = '', for: audience = '' } = copy[i] ?? {}
    return { ...terms, name, audience, limits: [count('people', terms.people), count('numbers', terms.numbers)] }
  })
})
const trial = computed(() => t('pricing.trial', { days: TRIAL.days, n: formatNumber(TRIAL.includedOrders), plan: plans.value.find((p) => p.key === TRIAL.plan)?.name ?? '' }))
const shared = computed(() => list('pricing.shared'))
const faq = computed(() => list<{ q: string; a: string }>('pricing.faq'))

// The same prices, limits and questions for search engines, from the same places as the page
const { siteUrl } = useRuntimeConfig().public
const here = `${siteUrl}${useLocalePath()('/pricing')}`
useSchema(() => [
  organization(siteUrl),
  softwareApplication(siteUrl, {
    description: t('meta.home.description'),
    features: shared.value,
    plans: {
      terms: PLANS,
      url: here,
      copy: plans.value.map((p) => ({ name: p.name, description: [t('pricing.bundle', { n: formatNumber(p.includedOrders) }), t('pricing.overage', { price: price(p.overagePrice) }), ...p.limits].join(' · ') })),
    },
  }),
  faqPage(here, faq.value),
])

const MIN = 50
const MAX = 8000
const orders = ref(800)
const pick = computed(() => planFor(orders.value))
/** What the recommended plan comes to at this many orders. */
const cost = computed(() => {
  const plan = plans.value[pick.value]!
  return t(orders.value > plan.includedOrders ? 'pricing.finderCostExtra' : 'pricing.finderCost', { plan: plan.name, price: price(monthlyCost(plan, orders.value)) })
})
const fill = computed(() => `${((orders.value - MIN) / (MAX - MIN)) * 100}%`)

const open = ref<number | null>(0)
</script>

<template>
  <div>
    <section class="band border-t-0">
      <div class="wrap grid grid-cols-1 items-center gap-7 py-10 lg:grid-cols-[1.5fr_1fr] lg:gap-18 lg:py-18">
        <div>
          <p class="eyebrow mb-3.5">{{ t('pricing.eyebrow') }}</p>
          <h1 class="h-page max-w-[11em]">{{ t('pricing.title') }}</h1>
          <p class="mt-4 max-w-[32em] text-[17px] text-soft lg:mt-5 lg:text-[19px]">{{ t('pricing.sub') }}</p>
        </div>
        <!-- Plan finder -->
        <div class="card px-5 pt-5 pb-4 lg:px-6 lg:pt-6">
          <label for="finder" class="block text-[15.5px] font-medium">{{ t('pricing.finderLabel') }}</label>
          <output for="finder" class="mt-1.5 block">
            <span class="block text-[20px] font-bold">{{ t('pricing.finderValue', { n: formatNumber(orders) }) }}</span>
            <span class="mt-0.5 block text-[15px] font-semibold text-indigo-strong">{{ cost }}</span>
          </output>
          <div class="range-hit">
            <input id="finder" v-model.number="orders" type="range" :min="MIN" :max="MAX" step="50" :aria-valuetext="t('pricing.finderValue', { n: formatNumber(orders) })" class="range" :style="{ '--fill': fill }">
          </div>
          <div class="flex justify-between text-caption text-muted" aria-hidden="true"><span dir="ltr">{{ formatNumber(MIN) }}</span><span dir="ltr">{{ formatNumber(MAX) }}</span></div>
        </div>
      </div>
    </section>

    <section class="wrap py-9 lg:py-16">
      <ul class="mb-6 space-y-1 text-[17px] font-medium lg:mb-8">
        <li>{{ trial }}</li>
        <li>{{ t('pricing.yearly', { n: YEARLY_DISCOUNT }) }}</li>
      </ul>
      <ul class="grid grid-cols-1 gap-4 lg:grid-cols-3 lg:gap-0 lg:overflow-hidden lg:rounded-card lg:border lg:border-line">
        <li
          v-for="(p, i) in plans"
          :key="p.key"
          class="relative flex flex-col border-t-2 p-6 transition-colors duration-glide max-lg:rounded-card max-lg:border-x max-lg:border-b lg:border-s lg:p-8 lg:border-s-line lg:first:border-s-0"
          :class="pick === i ? 'border-t-indigo bg-surface-selected max-lg:border-x-indigo max-lg:border-b-indigo' : 'border-t-transparent max-lg:border-line max-lg:border-t-line max-lg:border-t'"
        >
          <div class="flex items-center justify-between gap-3">
            <h2 class="font-display text-[24px] font-bold lg:text-[28px]">{{ p.name }}</h2>
            <span v-if="pick === i" class="chip rise bg-indigo text-white">{{ t('pricing.recommended') }}</span>
          </div>
          <p class="mt-1 text-muted">{{ p.audience }}</p>
          <p class="mt-6 leading-tight">
            <span class="font-display text-[32px] font-bold">{{ price(p.monthlyPrice) }}</span>
            <span class="ms-1.5 text-muted">{{ t('pricing.perMonth') }}</span>
          </p>
          <p class="mt-1.5 text-[15px] font-semibold text-indigo-strong">{{ t('pricing.bundle', { n: formatNumber(p.includedOrders) }) }}</p>
          <p class="mt-0.5 text-[15px] text-muted">{{ t('pricing.overage', { price: price(p.overagePrice) }) }}</p>
          <ul class="mt-6 flex-1 space-y-2 border-t border-line pt-6 text-[16px]">
            <li v-for="(f, j) in p.limits" :key="j" class="flex items-start gap-2.5">
              <svg class="mt-1.5 size-4 flex-none text-indigo" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
              <span>{{ f }}</span>
            </li>
          </ul>
          <StartButton :context="p.name" :variant="pick === i ? 'primary' : 'ghost'" size="lg" class="mt-8 w-full" />
        </li>
      </ul>
      <div class="card mt-4 p-6 lg:mt-6 lg:p-8">
        <h2 class="font-display text-[19px] font-bold lg:text-[21px]">{{ t('pricing.sharedTitle') }}</h2>
        <ul class="mt-4 grid grid-cols-1 gap-x-6 gap-y-2 text-[16px] md:grid-cols-2 lg:grid-cols-3">
          <li v-for="(f, i) in shared" :key="i" class="flex items-start gap-2.5">
            <svg class="mt-1.5 size-4 flex-none text-indigo" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
            <span>{{ f }}</span>
          </li>
        </ul>
      </div>
      <p class="mt-4 text-[14.5px] text-muted">{{ t('pricing.priceNote') }}</p>
    </section>

    <!-- FAQ -->
    <section class="border-t border-line">
      <div class="wrap grid grid-cols-1 gap-6 py-12 lg:grid-cols-[1fr_1.8fr] lg:gap-10 lg:py-18">
        <h2 v-reveal class="h-section">{{ t('pricing.faqTitle') }}</h2>
        <ul class="border-t border-line">
          <li v-for="(f, i) in faq" :key="i" class="border-b border-line">
            <h3>
              <button :id="`faq-q-${i}`" type="button" class="flex min-h-18 w-full items-center justify-between gap-6 py-4 text-start text-[18px] font-semibold" :aria-expanded="open === i" :aria-controls="`faq-a-${i}`" @click="open = open === i ? null : i">
                {{ f.q }}
                <span class="grid size-7 flex-none place-items-center rounded-full border border-outline text-soft">
                  <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /><path v-if="open !== i" d="M12 5v14" /></svg>
                </span>
              </button>
            </h3>
            <div :id="`faq-a-${i}`" role="region" :aria-labelledby="`faq-q-${i}`" class="fold" :data-open="open === i">
              <div class="overflow-hidden">
                <p class="max-w-[32em] pb-6 text-muted">{{ f.a }}</p>
              </div>
            </div>
          </li>
        </ul>
      </div>
    </section>

    <CtaBand />
  </div>
</template>
