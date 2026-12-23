/**
 * What the inbox searches for (null: nothing), shared by the list and the side panel. In memory only: a search is a
 * customer's name or number, and an address stays in the browser's history, in shared links and in server logs. A
 * saved view with a search travels as its id (`?v=`), never as its words.
 */
export const useInboxSearch = () => useState<string | null>('inbox-asked', () => null)
