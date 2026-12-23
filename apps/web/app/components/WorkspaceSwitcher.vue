<script setup lang="ts">
/**
 * The workspace you're working in, and a menu to change it (W65). Three places:
 * `side`: the head of the side panel (a tile, the name, a chevron: UiFrame shows it through the layout);
 * `rail`: a tile in the rail, on pages that have no side panel yet; `bar`: the phone top bar.
 */
const props = withDefaults(defineProps<{ variant?: 'side' | 'rail' | 'bar' }>(), { variant: 'side' })
const session = useSessionStore()
const { t } = useI18n()
const menu = ref<{ close: (refocus?: boolean) => void } | null>(null)
const adding = ref(false)
const inOrganisation = computed(() => session.organizations.some((o) => o.id === session.workspace?.organization_id))
const name = computed(() => session.workspace?.name ?? '')
</script>

<template>
  <div class="min-w-0">
  <!-- `side`: the panel it sits in scrolls, and would cut the menu off; `fixed` without a place keeps it under its button -->
  <UiMenu ref="menu" :label="t('shell.switchWorkspace')" :placement="props.variant === 'rail' ? 'side' : 'start'" :width="`w-80 max-w-[calc(100vw-2rem)] ${props.variant === 'side' ? 'fixed! top-auto! start-auto!' : ''}`">
    <template #trigger="{ toggle, attrs }">
      <UiTooltip v-if="props.variant === 'rail'" :text="name || t('shell.workspace')" side="end" :describe="false">
        <button type="button" v-bind="attrs" class="relative grid size-10 place-items-center rounded-card hit-44 hover:bg-surface-hover" :aria-label="t('shell.workspaceLabel', { name })" @click="toggle">
          <UiAvatar :id="session.workspace?.id" :name="name || '?'" size="xs" square />
          <span v-if="session.unreadElsewhere > 0" class="absolute end-1 top-1 size-2.5 rounded-pill border-2 border-surface-page bg-indigo" aria-hidden="true" />
        </button>
      </UiTooltip>
      <button
        v-else
        type="button"
        v-bind="attrs"
        class="flex min-h-9 w-full min-w-0 items-center gap-2 rounded-control px-1 text-start hover:bg-surface-hover max-md:min-h-11"
        :aria-label="t('shell.workspaceLabel', { name })"
        @click="toggle"
      >
        <span class="relative shrink-0">
          <UiAvatar :id="session.workspace?.id" :name="name || '?'" size="xs" square />
          <span v-if="session.unreadElsewhere > 0" class="absolute -end-1 -top-1 size-2.5 rounded-pill border-2 border-surface-page bg-indigo" aria-hidden="true" />
        </span>
        <strong class="min-w-0 flex-1 truncate font-semibold">{{ name }}</strong>
        <UiIcon name="chevronDown" :size="14" class="shrink-0 text-muted" />
      </button>
    </template>

    <WorkspaceList menu class="max-h-[60dvh] overflow-y-auto" @picked="menu?.close()" />
    <UiMenuDivider />
    <UiMenuItem v-if="inOrganisation" icon="building" to="/settings/organisation" @click="menu?.close(false)">{{ t('shell.organisation') }}</UiMenuItem>
    <UiMenuItem icon="plus" @click="menu?.close(false); adding = true">{{ t('shell.addWorkspace') }}</UiMenuItem>
    <p v-if="session.workspaces.length > 1" class="flex items-center gap-1 px-2.5 pt-1.5 pb-1 text-caption text-muted max-md:hidden">
      <i18n-t keypath="shell.jump" scope="global"><template #keys><UiKbd>Ctrl</UiKbd> <UiKbd>2</UiKbd></template></i18n-t>
    </p>
  </UiMenu>
  <AddWorkspace v-model="adding" />
  </div>
</template>
