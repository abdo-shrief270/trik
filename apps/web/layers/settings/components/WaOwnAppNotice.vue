<script setup lang="ts">
import { numberName, type WaNumber } from '../utils/whatsappSetup'

/** Numbers that send but can't receive: connected by hand on Meta before their app's details were asked for. One notice and one form each. */
defineProps<{ numbers: readonly WaNumber[]; canManage: boolean }>()
const emit = defineEmits<{ open: [id: string] }>()
const { t } = useI18n()
</script>

<template>
  <UiAlert v-for="n in numbers.filter((x) => x.needs_own_app)" :key="n.id" tone="warning" :title="t('whatsapp.ownApp.missing.title', { number: numberName(n) })" data-needs-own-app>
    {{ t(canManage ? 'whatsapp.ownApp.missing.body' : 'whatsapp.ownApp.missing.ask') }}
    <template v-if="canManage" #action><UiButton size="sm" variant="secondary" @click="emit('open', n.id!)">{{ t('whatsapp.ownApp.missing.action') }}</UiButton></template>
  </UiAlert>
</template>
