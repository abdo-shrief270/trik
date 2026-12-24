<script setup lang="ts">
import type { DraftErrors, DraftItem } from '../utils/orders'
import { itemTotal } from '../utils/orders'
import { emptyItem } from '../utils/ops'

/**
 * The items of an order as editable rows: item, size or colour, quantity, unit price and the line's total. Used by the
 * new-order page, the order created from a chat and the approval of a customer's change.
 *
 *   <OrderItemsEditor v-model="items" :errors="errors" />
 *
 * `errors`: the form's mistakes (`item.<n>.title | quantity | price`, from validateDraft / validateItems).
 * `currency`: an existing order's own; a new order is in the workspace's.
 * `narrow`: always one field per line pair (inside a drawer or a side card), whatever the window's width.
 * `#actions` puts something beside "Add an item" (the catalogue picker).
 */
const props = withDefaults(defineProps<{ errors?: DraftErrors; currency?: string; narrow?: boolean; disabled?: boolean }>(), { errors: () => ({}), currency: undefined, narrow: false, disabled: false })
const items = defineModel<DraftItem[]>({ required: true })
const { t, locale } = useI18n()
const { currency: shopCurrency, currencyKnown } = useWorkspaceSettings()
const currency = computed(() => props.currency ?? shopCurrency.value)
/** Prices wait for the currency they are typed in: the order's own, else the shop's. */
const mayPrice = computed(() => !!props.currency || currencyKnown.value)
const err = (k: keyof DraftErrors) => (props.errors[k] ? t(`create.err.${props.errors[k]}`) : undefined)
const tablet = useMediaQuery(FRAME_QUERY.tablet)
/** One row per item under column heads; otherwise a small card per item with its labels. */
const rows = computed(() => !props.narrow && tablet.value)
const GRID = 'grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)_4rem_6.5rem_5.5rem_1.75rem] gap-2'
// Another name is another product: what was read from the catalogue no longer holds.
const rename = (i: DraftItem, title: string) => { i.title = title; delete i.sku; delete i.stock }
</script>

<template>
  <div>
    <CurrencyNotice v-if="!mayPrice" class="mb-3" />
    <div v-if="rows" class="grid pb-1.5 text-caption text-muted" :class="GRID" aria-hidden="true">
      <span>{{ t('orders.item') }}</span><span>{{ t('create.variant') }}</span><span>{{ t('orders.qty') }}</span><span>{{ t('create.unitPrice', { currency }) }}</span><span class="text-end">{{ t('orders.total') }}</span>
    </div>
    <ul :class="rows ? 'space-y-2' : 'space-y-3'">
      <li v-for="(item, i) in items" :key="i">
        <div class="grid items-start" :class="rows ? GRID : 'grid-cols-2 gap-3 rounded-control bg-surface-sunken p-3'">
          <UiInput :model-value="item.title" dir="auto" required :disabled="disabled" :class="rows ? '' : 'col-span-2'" :hide-label="rows" :label="t('orders.item')" :error="err(`item.${i}.title`)" @update:model-value="rename(item, $event)" />
          <UiInput v-model="item.variant" dir="auto" :disabled="disabled" :class="rows ? '' : 'col-span-2'" :hide-label="rows" :label="t('create.variant')" />
          <UiInput v-model="item.quantity" dir="ltr" inputmode="numeric" required :disabled="disabled" :hide-label="rows" :label="t('orders.qty')" :error="err(`item.${i}.quantity`)" />
          <UiInput v-model="item.price" dir="ltr" inputmode="decimal" required :disabled="disabled || !mayPrice" :hide-label="rows" :label="t('create.unitPrice', { currency })" :error="err(`item.${i}.price`)" />
          <bdi class="font-semibold tabular-nums" :class="rows ? 'pt-2 text-end' : 'self-center'">{{ formatMoney({ amount: itemTotal(item, currency), currency }, locale) }}</bdi>
          <UiButton v-if="items.length > 1 && !disabled" variant="ghost" size="sm" icon="x" :class="rows ? 'mt-1' : 'justify-self-end'" :label="t('create.removeItem', { n: i + 1 })" @click="items.splice(i, 1)" />
        </div>
        <p v-if="item.stock !== undefined && item.stock !== null" class="mt-1 text-caption" :class="item.stock > 0 ? 'text-success' : 'text-danger'">{{ item.stock > 0 ? t('create.stock', { n: formatNumber(item.stock, locale) }) : t('create.stockOut') }}</p>
      </li>
    </ul>
    <div v-if="!disabled" class="mt-3 flex flex-wrap gap-2">
      <UiButton variant="secondary" size="sm" :disabled="items.length >= 100" @click="items.push(emptyItem())"><UiIcon name="plus" :size="14" />{{ t('create.addItem') }}</UiButton>
      <slot name="actions" />
    </div>
  </div>
</template>
