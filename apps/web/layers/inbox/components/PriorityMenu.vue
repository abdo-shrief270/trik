<script setup lang="ts">
import { MENU_ITEM, PRIORITIES, PRIORITY_STYLE, type Priority } from '../utils/tools'

/**
 * Pick a conversation's priority: an icon and a word for each (never colour alone). With `current` the trigger shows
 * the conversation's priority; without it (the bulk bar) it is just "Priority".
 */
const props = withDefaults(defineProps<{ current?: Priority | null; disabled?: boolean; placement?: 'start' | 'end' }>(), { current: null, disabled: false, placement: 'start' })
const emit = defineEmits<{ pick: [Priority] }>()
const { t } = useI18n()
const shown = computed(() => (props.current && props.current !== 'none' ? props.current : null))
</script>

<template>
  <UiMenu :label="t('inbox.priority.label')" :placement="placement" width="w-56">
    <template #trigger="{ toggle, attrs }">
      <UiButton variant="secondary" size="sm" data-tool="priority" :disabled="disabled" v-bind="attrs" @click="toggle">
        <UiIcon :name="PRIORITY_STYLE[shown ?? 'high'].icon" :size="16" :class="shown ? PRIORITY_STYLE[shown].text : ''" />
        {{ shown ? t(`inbox.priority.${shown}`) : t('inbox.priority.label') }}
        <UiIcon name="chevronDown" :size="14" />
      </UiButton>
    </template>
    <template #default="{ close }">
      <button v-for="p in PRIORITIES" :key="p" type="button" role="menuitem" :class="MENU_ITEM" @click="emit('pick', p); close()">
        <UiIcon :name="PRIORITY_STYLE[p].icon" :size="16" :class="PRIORITY_STYLE[p].text" />
        <span class="flex-1">{{ t(`inbox.priority.${p}`) }}</span>
        <UiIcon v-if="current === p" name="check" :size="16" class="text-indigo" />
      </button>
    </template>
  </UiMenu>
</template>
