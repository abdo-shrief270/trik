<script setup lang="ts">
import { t } from '../i18n'

defineEmits<{ retry: [] }>()
</script>

<template>
  <s-page heading="Trik">
    <s-banner :heading="t('failed')" tone="warning">
      {{ t('failedText') }}
      <s-button slot="secondary-actions" variant="secondary" @click="$emit('retry')">{{ t('retry') }}</s-button>
    </s-banner>
  </s-page>
</template>
