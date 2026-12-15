<script setup lang="ts">
import { tierTone, type CustomerValue } from '../utils/customers'

/** The customer's tier (#74): VIP, regular or new. Indigo for a VIP: lime stays for confirmed orders. */
defineProps<{ tier: CustomerValue['tier'] }>()
const { t } = useI18n()
</script>

<template>
  <UiBadge :tone="tierTone(tier)"><UiIcon v-if="tier === 'vip'" name="star" :size="12" />{{ t(`customers.tier.${tier}`) }}</UiBadge>
</template>
