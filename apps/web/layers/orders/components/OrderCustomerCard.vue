<script setup lang="ts">
import type { components } from '~/types/api'

/** Who ordered (W6), a way to their profile, and who on the team looks after the order. */
type Order = components['schemas']['Order']
defineProps<{ order: Order; ownerOptions: { value: string; label: string }[]; canUpdate: boolean }>()
const owner = defineModel<string>('owner', { required: true })
const { t } = useI18n()
const { can } = usePermissions()
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-4" :aria-label="t('inbox.customer')">
    <div class="flex items-center gap-3">
      <UiAvatar :id="order.contact_id" :name="order.customer?.name || '?'" size="lg" />
      <div class="min-w-0 flex-1">
        <h2 class="truncate font-semibold"><bdi>{{ order.customer?.name || formatPhone(order.customer?.phone) }}</bdi></h2>
        <p class="text-caption text-muted"><bdi dir="ltr">{{ formatPhone(order.customer?.phone) }}</bdi></p>
      </div>
      <NuxtLink v-if="order.contact_id && can('contacts.contacts.view')" :to="`/contacts/${order.contact_id}`" class="relative text-caption font-medium text-indigo hit-44 hover:underline">{{ t('order.page.view') }}<span class="sr-only"> · {{ order.customer?.name }}</span></NuxtLink>
    </div>
    <div class="mt-3"><UiSelect v-model="owner" :label="t('orders.owner')" :options="ownerOptions" :disabled="!canUpdate" /></div>
  </section>
</template>
