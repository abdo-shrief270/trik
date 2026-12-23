/** Is this a phone's width (below `md`)? For the few places where the phone draws another element, not another style. */
export const usePhone = () => useMediaQuery('(max-width: 47.99rem)', false)

/** Too narrow for a report's widest tables beside what else is on screen: they show as the phone's rows. `panel`: the page has an end panel from 1200 px. */
export const useTight = (panel = false) => useMediaQuery(panel ? '(max-width: 69.99rem), (min-width: 75rem) and (max-width: 87.5rem)' : '(max-width: 69.99rem)', false)
