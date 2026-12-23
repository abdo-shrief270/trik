<script setup lang="ts">
import { tierChip, type CustomerValue } from '../utils/customers'

/** The customer's tier (#74): VIP, regular or new. Indigo for a VIP: lime stays for confirmed orders. */
defineProps<{ tier: CustomerValue['tier'] }>()
const { t } = useI18n()
</script>

<template>
  <UiChip :tone="tierChip(tier)">{{ t(`customers.tier.${tier}`) }}</UiChip>
</template>
