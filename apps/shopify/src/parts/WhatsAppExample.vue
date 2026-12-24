<script setup lang="ts">
import { computed } from 'vue'
import { t } from '../i18n'

defineProps<{ shop: string }>()
// the order's number keeps its # on the left, in Arabic too
const start = computed(() => t('waText1', { order: '\u0000' }).split('\u0000'))
</script>

<template>
  <div class="wa">
    <div class="wa-shop"><bdi>{{ shop }}</bdi></div>
    <div class="wa-text">
      <p>{{ start[0] }}<bdi dir="ltr">#1041</bdi>{{ start[1] }}</p>
      <p>{{ t('waText2') }}</p>
      <p><strong>{{ t('waTotal') }}</strong>{{ t('waText3') }}</p>
      <p>{{ t('waText4') }}</p>
    </div>
    <div class="wa-button">{{ t('waConfirm') }}</div>
    <div class="wa-button">{{ t('waChange') }}</div>
    <div class="wa-button">{{ t('waCancel') }}</div>
  </div>
</template>
