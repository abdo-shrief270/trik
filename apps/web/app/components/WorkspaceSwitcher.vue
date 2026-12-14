<script setup lang="ts">
/**
 * The workspace you're working in, and a menu to change it. `variant="rail"`: in the desktop rail (the name shows
 * when the rail is `wide`); `variant="bar"`: in the phone top bar (avatar, name, chevron; the menu opens below).
 */
const props = withDefaults(defineProps<{ variant?: 'rail' | 'bar'; wide?: boolean }>(), { variant: 'rail', wide: false })
const session = useSessionStore()
const { t } = useI18n()
const menu = ref<{ close: (refocus?: boolean) => void } | null>(null)
const name = computed(() => session.workspace?.name ?? '')
</script>

<template>
  <UiMenu ref="menu" :label="t('shell.switchWorkspace')" :placement="props.variant === 'rail' ? 'side' : 'start'" width="w-80 max-w-[calc(100vw-2rem)]">
    <template #trigger="{ toggle, attrs }">
      <button
        v-if="props.variant === 'bar'"
        type="button"
        v-bind="attrs"
        class="flex h-11 max-w-full min-w-0 items-center gap-2.5 rounded-control pe-2 text-start text-white hover:bg-white/6"
        :aria-label="t('shell.workspaceLabel', { name })"
        @click="toggle"
      >
        <span class="relative shrink-0">
          <UiAvatar :id="session.workspace?.id" :name="name || '?'" size="sm" square />
          <span v-if="session.unreadElsewhere > 0" class="absolute -end-1 -top-1 size-3 rounded-full border-2 border-ink bg-indigo" aria-hidden="true" />
        </span>
        <span class="min-w-0 truncate text-body font-semibold">{{ name }}</span>
        <UiIcon name="chevronDown" :size="16" class="text-mist" />
      </button>
      <AppRailItem v-else v-bind="attrs" :label="name || t('shell.workspace')" :wide="props.wide" :aria-label="t('shell.workspaceLabel', { name })" @click="toggle">
        <UiAvatar :id="session.workspace?.id" :name="name || '?'" size="sm" square />
        <span v-if="session.unreadElsewhere > 0" class="absolute -end-1 -top-1 size-3 rounded-full border-2 border-ink bg-indigo" aria-hidden="true" />
      </AppRailItem>
    </template>

    <WorkspaceList menu class="max-h-[70dvh] overflow-y-auto" @picked="menu?.close()" />
  </UiMenu>
</template>
