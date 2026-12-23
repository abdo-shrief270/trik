<script setup lang="ts">
usePageSeo('how')
const { t } = useI18n()
const localePath = useLocalePath()
const { list } = useCopy()
const steps = computed(() => list<{ title: string; body: string }>('how.steps'))
const no = (n: number) => String(n).padStart(2, '0')

const rules = computed(() => [
  [t('howVisual.rule1'), t('howVisual.rule1v')],
  [t('howVisual.rule2'), t('howVisual.rule2v')],
  [t('howVisual.rule3'), t('howVisual.rule3v')],
  [t('howVisual.rule4'), t('howVisual.rule4v')],
])
</script>

<template>
  <div>
    <section class="band border-t-0">
      <div class="wrap py-10 lg:py-18">
        <p class="eyebrow mb-3.5">{{ t('how.eyebrow') }}</p>
        <h1 class="h-page max-w-[12em]">{{ t('how.title') }}</h1>
        <p class="mt-4 max-w-[30em] text-[17px] text-soft lg:mt-5 lg:text-[19px]">{{ t('how.sub') }}</p>
      </div>
    </section>

    <section class="wrap pt-8 pb-12 lg:pt-18 lg:pb-20">
      <ol class="border-t-2 border-indigo">
        <li v-for="(s, i) in steps" :key="i" v-reveal class="grid grid-cols-1 gap-x-10 gap-y-4 border-b border-line py-7 lg:grid-cols-[110px_1fr_minmax(0,440px)] lg:py-11">
          <span class="text-[15px] font-semibold" :class="i === 0 ? 'text-indigo' : 'text-muted'"><bdi dir="ltr">{{ no(i + 1) }} / {{ no(steps.length) }}</bdi></span>
          <div>
            <h2 class="font-display text-[24px] leading-tight font-bold lg:text-[32px]">{{ s.title }}</h2>
            <p class="mt-2.5 max-w-[30em] text-muted">{{ s.body }}</p>
          </div>

          <!-- 1 · WhatsApp -->
          <div v-if="i === 0" class="card self-start px-4 py-3.5 text-[14px] leading-normal">
            <div class="text-caption text-muted">{{ t('howVisual.number') }}</div>
            <div class="mt-0.5 flex items-center justify-between gap-3">
              <strong class="text-[21px] font-bold" dir="ltr">{{ t('howVisual.phone') }}</strong>
              <span class="chip chip-ok"><HowCheck />{{ t('howVisual.connected') }}</span>
            </div>
          </div>
          <!-- 2 · Store -->
          <div v-else-if="i === 1" class="card self-start text-[14px] leading-normal">
            <div class="px-4 pt-2.5 pb-1.5 text-caption text-muted">{{ t('howVisual.store') }}</div>
            <div v-for="store in ['Shopify', 'EasyOrders']" :key="store" class="flex items-center justify-between gap-3 border-t border-line-soft px-4 py-2.5">
              <strong class="font-semibold" lang="en" dir="ltr">{{ store }}</strong>
              <span class="chip chip-ok"><HowCheck />{{ t('howVisual.install') }}</span>
            </div>
          </div>
          <!-- 3 · Rules -->
          <div v-else-if="i === 2" class="card self-start text-[14px] leading-normal">
            <div class="px-4 pt-2.5 pb-1.5 text-caption text-muted">{{ t('howVisual.rules') }}</div>
            <div v-for="([label, value], r) in rules" :key="r" class="flex items-center justify-between gap-3 border-t border-line-soft px-4 py-2.5">
              <span>{{ label }}</span>
              <span class="chip chip-info">{{ value }}</span>
            </div>
          </div>
          <!-- 4 · Live -->
          <div v-else class="card self-start overflow-hidden text-[14px] leading-normal">
            <div class="flex items-center gap-3 border-b border-indigo-soft bg-surface-selected px-4 py-2.5">
              <BrandMark :size="26" class="flex-none" />
              <div class="min-w-0 flex-1">
                <strong class="font-semibold">{{ t('chat.orderWord') }} <bdi dir="ltr">{{ t('chat.number') }}</bdi></strong> · {{ t('chat.amount') }}
                <div class="text-caption text-success">{{ t('howVisual.ready') }}</div>
              </div>
              <span class="chip chip-ok"><span class="size-1.5 rounded-full bg-online" aria-hidden="true" />{{ t('howVisual.live') }}</span>
            </div>
            <div class="flex gap-2.5 px-4 py-3">
              <span class="grid size-[30px] flex-none place-items-center rounded-full bg-clay-bg text-[12px] font-semibold text-clay" aria-hidden="true">{{ t('chat.name').charAt(0) }}</span>
              <div>
                <div class="mb-1 text-caption font-semibold">{{ t('chat.name') }}</div>
                <div class="inline-block rounded-card border border-line px-3 py-1.5">{{ t('chat.reply') }}</div>
              </div>
            </div>
            <div class="border-t border-line bg-surface-page px-4 py-2.5 text-caption text-muted">{{ t('board.sample') }}</div>
          </div>
        </li>
      </ol>

      <div class="flex flex-wrap items-center justify-between gap-4 pt-7">
        <p v-reveal class="text-[18px] font-semibold">{{ t('how.setupHelp') }}</p>
        <UiButton :to="localePath('/features')" variant="ghost" size="lg" arrow class="max-sm:w-full">{{ t('cta.explore') }}</UiButton>
      </div>
    </section>

    <CtaBand />
  </div>
</template>
