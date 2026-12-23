<script setup lang="ts">
import type { Automation } from '../utils/automations'

/**
 * The side panel of one automation (W40, W42): every automation with its switch, so another one is a click away. On
 * publishes nothing: a draft has no switch until its first publish.
 */
defineProps<{ current: string }>()
const emit = defineEmits<{ changed: [a: Automation] }>()
const { t } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { list, put, status } = useAutomations()
const { triggerTitle } = useAutomationText()
const { busy, pause, resume } = useAutomationActions((a) => { put(a); emit('changed', a) })
const mayEdit = computed(() => can('automations.automations.manage') && !session.suspended)
const adding = ref(false)
</script>

<template>
  <div>
    <UiButton v-if="can('automations.automations.manage')" block :disabled="session.suspended" @click="adding = true"><UiIcon name="plus" :size="16" />{{ t('automations.new.action') }}</UiButton>
    <UiSkeletonRows v-if="status === 'pending' && !list.length" class="mt-3" shape="list" :rows="4" />
    <nav v-else class="mt-3" :aria-label="t('automations.title')">
      <ul class="flex flex-col gap-0.5">
        <li v-for="a in list" :key="a.id" class="flex items-center gap-2 rounded-control pe-2" :class="a.id === current ? 'bg-indigo-soft' : 'hover:bg-surface-hover'">
          <NuxtLink :to="`/automations/${a.id}`" class="min-w-0 flex-1 px-2 py-2" :aria-current="a.id === current ? 'page' : undefined">
            <span class="block font-medium break-words" :class="a.id === current ? 'text-indigo-strong' : ''"><bdi>{{ a.name }}</bdi></span>
            <span class="block truncate text-caption text-muted">{{ a.trigger ? triggerTitle({ type: a.trigger as never }) : t('automations.triggers.none') }}</span>
          </NuxtLink>
          <UiSwitch
            v-if="a.published_version" :model-value="a.status === 'active'" hide-label :label="t('automations.switch', { name: a.name })" :disabled="!mayEdit || !!busy" :loading="busy === a.id"
            @update:model-value="(on) => (on ? resume(a) : pause(a))"
          />
          <UiChip v-else>{{ t('automations.status.draft') }}</UiChip>
        </li>
      </ul>
    </nav>
    <AutomationNew v-model="adding" />
  </div>
</template>
