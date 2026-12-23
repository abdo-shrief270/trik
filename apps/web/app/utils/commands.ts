/**
 * The pages the command bar can jump to (M5), from the same lists the menus use, so a page a member cannot open or
 * whose feature is off is never offered. Pure; tested in tests/unit/commands.spec.ts.
 */
import type { CommandItem } from '../../layers/ui/utils/command'
import { navLabel, type SettingsNavGroup, type ShellNavItem } from './shell'

/**
 * `nav`: the rail's destinations for this member (`shellNav(...).rail`); a locked or coming-soon one is left out
 * (the bar never lists a page that would only explain itself). `settings`: the settings groups they may open.
 * `t` translates (`nav.*`, `settingsNav.*`), `groups` are the two headings, already translated.
 */
export function pageCommands(
  nav: readonly ShellNavItem[],
  settings: readonly SettingsNavGroup[],
  t: (key: string) => string,
  groups: { pages: string; settings: string },
): CommandItem[] {
  const pages: CommandItem[] = nav
    .filter((i) => i.mark !== 'locked' && i.mark !== 'soon')
    .map((i) => ({ id: `page:${i.id}`, kind: 'page', group: groups.pages, label: t(`nav.${navLabel(i)}`), icon: i.icon, to: i.to, keywords: [i.id, navLabel(i)] }))
  const sections: CommandItem[] = settings.flatMap((g) => g.items).map((i) => ({
    id: `settings:${i.id}`, kind: 'page', group: groups.settings, label: t(`settingsNav.${i.id}`), icon: 'settings', to: i.to, keywords: [i.id, 'settings'],
  }))
  return [...pages, ...sections]
}
