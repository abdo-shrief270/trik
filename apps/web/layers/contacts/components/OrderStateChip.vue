<script setup lang="ts">
import { orderChip } from '../utils/customers'

/** An order's status on a customer's screens. */
defineProps<{ status: string }>()
const { t } = useI18n()
</script>

<template>
  <UiChip :tone="orderChip(status)">{{ t(`order.status.${status}`) }}</UiChip>
</template>
