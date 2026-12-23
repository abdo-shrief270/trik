<script setup lang="ts">
import type { DraftErrors, DraftItem } from '../utils/orders'
import { emptyItem } from '../utils/ops'

/**
 * The items of an order as editable rows: item, size or colour, quantity, unit price. Used by the new-order page,
 * the order created from a chat and the approval of a customer's change.
 *
 *   <OrderItemsEditor v-model="items" :errors="errors" />
 *
 * `errors`: the form's mistakes (`item.<n>.title | quantity | price`, from validateDraft / validateItems).
 * `narrow`: always one field per line pair (inside a drawer or a side card), whatever the window's width.
 */
const props = withDefaults(defineProps<{ errors?: DraftErrors; narrow?: boolean; disabled?: boolean }>(), { errors: () => ({}), narrow: false, disabled: false })
const items = defineModel<DraftItem[]>({ required: true })
const { t } = useI18n()
const { currency } = useWorkspaceSettings()
const err = (k: keyof DraftErrors) => (props.errors[k] ? t(`create.err.${props.errors[k]}`) : undefined)
</script>

<template>
  <div>
    <ul class="space-y-4">
      <li
        v-for="(item, i) in items"
        :key="i"
        class="grid gap-3 rounded-control bg-surface-sunken p-4"
        :class="narrow ? 'grid-cols-2' : 'sm:grid-cols-[minmax(0,1.6fr)_minmax(0,1.2fr)_4.5rem_7.5rem_2.25rem] sm:items-start'"
      >
        <UiInput v-model="item.title" dir="auto" required :disabled="disabled" :class="narrow ? 'col-span-2' : ''" :label="t('orders.item')" :error="err(`item.${i}.title`)" />
        <UiInput v-model="item.variant" dir="auto" :disabled="disabled" :class="narrow ? 'col-span-2' : ''" :label="t('create.variant')" />
        <UiInput v-model="item.quantity" dir="ltr" inputmode="numeric" required :disabled="disabled" :label="t('orders.qty')" :error="err(`item.${i}.quantity`)" />
        <UiInput v-model="item.price" dir="ltr" inputmode="decimal" required :disabled="disabled" :label="t('create.unitPrice', { currency })" :error="err(`item.${i}.price`)" />
        <UiButton v-if="items.length > 1 && !disabled" variant="ghost" size="sm" :class="narrow ? 'col-span-2 justify-self-end' : 'sm:mt-7 sm:px-0'" :aria-label="t('create.removeItem', { n: i + 1 })" @click="items.splice(i, 1)">
          <UiIcon name="x" :size="16" /><span v-if="narrow">{{ t('ops.removeItem') }}</span>
        </UiButton>
      </li>
    </ul>
    <UiButton v-if="!disabled" variant="secondary" size="sm" class="mt-4" :disabled="items.length >= 100" @click="items.push(emptyItem())"><UiIcon name="plus" :size="16" />{{ t('create.addItem') }}</UiButton>
  </div>
</template>
