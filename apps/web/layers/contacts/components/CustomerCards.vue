<script setup lang="ts">
import type { components } from '~/types/api'
import { shownPhone } from '../utils/customers'

/** The customers on a phone (W10-M): one row each, the whole row opens the profile. */
defineProps<{ rows: components['schemas']['ContactListItem'][]; hasMore: boolean; loadingMore: boolean }>()
defineEmits<{ more: [] }>()
const { t, locale } = useI18n()
type Row = components['schemas']['ContactListItem']
const name = (c: Row) => c.name || shownPhone(c.phone, formatPhone)
const facts = (c: Row) => [
  c.value.orders ? t(`customers.card.orders.${pluralForm(c.value.orders, locale.value)}`, { n: formatNumber(c.value.orders, locale.value) }) : t('customers.card.noOrders'),
  c.value.delivery_success_rate === null ? '' : t('customers.card.received', { rate: formatPercent(c.value.delivery_success_rate, locale.value, 0) }),
].filter(Boolean).join(' · ')
</script>

<template>
  <div>
    <ul class="border-t border-line-soft" :aria-label="t('customers.title')">
      <li v-for="c in rows" :key="c.id" class="border-b border-line-soft">
        <NuxtLink :to="`/contacts/${c.id}`" class="flex min-h-16 items-center gap-3 px-gutter py-2.5 active:bg-surface-hover">
          <UiAvatar :id="c.id" :name="name(c)" size="lg" />
          <span class="min-w-0 flex-1">
            <span class="flex flex-wrap items-center gap-1.5">
              <bdi class="max-w-full truncate font-medium" :dir="c.name ? 'auto' : 'ltr'">{{ name(c) }}</bdi>
              <ContactTierBadge :tier="c.value.tier" />
              <UiChip v-if="c.blocked" tone="bad">{{ t('customers.blocked.badge') }}</UiChip>
              <ContactFlagList v-if="c.flags?.length" :flags="c.flags" compact />
            </span>
            <span class="mt-0.5 block truncate text-caption text-muted">{{ facts(c) }}</span>
          </span>
          <UiIcon name="chevronRight" :size="16" class="shrink-0 text-muted" />
        </NuxtLink>
      </li>
    </ul>
    <div class="px-gutter py-3"><UiPagination :loaded="rows.length" :has-more="hasMore" :loading="loadingMore" @load-more="$emit('more')" /></div>
  </div>
</template>
