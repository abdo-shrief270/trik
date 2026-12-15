<script setup lang="ts">
import type { Team } from '~/composables/useTeams'
import type { BulkBody, InboxTag } from '../composables/useInboxTools'
import { MENU_ITEM, type InboxQueue } from '../utils/tools'

/**
 * The bar over the list while conversations are ticked: assign, move to a team, close or reopen, tag, snooze, priority. Each button
 * is one bulk request for all the ticked rows; the page shows what happened to each.
 */
const props = defineProps<{
  count: number
  /** Rows loaded in the list (for "select all loaded"). */
  loaded: number
  queue: InboxQueue
  members: { user_id?: string; name?: string }[]
  canAssignOthers: boolean
  tags: InboxTag[]
  /** The workspace's teams (#84); empty for someone who can't see them: no "Move to team". */
  teams?: Team[]
  canManageTags: boolean
  timeZone: string
  busy: boolean
}>()
const emit = defineEmits<{ act: [Omit<BulkBody, 'conversation_ids'>]; all: []; clear: []; tagsCreated: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const tagMode = ref<'add' | 'remove' | null>(null)
const tagOpen = computed({ get: () => !!tagMode.value, set: (v) => { if (!v) tagMode.value = null } })
function applyTags(ids: string[]) {
  emit('act', { action: tagMode.value === 'remove' ? 'untag' : 'tag', tag_ids: ids })
  tagMode.value = null
}
const all = computed(() => props.count >= Math.min(props.loaded, 100))
</script>

<template>
  <div class="border-b border-indigo/20 bg-indigo-soft px-4 py-2.5" role="region" :aria-label="t('board.bulk.label')" data-bulk-bar>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <span class="font-semibold text-indigo-strong">{{ t('board.bulk.selected', { n: formatNumber(count, locale) }) }}</span>
      <button v-if="!all" type="button" class="relative text-sm font-semibold text-indigo-strong hit-44 hover:underline" @click="emit('all')">{{ t('inbox.bulk.all', { n: formatNumber(Math.min(loaded, 100), locale) }) }}</button>
      <button type="button" class="relative ms-auto text-sm font-semibold text-muted hit-44 hover:text-ink" @click="emit('clear')">{{ t('inbox.bulk.done') }}</button>
    </div>
    <div v-if="count" class="mt-2 flex flex-wrap items-center gap-2">
      <UiMenu :label="t('inbox.assign')" width="w-64">
        <template #trigger="{ toggle, attrs }">
          <UiButton variant="secondary" size="sm" :disabled="busy" v-bind="attrs" @click="toggle"><UiIcon name="user" :size="16" />{{ t('inbox.assign') }}<UiIcon name="chevronDown" :size="14" /></UiButton>
        </template>
        <template #default="{ close }">
          <button type="button" role="menuitem" :class="MENU_ITEM" @click="emit('act', { action: 'assign', assignee_id: session.user?.id ?? null }); close()">
            <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="sm" /><span class="flex-1 truncate">{{ t('inbox.bulk.assignMe') }}</span>
          </button>
          <template v-if="canAssignOthers">
            <button v-for="m in members.filter((x) => x.user_id !== session.user?.id)" :key="m.user_id" type="button" role="menuitem" :class="MENU_ITEM" @click="emit('act', { action: 'assign', assignee_id: m.user_id ?? null }); close()">
              <UiAvatar :id="m.user_id" :name="m.name ?? '?'" size="sm" /><span class="flex-1 truncate" dir="auto">{{ m.name }}</span>
            </button>
          </template>
          <button type="button" role="menuitem" :class="[MENU_ITEM, 'mt-1 border-t border-line text-muted']" @click="emit('act', { action: 'assign', assignee_id: null }); close()">
            <UiIcon name="x" :size="16" />{{ t('inbox.unassign') }}
          </button>
        </template>
      </UiMenu>
      <UiMenu v-if="teams?.length" :label="t('inbox.team.move')" width="w-64">
        <template #trigger="{ toggle, attrs }">
          <UiButton variant="secondary" size="sm" :disabled="busy" data-bulk="team" v-bind="attrs" @click="toggle"><UiIcon name="building" :size="16" />{{ t('inbox.bulk.team') }}<UiIcon name="chevronDown" :size="14" /></UiButton>
        </template>
        <template #default="{ close }">
          <p class="px-3 pt-1.5 pb-1 text-caption text-muted">{{ t('inbox.bulk.teamHint') }}</p>
          <button v-for="x in teams" :key="x.id" type="button" role="menuitem" :class="MENU_ITEM" @click="emit('act', { action: 'team', team_id: x.id }); close()">
            <UiIcon name="building" :size="16" class="shrink-0 text-muted" /><span class="flex-1 truncate" dir="auto">{{ x.name }}</span>
          </button>
          <button type="button" role="menuitem" :class="[MENU_ITEM, 'mt-1 border-t border-line text-muted']" @click="emit('act', { action: 'team', team_id: null }); close()">
            <UiIcon name="x" :size="16" />{{ t('inbox.team.none') }}
          </button>
        </template>
      </UiMenu>
      <UiButton v-if="queue === 'closed'" variant="secondary" size="sm" :disabled="busy" @click="emit('act', { action: 'reopen' })">{{ t('inbox.reopen') }}</UiButton>
      <UiButton v-else variant="secondary" size="sm" :disabled="busy" @click="emit('act', { action: 'close' })"><UiIcon name="check" :size="16" />{{ t('inbox.close') }}</UiButton>
      <UiMenu :label="t('inbox.tags.label')" width="w-56">
        <template #trigger="{ toggle, attrs }">
          <UiButton variant="secondary" size="sm" :disabled="busy" v-bind="attrs" @click="toggle"><UiIcon name="tag" :size="16" />{{ t('inbox.tags.label') }}<UiIcon name="chevronDown" :size="14" /></UiButton>
        </template>
        <template #default="{ close }">
          <button type="button" role="menuitem" :class="MENU_ITEM" @click="close(false); tagMode = 'add'"><UiIcon name="plus" :size="16" class="text-muted" />{{ t('inbox.bulk.tag') }}</button>
          <button type="button" role="menuitem" :class="MENU_ITEM" @click="close(false); tagMode = 'remove'"><UiIcon name="minus" :size="16" class="text-muted" />{{ t('inbox.bulk.untag') }}</button>
        </template>
      </UiMenu>
      <UiButton v-if="queue === 'snoozed'" variant="secondary" size="sm" :disabled="busy" @click="emit('act', { action: 'unsnooze' })"><UiIcon name="bell" :size="16" />{{ t('inbox.snooze.wake') }}</UiButton>
      <SnoozeMenu v-else-if="queue !== 'closed'" :time-zone="timeZone" :disabled="busy" @pick="emit('act', { action: 'snooze', ...$event })" />
      <PriorityMenu :disabled="busy" @pick="emit('act', { action: 'priority', priority: $event })" />
      <UiSpinner v-if="busy" class="text-indigo" />
    </div>
    <TagPicker v-model="tagOpen" :mode="tagMode ?? 'add'" :tags="tags" :can-manage="canManageTags && tagMode === 'add'" @apply="applyTags" @created="emit('tagsCreated')" />
  </div>
</template>
