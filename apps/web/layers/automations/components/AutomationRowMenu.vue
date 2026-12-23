<script setup lang="ts">
import type { Automation } from '../utils/automations'

/** What can be done with one automation of the list. Moving it is the keyboard's way to change which one answers first. */
defineProps<{ automation: Automation; index: number; count: number; movable: boolean }>()
const emit = defineEmits<{ archive: []; move: [to: number] }>()
const { t } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const mayEdit = computed(() => can('automations.automations.manage') && !session.suspended)
</script>

<template>
  <RowMenu v-slot="{ close }" :label="t('campaigns.menu.of', { name: automation.name })">
    <UiMenuItem icon="edit" :to="`/automations/${automation.id}`" @click="close()">{{ t('automations.open') }}</UiMenuItem>
    <UiMenuItem icon="history" :to="`/automations/${automation.id}/runs`" @click="close()">{{ t('automations.tabs.runs') }}</UiMenuItem>
    <template v-if="movable && mayEdit">
      <UiMenuDivider />
      <UiMenuItem icon="arrowUp" :disabled="index === 0" @click="close(); emit('move', index - 1)">{{ t('automations.move.up') }}</UiMenuItem>
      <UiMenuItem icon="arrowDown" :disabled="index === count - 1" @click="close(); emit('move', index + 1)">{{ t('automations.move.down') }}</UiMenuItem>
    </template>
    <template v-if="mayEdit && automation.status !== 'archived'">
      <UiMenuDivider />
      <UiMenuItem icon="trash" tone="danger" @click="close(); emit('archive')">{{ t('automations.archive.action') }}</UiMenuItem>
    </template>
  </RowMenu>
</template>
