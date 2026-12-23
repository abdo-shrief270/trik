/** The API's connection statuses in words (`active` → "Connected"); one we have no words for is shown as it came. */
export function useStatusWord() {
  const { t, te } = useI18n()
  return (s: string) => (te(`workspace.statuses.${s}`) ? t(`workspace.statuses.${s}`) : s)
}
