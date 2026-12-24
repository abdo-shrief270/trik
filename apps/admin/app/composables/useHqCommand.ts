import type { CommandItem } from '../../../web/layers/ui/utils/command'

/** The command bar's state in HQ: open or not, and the pages and accounts opened last in this tab (memory only). */
const recent = shallowRef<CommandItem[]>([])

export function useHqCommand() {
  const open = useState('hq-command', () => false)
  function remember(item: CommandItem) {
    if (item.kind === 'action' || !item.to) return
    recent.value = [{ ...item, run: undefined }, ...recent.value.filter((r) => r.id !== item.id)].slice(0, 3)
  }
  return { open, recent, remember, forget: () => (recent.value = []) }
}
