/**
 * Where "Start on WhatsApp" goes: a chat with Trik's business number (NUXT_PUBLIC_WHATSAPP_NUMBER), with a
 * prefilled message in the visitor's language. `context` (a plan name, a feature) is added to the message, and so is
 * the link the visitor came through ("I found you through reel1"): Trik sees in the chat which reel it was.
 * Until a number is configured, the buttons fall back to How it works, so they never lead nowhere.
 */
export function useStart() {
  const { t } = useI18n()
  const localePath = useLocalePath()
  const config = useRuntimeConfig()
  const source = useSource()

  function startLink(context?: string): { to: string; external: boolean } {
    const from = source.value
    const text = context
      ? (from ? t('whatsapp.messageAboutFrom', { topic: context, source: from }) : t('whatsapp.messageAbout', { topic: context }))
      : (from ? t('whatsapp.messageFrom', { source: from }) : t('whatsapp.message'))
    const link = whatsappLink(config.public.whatsappNumber, text)

    return link ? { to: link, external: true } : { to: localePath('/how-it-works'), external: false }
  }

  return { startLink }
}
