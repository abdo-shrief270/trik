/**
 * A name inside a sentence of the other direction ("Merged by كريم · 22 Dec"): wrapped in Unicode isolates, so the
 * words and numbers after it keep their places. For text put into a message; in a template use `<bdi>`.
 */
export const isolate = (text: string | null | undefined): string => (text ? `\u2068${text}\u2069` : '')
