import { campaignError, type Campaign } from '../utils/campaigns'

/**
 * Cancelling a campaign, or only the parts not sent yet: always asks first, says what already went out, and answers with
 * the campaign as it is now. `stale` is called when it changed in the meantime (409 campaign-state): load it again.
 */
export function useCampaignCancel(done: (c: Campaign) => void, stale: () => void) {
  const { t, locale } = useI18n()
  const toast = useToast()
  const confirm = useConfirm()
  const busy = ref<'all' | 'rest' | null>(null)
  const num = (n: number) => formatNumber(n, locale.value)

  async function run(kind: 'all' | 'rest', ask: () => Promise<boolean>, send: () => Promise<{ data: Campaign }>, ok: string) {
    if (busy.value) return
    busy.value = kind // before the confirmation, so a double click cannot queue two
    try {
      if (!(await ask())) return
      done((await send()).data)
      toast.success(ok)
    } catch (e) {
      const err = e instanceof ApiError ? campaignError(e.problem) : null
      toast.error(err ? t(err.key, err.params ?? {}) : t('errors.generic'))
      if (err?.effect === 'campaign') stale()
    } finally {
      busy.value = null
    }
  }
  const at = (c: Campaign) => ({ params: { ...inWorkspace(), path: { campaign: c.id } } })

  const cancel = (c: Campaign) => run('all', () => confirm({
    title: t('campaigns.cancel.title'),
    body: t(`campaigns.cancel.body.${c.status === 'sending' ? 'sending' : c.status === 'scheduled' ? 'scheduled' : 'draft'}`, { n: num(c.stats?.queued ?? 0) }, c.stats?.queued ?? 0),
    confirmLabel: t('campaigns.cancel.action'), cancelLabel: t('campaigns.cancel.keep'), tone: 'danger',
  }), () => call(useApi().POST('/campaigns/{campaign}/cancel', at(c))), t('campaigns.toast.cancelled'))

  const cancelRest = (c: Campaign) => run('rest', () => confirm({
    title: t('campaigns.parts.cancelTitle'),
    body: t('campaigns.parts.cancelBody', { n: num(c.parts?.remaining_recipients ?? 0) }, c.parts?.remaining_recipients ?? 0),
    confirmLabel: t('campaigns.parts.cancelAction'), cancelLabel: t('campaigns.parts.keep'), tone: 'danger',
  }), () => call(useApi().POST('/campaigns/{campaign}/cancel-remaining', at(c))), t('campaigns.parts.toastCancelled'))

  return { busy, cancel, cancelRest }
}
