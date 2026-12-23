<script setup lang="ts">
import type { CommandItem } from '../../layers/ui/utils/command'
import type { IconName } from '../../layers/ui/utils/icons'
import { AGENT_STATUSES } from '../utils/agentStatus'

/**
 * The seller app's command bar (M5): Ctrl+K / Cmd+K from anywhere, or the search icon in the rail. It lists the
 * pages this member may open (the same lists as the menus: permissions and features decide), and the actions
 * that are theirs to take: a new order, switching workspace, their own status, the theme, the language, the
 * shortcuts, support and signing out. Where the `command_bar` feature is on it also finds customers, orders and conversations
 * (`useServerSearch()`); where it is not, nothing pretends to search.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const mayLeave = useWorkspaceLeave()
const { can } = usePermissions()
const { enabled, view, isNew } = useFeatures()
// The organisation page: only for someone in the people list of this workspace's organisation (as in SettingsNav).
const inOrganisation = computed(() => session.organizations.some((o) => o.id && o.id === session.workspace?.organization_id))
const command = useCommandBar()
useServerSearch()
const toast = useToast()
const theme = useTheme()
const { other, set: setLanguage } = useLanguage()
const shortcuts = useShortcutsSheet()
const agent = useAgentStatus()

const items = computed<CommandItem[]>(() => {
  const nav = shellNav(can, enabled, (f) => ({ view: view(f), isNew: isNew(f) })).rail
  const pages = pageCommands(nav, settingsNav(can, enabled, inOrganisation.value), t, { pages: t('shell.command.jump'), settings: t('nav.settings') })
  const actions = t('shell.command.actions')
  const list: CommandItem[] = [...pages]
  if (enabled('orders') && can('orders.orders.create')) list.push({ id: 'do:new-order', kind: 'action', group: actions, label: t('shell.command.newOrder'), icon: 'plus', to: '/orders/new', keywords: ['order', 'new'] })
  if (view('crm') === 'on') {
    const customers: [string, string, string, IconName][] = [['segments', 'contacts.segments.view', '/contacts/segments', 'filter'], ['deals', 'contacts.deals.view', '/contacts/deals', 'coin'], ['tasks', 'contacts.tasks.view', '/contacts/tasks', 'confirm']]
    for (const [id, permission, to, icon] of customers) if (can(permission)) list.push({ id: `page:${id}`, kind: 'page', group: t('shell.command.jump'), label: t(`customers.side.${id}`), icon, to, keywords: [id] })
  }
  if (view('chat_commerce') === 'on' && can('commerce.catalog.view')) list.push({ id: 'page:products', kind: 'page', group: t('shell.command.jump'), label: t('products.title'), icon: 'box', to: '/products', keywords: ['products', 'stock'] })
  if (can('whatsapp.numbers.manage') || can('commerce.stores.manage')) list.push({ id: 'do:setup', kind: 'action', group: actions, label: t('shell.command.setup'), icon: 'rules', to: '/setup', keywords: ['setup', 'onboarding', 'start'] })
  for (const w of switcherOrder(session.organizations, session.workspaces)) {
    if (!w.id || w.id === session.workspaceId) continue
    list.push({
      id: `do:workspace:${w.id}`, kind: 'action', group: actions, label: t('shell.command.switchTo', { workspace: w.name ?? '' }), icon: 'store', keywords: ['workspace'],
      run: async () => { if (!(await mayLeave())) return; session.selectWorkspace(w.id!); refreshNuxtData(); toast.success(t('shell.switched', { workspace: w.name ?? '' })) },
    })
  }
  if (agent.available.value) {
    for (const s of AGENT_STATUSES) {
      if (s === agent.status.value) continue
      list.push({
        id: `do:status:${s}`, kind: 'action', group: actions, label: t('shell.command.status', { status: t(`agentStatus.${s}`) }), icon: 'user', keywords: ['status', s],
        run: async () => { try { await agent.set(s); toast.success(t(`agentStatus.set.${s}`)) } catch { toast.error(t('errors.generic')) } },
      })
    }
  }
  for (const c of THEME_CHOICES) {
    if (c === theme.choice.value) continue
    list.push({ id: `do:theme:${c}`, kind: 'action', group: actions, label: t('shell.command.theme', { theme: t(`ui.theme.${c}`) }), icon: c === 'light' ? 'sun' : c === 'dark' ? 'moon' : 'monitor', keywords: ['theme', 'dark', 'light'], run: () => theme.set(c) })
  }
  if (other.value) list.push({ id: 'do:language', kind: 'action', group: actions, label: other.value.name ?? other.value.code, icon: 'globe', keywords: ['language', 'arabic', 'english', 'عربي', 'انجليزي'], run: () => setLanguage(other.value!.code) })
  list.push({ id: 'do:shortcuts', kind: 'action', group: actions, label: t('shortcuts.title'), icon: 'keyboard', keys: ['?'], run: () => { shortcuts.value = true } })
  list.push({ id: 'do:support', kind: 'action', group: actions, label: t('support.contact'), icon: 'mail', to: '/support' })
  list.push({ id: 'do:guides', kind: 'action', group: actions, label: t('shell.help.all'), icon: 'book', run: () => { window.open(helpUrl('index', locale.value), '_blank', 'noopener') } })
  list.push({ id: 'do:sign-out', kind: 'action', group: actions, label: t('auth.signOut'), icon: 'logout', run: () => session.signOut() })
  return list
})

// "Recent" shows a page as the menus have it now (its name in this language), and not at all once it is off or no
// longer this member's; a customer or an order found by search belongs to one workspace.
const recent = computed(() => command.recent.value.flatMap((r) => {
  if (r.kind !== 'page') return [r]
  const page = items.value.find((i) => i.id === r.id)
  return page ? [{ ...page }] : []
}))
// neither the next account on this computer nor another workspace sees what was opened in this one
watch(() => [session.user?.id, session.workspaceId], () => command.forget())
</script>

<template>
  <UiCommandBar v-model="command.open.value" :items="command.open.value ? items : []" :recent="command.open.value ? recent : []" :search="command.search.value ?? undefined" @ran="command.remember" />
</template>
