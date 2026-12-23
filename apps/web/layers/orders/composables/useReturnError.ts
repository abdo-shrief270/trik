/** The message for a failed rescue or return action, in the user's language (`returns.errors.*`, then the orders' own). */
export function useReturnError() {
  const { t, te } = useI18n()
  const ops = useOpsError()
  return (e: unknown): string => (e instanceof ApiError && te(`returns.errors.${e.code}`) ? t(`returns.errors.${e.code}`) : ops(e))
}
