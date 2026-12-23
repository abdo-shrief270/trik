<script setup lang="ts">
import type { CommandItem, CommandQuery } from '../../../web/layers/ui/utils/command'

/**
 * HQ's command bar: Ctrl+K, or the search box of the side panel. The pages this role may open, a few actions of one's
 * own, and a server search over workspaces (name, id, a member's email, a number's digits) and users (email, name,
 * id), each only with the permission its page needs. Account details only, never a customer or a message.
 */
const { t } = useI18n()
const session = useAdminSession()
const command = useHqCommand()
const theme = useTheme()
const { access, signOut, other, switchLanguage } = useHqAccount()

const items = computed<CommandItem[]>(() => {
  const list: CommandItem[] = navGroups(session.can).flatMap((g) => g.items).map((i) => ({ id: `p:${i.to}`, kind: 'page', group: t('shell.command.jump'), label: t(`nav.${i.key}`), icon: i.icon, to: i.to, keywords: [i.key] }))
  if (session.can('platform.workspaces.view')) list.push({ id: 'p:/plans/features', kind: 'page', group: t('shell.command.jump'), label: t('pf.title'), icon: 'card', to: '/plans/features', keywords: ['matrix', 'plans'] })
  const group = t('shell.command.actions')
  for (const c of THEME_CHOICES) {
    if (c !== theme.choice.value) list.push({ id: `do:theme:${c}`, kind: 'action', group, label: t('shell.command.theme', { theme: t(`ui.theme.${c}`) }), icon: c === 'light' ? 'sun' : c === 'dark' ? 'moon' : 'monitor', keywords: ['theme'], run: () => theme.set(c) })
  }
  list.push({ id: 'do:language', kind: 'action', group, label: other.value.name, icon: 'globe', keywords: ['language', 'عربي', 'english'], run: switchLanguage })
  list.push({ id: 'do:access', kind: 'action', group, label: t('overview.yourAccess'), icon: 'shield', run: () => { access.value = true } })
  list.push({ id: 'do:sign-out', kind: 'action', group, label: t('shell.signOut'), icon: 'logout', run: signOut })
  return list
})

async function search(query: CommandQuery, signal: AbortSignal): Promise<CommandItem[]> {
  const api = useAdminApi()
  const q = query.text
  const [workspaces, users] = await Promise.all([
    session.can('platform.workspaces.view') && query.mode !== 'people' ? adminCall(() => api.GET('/admin/workspaces', { params: { query: { q, per_page: 5 } }, signal })) : null,
    session.can('platform.users.view') && query.mode !== 'orders' ? adminCall(() => api.GET('/admin/users', { params: { query: { q, per_page: 5 } }, signal })) : null,
  ])
  return [
    ...(workspaces?.data ?? []).map((w): CommandItem => ({ id: `w:${w.id}`, kind: 'result', group: t('nav.workspaces'), label: w.name, hint: w.owner_email ?? undefined, icon: 'store', to: `/workspaces/${w.id}`, scope: 'orders' })),
    ...(users?.data ?? []).map((u): CommandItem => ({ id: `u:${u.id}`, kind: 'result', group: t('nav.users'), label: u.name, hint: u.email, icon: 'user', to: `/users/${u.id}`, scope: 'people' })),
  ]
}

function onKey(e: KeyboardEvent) {
  if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && e.code === 'KeyK') {
    e.preventDefault()
    command.open.value = !command.open.value
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <UiCommandBar v-model="command.open.value" :items="command.open.value ? items : []" :recent="command.open.value ? command.recent.value : []" :search="search" :placeholder="t('shell.searchHint')" @ran="command.remember" />
</template>
