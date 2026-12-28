<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import type { SideItem } from '../../layers/ui/components/UiSideGroup.vue'

/**
 * The saved views in a list's side panel, under its queue or status: a star for your own, people for one the team shares, with who
 * shared it. A view this person's role can't use stays in the list, quiet and locked: a press opens the window that says why.
 *
 *   <SavedViews list="orders" :active="activeView" :to="viewAddress" @manage="viewsOpen = true" />
 *
 * `manage` false (the comments page): no "+", and nothing at all while there are no views.
 */
const props = withDefaults(defineProps<{ list: ViewList; active: string | null; to: (v: ListView) => RouteLocationRaw; manage?: boolean }>(), { manage: true })
const emit = defineEmits<{ manage: [] }>()
const { t } = useI18n()
const { views, authorOf } = useListViews(props.list)
const items = computed<SideItem[]>(() => views.value.filter((v) => v.usable || props.manage).map((v) => ({
  key: v.id, label: v.name, icon: !v.usable ? 'lock' as const : v.shared ? 'users' as const : 'star' as const,
  to: v.usable ? props.to(v) : undefined, active: v.usable && props.active === v.id, muted: !v.usable, note: authorOf(v) || undefined,
})))
const pressed = (id: string) => { if (views.value.some((v) => v.id === id && !v.usable)) emit('manage') }
</script>

<template>
  <UiSideGroup v-if="items.length || manage" :title="t('views.title')" :items="items" collapsible data-saved-views @select="pressed">
    <template v-if="manage" #action><UiButton icon="plus" variant="ghost" size="sm" aria-haspopup="dialog" :label="t('views.manage')" data-save-view @click="emit('manage')" /></template>
  </UiSideGroup>
</template>
