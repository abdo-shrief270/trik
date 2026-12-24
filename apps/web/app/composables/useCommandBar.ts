import type { CommandItem, CommandSearch } from '../../layers/ui/utils/command'

/**
 * The command bar's state (M5): whether it is open, the server search it calls when one is registered, and what
 * was opened last in this tab (shown under "Recent" while the box is empty; kept in memory only, never stored).
 *
 *   const command = useCommandBar()
 *   command.open.value = true
 *
 * The typed hook for server search: the screen that owns search calls `command.provideSearch(fn)` once (a plugin
 * or the layout), with a `CommandSearch`: `(query, signal) => Promise<CommandItem[]>`, answering `result` items
 * grouped by `group` ("Customers", "Orders", "Conversations"), limited to what the person may see. Until then the
 * bar offers pages and actions only.
 */
const search = shallowRef<CommandSearch | null>(null)
const recent = shallowRef<CommandItem[]>([])

export function useCommandBar() {
  const open = useState('command-bar', () => false)
  function provideSearch(fn: CommandSearch | null) { search.value = fn }
  /** Remember a page or a result that was opened (not actions), newest first, three at most. */
  function remember(item: CommandItem) {
    if (item.kind === 'action' || !item.to) return
    recent.value = [{ ...item, run: undefined }, ...recent.value.filter((r) => r.id !== item.id)].slice(0, 3)
  }
  function forget() { recent.value = [] }
  return { open, search, recent, provideSearch, remember, forget }
}
