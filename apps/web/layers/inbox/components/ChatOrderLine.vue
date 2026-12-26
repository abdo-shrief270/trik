<script setup lang="ts">
import { MAX_QUANTITY, type FormLine, type QuoteLine } from '../utils/orderForm'

/**
 * One product of the order form (#112): picture, price, how many. What ran out is said here with the sizes and colours that
 * are there, and is still the agent's to sell; what can't be sold at all (gone, no price) says why.
 */
const props = defineProps<{ line: FormLine; said: QuoteLine | null; picture?: string | null; money: (minor: number) => string }>()
defineEmits<{ remove: []; swap: [QuoteLine['swaps'][number]] }>()
const quantity = defineModel<number>('quantity', { required: true })
const { t, locale } = useI18n()
const num = (n: number) => formatNumber(n, locale.value)
const what = computed(() => props.line.variant || props.line.title)
const name = computed(() => [props.line.title, props.line.variant].filter(Boolean).join(' · '))
const short = computed(() => props.said?.short ?? 0)
const problem = computed(() => props.said?.problem ?? null)
const step = (by: number) => (quantity.value = Math.min(MAX_QUANTITY, Math.max(1, quantity.value + by)))
const warning = computed(() => (props.said?.stock ? t('inbox.orderForm.shortSome', { what: what.value, left: num(props.said.stock), n: num(quantity.value) }) : t('inbox.orderForm.soldOut', { what: what.value })))
</script>

<template>
  <li class="py-3 first:pt-0.5" :data-order-line="line.key">
    <div class="flex items-start gap-3">
      <ProductPicture size="xl" :src="picture" :faded="!!problem || (!!short && !said?.stock)" />
      <div class="min-w-0 flex-1">
        <p class="font-medium"><bdi>{{ line.title }}</bdi></p>
        <p class="text-caption text-muted"><template v-if="line.variant"><bdi>{{ line.variant }}</bdi> · </template><bdi v-if="line.price !== null">{{ money(line.price) }}</bdi></p>
        <p v-if="!short && !problem && line.stock !== null" class="text-caption text-muted">{{ t('create.stock', { n: num(line.stock) }) }}</p>
      </div>
      <UiButton icon="x" size="sm" variant="ghost" :label="t('inbox.orderForm.remove', { name })" @click="$emit('remove')" />
    </div>
    <p v-if="problem" class="mt-2.5 flex items-start gap-2 rounded-control border border-danger/25 bg-danger-bg px-3 py-2.5 font-medium text-danger"><UiIcon name="alert" :size="16" class="mt-0.5" />{{ t(`inbox.orderForm.problem.${problem}`) }}</p>
    <div v-if="short || (problem && said?.swaps.length)" class="mt-2.5 rounded-control border border-warning/25 bg-warning-bg px-3 py-2.5" data-order-short>
      <p v-if="short" class="flex items-start gap-2 font-medium text-warning" role="status"><UiIcon name="alert" :size="16" class="mt-0.5" /><span>{{ warning }}</span></p>
      <template v-if="said?.swaps.length">
        <p class="text-caption text-ink" :class="short ? 'mt-2' : ''">{{ t(short ? 'inbox.orderForm.swap' : 'inbox.orderForm.swapOnly') }}</p>
        <div class="mt-1.5 grid grid-cols-2 gap-2">
          <button v-for="v in said.swaps" :key="v.variant_id" type="button" class="min-h-11 min-w-0 rounded-control border border-line-strong bg-surface px-2.5 py-1 text-start hover:border-indigo" @click="$emit('swap', v)">
            <span class="block truncate font-medium"><bdi>{{ v.title }}</bdi></span><ChatOrderStock :stock="v.stock" />
          </button>
        </div>
      </template>
      <p v-else-if="short" class="mt-1.5 text-caption text-ink">{{ t('inbox.orderForm.noSwap') }}</p>
    </div>
    <div v-if="!problem" class="mt-2 flex items-center justify-between gap-3">
      <div role="group" :aria-label="t('inbox.orderForm.quantityOf', { name })" class="inline-flex items-center rounded-control border border-line-strong">
        <UiButton icon="minus" variant="ghost" :label="t('create.qtyLess')" :disabled="quantity <= 1" class="max-md:size-11" @click="step(-1)" />
        <output class="min-w-8 text-center font-semibold tabular-nums">{{ num(quantity) }}</output>
        <UiButton icon="plus" variant="ghost" :label="t('create.qtyMore')" :disabled="quantity >= MAX_QUANTITY" class="max-md:size-11" @click="step(1)" />
      </div>
      <bdi v-if="line.price !== null" class="font-semibold tabular-nums">{{ money(line.price * quantity) }}</bdi>
    </div>
  </li>
</template>
