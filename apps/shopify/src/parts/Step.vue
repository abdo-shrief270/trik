<script setup lang="ts">
import { t } from '../i18n'

defineProps<{ n: number; title: string; text: string; done: boolean }>()
</script>

<template>
  <s-grid gridTemplateColumns="auto 1fr auto" gap="base" alignItems="center" paddingBlock="small-300">
    <span class="step-mark" :class="{ done }" :aria-label="done ? t('stepDone') : undefined" :role="done ? 'img' : undefined">{{ done ? '✓' : n }}</span>
    <s-stack gap="none">
      <s-text type="strong">{{ title }}</s-text>
      <s-text color="subdued">{{ text }}</s-text>
    </s-stack>
    <slot />
  </s-grid>
</template>
