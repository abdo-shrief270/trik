<script setup lang="ts">
import type { components } from '~/types/api'

/** The lab environment (ADR 0014): its customer, its stores, its workspace, and deleting it. */
defineProps<{ env: components['schemas']['LabEnvironment']; busy: boolean }>()
const emit = defineEmits<{ remove: [] }>()
const { t } = useI18n()
</script>

<template>
  <HqCard :title="t('lab.workspace')">
    <HqFacts>
      <HqFact :label="t('lab.environment')" :value="env.name" />
      <HqFact :label="t('lab.customer')"><bdi dir="ltr">{{ env.customer_phone }}</bdi></HqFact>
      <HqFact label="Shopify"><bdi class="font-mono text-xs break-all" dir="ltr">{{ env.shopify_domain ?? '–' }}</bdi></HqFact>
      <HqFact label="EasyOrders"><bdi class="font-mono text-xs break-all" dir="ltr">{{ env.easyorders_store_id ?? '–' }}</bdi></HqFact>
      <HqFact :label="t('workspaces.id')"><NuxtLink :to="`/workspaces/${env.workspace_id}`" class="font-mono text-xs break-all text-indigo hover:underline" dir="ltr">{{ env.workspace_id }}</NuxtLink></HqFact>
    </HqFacts>
    <p class="mt-2 text-caption text-muted">{{ t('lab.openHint') }}</p>
    <UiButton class="mt-2.5" size="sm" variant="danger-quiet" :loading="busy" @click="emit('remove')">{{ t('lab.delete') }}</UiButton>
  </HqCard>
</template>
