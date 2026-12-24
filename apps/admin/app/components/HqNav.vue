<script setup lang="ts">
/**
 * The HQ side panel, shared by the desktop column and the drawer (tablet and phone): the name with the red Staff tag,
 * the search (it opens the command bar), and the four groups with their counts (only what the staff member's
 * `platform.*` permissions allow: the API checks again anyway). In the drawer the person and signing out sit at the
 * bottom (`foot`); on a computer they are in the rail. The navigation is named with `aria-label` and its groups are
 * labelled lists, not headings: the panel comes first in the page, and no heading may come before the page's `h1`.
 */
defineProps<{ labelId: string; foot?: boolean }>()
const emit = defineEmits<{ navigate: [] }>()
const { t, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const command = useHqCommand()
const { counts } = useHqCounts()
const { signOut, signingOut } = useHqAccount()
const groups = computed(() => navGroups(session.can))
const closed = useState<string[]>('hq-nav-closed', () => [])
const toggle = (id: string) => (closed.value = closed.value.includes(id) ? closed.value.filter((x) => x !== id) : [...closed.value, id])
const active = (to: string) => navActive(route.path, to)
function find() {
  emit('navigate')
  command.open.value = true
}
</script>

<template>
  <div class="flex h-full flex-col border-e border-line bg-surface-page text-ink">
    <div class="flex h-topbar shrink-0 items-center gap-2 px-4">
      <span class="font-display text-title font-semibold">{{ t('shell.name') }}</span>
      <span class="ms-auto rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold text-white">{{ t('shell.staff') }}</span>
      <slot name="close" />
    </div>
    <div class="shrink-0 px-2.5 pb-1">
      <button type="button" class="flex h-9 w-full items-center gap-2 rounded-control border border-line-strong bg-surface px-2.5 text-start text-muted hover:bg-surface-hover max-md:h-11" data-test="hq-search" @click="find">
        <UiIcon name="search" :size="16" class="shrink-0" /><span class="min-w-0 flex-1 truncate">{{ t('shell.searchHint') }}</span><UiKbd class="max-desk:hidden">Ctrl K</UiKbd>
      </button>
    </div>
    <nav class="relative min-h-0 flex-1 overflow-y-auto px-2.5 pb-4" :aria-label="t('nav.main')">
      <div v-for="g in groups" :key="g.id" class="mt-3">
        <button :id="`${labelId}-${g.id}`" type="button" class="flex w-full items-center gap-1 rounded-control px-2 py-1 text-xs font-semibold text-muted hover:text-ink" :aria-expanded="!closed.includes(g.id)" @click="toggle(g.id)">
          <UiIcon name="chevronDown" :size="12" class="transition-transform duration-fast" :class="closed.includes(g.id) ? '-rotate-90 rtl:rotate-90' : ''" />{{ t(`nav.groups.${g.id}`) }}
        </button>
        <ul v-show="!closed.includes(g.id)" class="flex flex-col gap-px" :aria-labelledby="`${labelId}-${g.id}`">
          <li v-for="item in g.items" :key="item.to">
            <NuxtLink
              :to="item.to"
              :aria-current="navActive(route.path, item.to) ? 'page' : undefined"
              class="flex min-h-[31px] items-center gap-2 rounded-control px-2 py-[5px] transition-colors duration-fast max-md:min-h-11"
              :class="active(item.to) ? 'bg-indigo-soft font-semibold text-indigo-strong' : 'text-ink hover:bg-surface-hover'"
              @click="emit('navigate')"
            >
              <UiIcon :name="item.icon" :size="15" class="shrink-0" />
              <span class="min-w-0 truncate">{{ t(`nav.${item.key}`) }}</span>
              <template v-if="item.count && counts[item.count] !== undefined">
                <span v-if="item.count !== 'alerts'" class="ms-auto text-caption tabular-nums" :class="active(item.to) ? '' : 'text-muted'">{{ formatNumber(counts[item.count], locale) }}</span>
                <UiChip v-else-if="counts.alerts" tone="bad" class="ms-auto">{{ formatNumber(counts.alerts, locale) }}</UiChip>
              </template>
            </NuxtLink>
          </li>
        </ul>
      </div>
    </nav>
    <div v-if="foot" class="flex shrink-0 items-center gap-2.5 border-t border-line px-4 py-3">
      <UiAvatar :id="session.staff.value?.id" :name="session.staff.value?.name ?? '–'" size="md" />
      <p class="min-w-0 flex-1">
        <span class="block truncate font-semibold">{{ session.staff.value?.name }}</span>
        <span class="block truncate text-caption text-muted">{{ session.staff.value?.role ? t('shell.staffRole', { role: t(`roles.${session.staff.value.role}`) }) : '' }}</span>
      </p>
      <UiButton icon="logout" :label="t('shell.signOut')" variant="ghost" :loading="signingOut" @click="emit('navigate'); signOut()" />
    </div>
  </div>
</template>
