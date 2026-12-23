/** Is this a phone's width (below `md`)? For the few places where the phone draws another element, not another style. */
export const usePhone = () => useMediaQuery('(max-width: 47.99rem)', false)
