<script setup lang="ts">
import type { components } from '~/types/api'
import type { Product, StockAlert } from '../utils/products'
import { alertChip } from '../utils/products'

/** One customer waiting for a product to come back (#199). `product` is shown in the list of all alerts, not under its product. */
const props = defineProps<{ alert: StockAlert; customer: components['schemas']['ContactProfile'] | null | undefined; product?: Product | null; showProduct?: boolean; busy: boolean }>()
defineEmits<{ cancel: [] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const { nameOf } = useInboxPeople()
const name = computed(() => props.customer?.name || (props.customer?.phone ? formatPhone(props.customer.phone) : '') || t('products.alerts.customer'))
const variant = computed(() => props.product?.variants.find((v) => v.id === props.alert.variant_id)?.title ?? null)
const day = (iso: string | null | undefined) => formatDate(iso, locale.value, 'short', timeZone.value)
const facts = computed(() => {
  const a = props.alert
  const by = nameOf(a.recorded_by)
  const how = a.consent_source === 'customer_tap' ? t('products.alerts.tapped') : by ? t('products.alerts.askedBy', { name: by }) : t('products.alerts.asked')
  const until = a.status === 'waiting' ? t('products.alerts.until', { when: day(a.expires_at) }) : a.status === 'notified' ? t('products.alerts.told', { when: day(a.notified_at) }) : t(`products.alerts.status.${a.status}`)
  return [how, until, a.status === 'waiting' && a.outcome === 'window-closed' ? t('products.alerts.windowClosed') : ''].filter(Boolean).join(' · ')
})
</script>

<template>
  <li class="flex items-center gap-2.5 py-2">
    <UiAvatar :id="alert.contact_id" :name="name" size="xs" />
    <span class="min-w-0 flex-1">
      <span class="block truncate"><NuxtLink v-if="can('contacts.contacts.view')" :to="`/contacts/${alert.contact_id}`" class="font-medium hover:underline"><bdi>{{ name }}</bdi></NuxtLink><bdi v-else class="font-medium">{{ name }}</bdi><span v-if="variant" class="text-muted"> · <bdi>{{ variant }}</bdi></span></span>
      <span v-if="showProduct" class="block truncate"><bdi>{{ product?.title ?? t('products.alerts.product') }}</bdi></span>
      <span class="block text-caption text-muted">{{ facts }}</span>
    </span>
    <UiChip v-if="showProduct" :tone="alertChip(alert.status)" class="max-md:hidden">{{ t(`products.alerts.status.${alert.status}`) }}</UiChip>
    <UiButton v-if="alert.status === 'waiting'" icon="x" variant="ghost" size="sm" :loading="busy" :label="t('products.alerts.cancelOf', { name })" @click="$emit('cancel')" />
  </li>
</template>
