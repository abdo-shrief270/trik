<script setup lang="ts">
/**
 * The workspaces the member can work in, grouped by organization, with where work is waiting in each. Picking one
 * switches to it. Used inside the switcher's menu (`menu`: items are menu items) and in the phone "More" sheet.
 */
const props = withDefaults(defineProps<{ menu?: boolean }>(), { menu: false })
const emit = defineEmits<{ picked: [] }>()
const session = useSessionStore()
const { t } = useI18n()

// Grouped by the caller's organizations, plus the workspaces they were added to in someone else's organization
// (an agent invited to a store: /auth/me lists the workspace, but not that organization).
const groups = computed(() => {
  const orgs = session.organizations.map((o) => ({ id: o.id ?? '', name: o.name ?? '', workspaces: o.workspaces ?? [] }))
  const inOrgs = new Set(orgs.flatMap((o) => o.workspaces.map((w) => w.id)))
  const shared = session.workspaces.filter((w) => !inOrgs.has(w.id))
  if (!orgs.length) return [{ id: 'all', name: '', workspaces: session.workspaces }]
  return shared.length ? [...orgs, { id: 'shared', name: t('shell.sharedWithYou'), workspaces: shared }] : orgs
})

// Ctrl / Cmd + 1…9 switches by this position (the layout binds it): show the number beside the first nine.
const position = (id?: string) => switcherOrder(session.organizations, session.workspaces).findIndex((w) => w.id === id)

function pick(id: string) {
  if (id !== session.workspaceId) {
    session.selectWorkspace(id)
    // Everything on screen belongs to a workspace: reload the current page's data from scratch.
    refreshNuxtData()
  }
  emit('picked')
}
</script>

<template>
  <div>
    <section v-for="g in groups" :key="g.id" class="py-1">
      <p v-if="g.name" class="flex items-center gap-1.5 px-3 pt-2 pb-1 text-xs font-semibold text-muted"><UiIcon name="building" :size="14" />{{ g.name }}</p>
      <button
        v-for="w in g.workspaces"
        :key="w.id"
        type="button"
        :role="props.menu ? 'menuitem' : undefined"
        class="flex min-h-12 w-full items-center gap-3 rounded-control px-3 py-2 text-start hover:bg-paper focus:bg-paper"
        :class="props.menu ? 'focus:outline-none' : ''"
        :aria-current="w.id === session.workspaceId ? 'true' : undefined"
        @click="pick(w.id!)"
      >
        <UiAvatar :id="w.id" :name="w.name ?? '?'" size="sm" square />
        <span class="min-w-0 flex-1">
          <span class="block truncate font-semibold">{{ w.name }}</span>
          <span class="block text-xs text-muted">{{ t(`roles.${w.role ?? 'agent'}`) }}</span>
        </span>
        <UiBadge v-if="(w.badges?.unread ?? 0) > 0" tone="indigo" :count="w.badges!.unread" :aria-label="t('shell.unreadCount', { n: w.badges!.unread })" />
        <UiIcon v-if="w.id === session.workspaceId" name="check" :size="18" class="text-indigo" />
        <kbd v-else-if="session.workspaces.length > 1 && position(w.id) >= 0 && position(w.id) < 9" class="rounded-md border border-line px-1.5 py-0.5 font-sans text-xs text-muted max-md:hidden" dir="ltr" aria-hidden="true">{{ position(w.id) + 1 }}</kbd>
      </button>
    </section>
  </div>
</template>
