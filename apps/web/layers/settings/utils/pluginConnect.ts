/**
 * What the WordPress plugin asks for when it sends the seller to `/connect/woocommerce`. Only the shape is checked here, so a
 * broken link says so before anybody approves; the API checks everything again and decides where the browser may go.
 */
export interface PluginRequest { site: string; host: string; return_url: string; state: string; challenge: string }

export function pluginRequest(query: Record<string, unknown>): PluginRequest | null {
  const str = (k: string) => (typeof query[k] === 'string' ? (query[k] as string) : '')
  const [site, back, state, challenge] = [str('site'), str('return'), str('state'), str('challenge')]
  if (!/^[\w-]{32,128}$/.test(state) || !/^[\w-]{43}$/.test(challenge) || site.length > 255 || back.length > 500) return null
  try {
    const [from, to] = [new URL(site), new URL(back)]
    if (from.protocol !== 'https:' || to.protocol !== 'https:' || from.host !== to.host || from.username || to.username) return null
    return { site, host: from.host + from.pathname.replace(/\/+$/, ''), return_url: back, state, challenge }
  } catch {
    return null
  }
}

/** The one place the browser goes after approving: the plugin's own page on the site shown to the seller, with the code. */
export function pluginReturn(redirect: string | undefined, request: PluginRequest): string | null {
  return redirect?.startsWith(`${request.return_url}&trik_code=`) ? redirect : null
}
