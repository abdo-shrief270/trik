<script setup lang="ts">
import type { Summary } from '../api'
import { say, t } from '../i18n'

defineProps<{ summary: Summary }>()
</script>

<template>
  <s-section :heading="t('needsCall')">
    <s-button slot="secondary-actions" variant="secondary" :href="summary.links.needs_call" target="_blank">{{ t('openAll') }}</s-button>
    <s-paragraph v-if="!summary.needs_call.length" color="subdued">{{ t('noCalls') }}</s-paragraph>
    <s-table v-else>
      <s-table-header-row>
        <s-table-header listSlot="primary">{{ t('order') }}</s-table-header>
        <s-table-header listSlot="labeled">{{ t('customer') }}</s-table-header>
        <s-table-header listSlot="labeled">{{ t('total') }}</s-table-header>
        <s-table-header listSlot="inline">{{ t('reason') }}</s-table-header>
      </s-table-header-row>
      <s-table-body>
        <s-table-row v-for="order in summary.needs_call" :key="order.order_id">
          <!-- the order's own page in Shopify, where Trik's box is -->
          <s-table-cell><s-link :href="`shopify://admin/orders/${encodeURIComponent(order.external_id)}`" target="_top"><bdi dir="ltr">{{ order.number }}</bdi></s-link></s-table-cell>
          <s-table-cell><bdi>{{ order.customer_name ?? '—' }}</bdi></s-table-cell>
          <s-table-cell>{{ say(order.total.text) }}</s-table-cell>
          <s-table-cell><s-badge tone="warning">{{ say(order.reason.label) }}</s-badge></s-table-cell>
        </s-table-row>
      </s-table-body>
    </s-table>
  </s-section>
</template>
