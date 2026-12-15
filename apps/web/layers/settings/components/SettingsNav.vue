<script setup lang="ts">
/**
 * The settings sections the member may open, grouped, as a vertical list of links (each section is its own page).
 * Beside the page from `md`; on a phone it is the list at /settings (`list`: rows with a chevron, nothing marked
 * current, as no section is open yet).
 */
const props = withDefaults(defineProps<{ list?: boolean }>(), { list: false })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()

// The organisation page: only for someone in the people list of this workspace's organisation.
const inOrganisation = computed(() => session.organizations.some((o) => o.id && o.id === session.workspace?.organization_id))
const groups = computed(() => settingsNav(can, enabled, inOrganisation.value))
const current = computed(() => settingsSection(route.path))
const ICON: Record<string, IconName> = { account: 'user', workspace: 'settings', team: 'user', audit: 'clock', organisation: 'building', whatsapp: 'phone', stores: 'store', billing: 'orders', confirmation: 'rules', risk: 'alert', privacy: 'eye', quickReplies: 'rules', tags: 'tag', teamHours: 'clock', messageCosts: 'results', reportEmails: 'mail' }
// On a phone the account page is /settings?section=account: /settings alone is the list of sections.
// From `md`, /settings shows the account page beside this list, so Account is current there (`aria-current`).
const desktop = ref(false)
let mq: MediaQueryList | undefined
const onMq = () => { desktop.value = !!mq?.matches }
onMounted(() => { mq = window.matchMedia('(min-width: 48rem)'); onMq(); mq.addEventListener('change', onMq) })
onBeforeUnmount(() => mq?.removeEventListener('change', onMq))
const marked = (id: string) => current.value === id && (!props.list || desktop.value)
const target = (item: { id: string; to: string }) => (item.id === 'account' ? { path: item.to, query: { section: 'account' } } : item.to)
</script>

<template>
  <nav :aria-label="t('settingsNav.label')">
    <div v-for="g in groups" :key="g.id" class="mb-4 last:mb-0">
      <p v-if="g.id === 'workspace' || g.id === 'orders' || g.id === 'inbox'" class="px-3 pb-1 text-caption font-semibold text-muted">{{ t(`settingsNav.groups.${g.id}`) }}</p>
      <ul class="flex flex-col gap-0.5">
        <li v-for="item in g.items" :key="item.id">
          <NuxtLink
            :to="target(item)"
            :aria-current="marked(item.id) ? 'page' : undefined"
            class="flex min-h-11 items-center gap-3 rounded-control px-3 py-2 text-body transition-colors duration-fast"
            :class="[
              current === item.id ? (props.list ? 'font-medium text-ink hover:bg-ink/5 md:bg-indigo-soft md:font-semibold md:text-indigo-strong' : 'bg-indigo-soft font-semibold text-indigo-strong') : 'font-medium text-ink hover:bg-ink/5',
              props.list ? 'max-md:min-h-12 max-md:bg-surface' : '',
            ]"
          >
            <UiIcon :name="ICON[item.id] ?? 'settings'" :size="18" :class="current === item.id && !props.list ? '' : 'text-muted'" />
            <span class="min-w-0 flex-1">{{ t(`settingsNav.${item.id}`) }}</span>
            <UiIcon name="chevronRight" :size="16" class="text-muted md:hidden" />
          </NuxtLink>
        </li>
      </ul>
    </div>
  </nav>
</template>
