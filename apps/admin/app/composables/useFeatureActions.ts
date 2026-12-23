import type { ActionRequest } from '~/components/ActionDialog.vue'
import type { Feature, FeatureChange, FeatureChangeInput } from '~/utils/features'

/**
 * The feature actions that apply at once, each through ActionDialog (a reason, a fresh code): the emergency off and its
 * lift, pause, resume, roll back, picking a customer, moving or cancelling a scheduled change. `onFeature` gets the
 * feature as the API answers it after the change.
 *
 * Every one but the emergency off says which `version` of the feature it was decided on. When someone changed the feature
 * since (409 `feature-changed`), nothing is saved: `onChanged` gets the feature as it is now, the dialog says so, and
 * pressing its button again is a decision on that version.
 */
export function useFeatureActions(onFeature: (f: Feature) => void, onChanged: (f: Feature) => void = onFeature) {
  const { t } = useI18n()
  const api = useAdminApi()
  const toast = useToast()
  const w = useFeatureWords()
  const dialog = ref<ActionRequest | null>(null)
  const path = (feature: string) => ({ path: { feature } })
  const preview = (feature: string, body: FeatureChangeInput, needs: boolean) => adminCall(() => api.POST('/admin/features/{feature}/preview', { params: path(feature), body: { ...body, ...(needs ? { with_needs: true } : {}) } }))

  /** Sends with the version seen here; one that isn't known (a line of the calendar) is read when the dialog opens. */
  function seen(f: Pick<Feature, 'feature' | 'version'>) {
    let version = f.version
    const known = version === undefined
      ? adminCall(() => api.GET('/admin/features/{feature}', { params: path(f.feature) })).then((r) => { version ??= r.data.version }, () => { /* then it isn't checked */ })
      : Promise.resolve()
    return async <T>(send: (expected_version: string | undefined) => Promise<T>): Promise<T> => {
      await known
      try {
        return await send(version)
      } catch (e) {
        const now = e instanceof ApiError ? featureNow(e.problem) : null
        if (now) {
          version = now.version
          onChanged(now)
        }
        throw e
      }
    }
  }

  function done(f: Feature, key: string) {
    onFeature(f)
    toast.success(t(key, { feature: w.name(f.feature) }))
  }

  function emergency(f: Pick<Feature, 'feature' | 'version' | 'on' | 'needed_by' | 'emergency_at'>) {
    const name = w.name(f.feature)
    if (f.emergency_at) {
      const send = seen(f)
      dialog.value = {
        title: t('ff.emergency.liftTitle', { feature: name }), description: t('ff.emergency.liftBody'), submit: t('ff.emergency.lift'),
        run: async ({ reason }) => done((await send((expected_version) => adminCall(() => api.POST('/admin/features/{feature}/emergency-lift', { params: path(f.feature), body: { reason, expected_version } })))).data, 'ff.done.lifted'),
      }
      return
    }
    dialog.value = {
      title: t('ff.emergency.title', { feature: name }), description: t('ff.emergency.body') + (f.needed_by.length ? ` ${t('ff.emergency.also', { list: f.needed_by.map(w.name).join(t('states.listSep')) })}` : ''),
      submit: t('ff.emergency.off'), danger: true,
      impact: f.on === undefined ? undefined : [{ n: w.num(f.on), label: t('ff.emergency.lose') }],
      run: async ({ reason }) => done((await adminCall(() => api.POST('/admin/features/{feature}/emergency-off', { params: path(f.feature), body: { reason } }))).data, 'ff.done.stopped'),
    }
  }

  function pause(f: Feature) {
    const resume = !!f.paused_at
    const send = seen(f)
    dialog.value = {
      title: t(resume ? 'ff.pause.resume' : 'ff.pause.pause'), target: w.name(f.feature), description: t(resume ? 'ff.pause.resumeBody' : 'ff.pause.pauseBody'),
      run: async ({ reason }) => {
        const res = await send((expected_version) => {
          const args = { params: path(f.feature), body: { reason, expected_version } }
          return adminCall(() => (resume ? api.POST('/admin/features/{feature}/resume', args) : api.POST('/admin/features/{feature}/pause', args)))
        })
        done(res.data, resume ? 'ff.done.resumed' : 'ff.done.paused')
      },
    }
  }

  function rollback(f: Feature, target: number) {
    const send = seen(f)
    dialog.value = {
      title: t('ff.rollback.submit'), target: w.name(f.feature), description: t('ff.rollback.body', { from: w.percent(f.percent) }), danger: true,
      fields: { value: { label: t('ff.rollback.percent'), hint: t('ff.rollback.hint'), suffix: '%', inputmode: 'numeric', initial: String(target), valid: (v) => /^\d{1,2}$/.test(v.trim()) && Number(v) < f.percent, invalid: t('ff.rollback.invalid', { p: w.percent(f.percent) }) } },
      preview: ({ value }) => preview(f.feature, { percent: Number(value) }, false),
      run: async ({ reason, value }) => done((await send((expected_version) => adminCall(() => api.POST('/admin/features/{feature}/rollback', { params: path(f.feature), body: { reason, percent: Number(value), expected_version } })))).data, 'ff.done.rolledBack'),
    }
  }

  function pick(f: Feature, workspace: { id: string; name: string }, remove = false) {
    dialog.value = {
      title: t(remove ? 'ff.picks.removeTitle' : 'ff.picks.addTitle', { workspace: workspace.name }),
      description: [t(remove ? 'ff.picks.removeBody' : 'ff.picks.addBody', { feature: w.name(f.feature) }), ...(!remove && picksIgnored(f) ? [t(`ff.picks.no.${picksIgnored(f)}`)] : [])].join(' '),
      submit: t(remove ? 'ff.picks.remove' : 'ff.picks.add'),
      run: async ({ reason }) => {
        const args = { params: { path: { feature: f.feature, workspace: workspace.id } }, body: { reason } }
        const res = await adminCall(() => (remove ? api.DELETE('/admin/features/{feature}/picks/{workspace}', args) : api.PUT('/admin/features/{feature}/picks/{workspace}', args)))
        done(res.data, remove ? 'ff.done.unpicked' : 'ff.done.picked')
      },
    }
  }

  function move(c: FeatureChange & { feature: string }, initial?: string, version?: string) {
    const send = seen({ feature: c.feature, version })
    dialog.value = {
      title: t('rel.moveTitle', { feature: w.name(c.feature), what: w.change(c) }), description: t('rel.moveBody', { when: w.when(c.at) }), submit: t('rel.move'),
      fields: { date: { label: t('rel.newDate'), initial: initial ?? toCairoInput(c.at) } },
      run: async ({ reason, at }) => done((await send((expected_version) => adminCall(() => api.PATCH('/admin/features/{feature}/changes/{change}', { params: { path: { feature: c.feature, change: c.id } }, body: { at: at!, reason, expected_version } })))).data, 'ff.done.moved'),
    }
  }

  function cancel(c: FeatureChange & { feature: string }, version?: string) {
    const send = seen({ feature: c.feature, version })
    dialog.value = {
      title: t('rel.cancelTitle', { feature: w.name(c.feature), what: w.change(c) }), description: t('rel.cancelBody'), submit: t('rel.cancel'), danger: true,
      run: async ({ reason }) => done((await send((expected_version) => adminCall(() => api.DELETE('/admin/features/{feature}/changes/{change}', { params: { path: { feature: c.feature, change: c.id } }, body: { reason, expected_version } })))).data, 'ff.done.cancelled'),
    }
  }

  /**
   * A change of its own, outside the form: "go to 100% now", "turn off on a date", "add a step". Its dialog says how many
   * workspaces it touches before it can be sent, and offers to turn on what it needs in the same change.
   */
  function change(f: Pick<Feature, 'feature' | 'version'>, options: { title: string; description: string; submit?: string; danger?: boolean; date?: string; initial?: string; percent?: { min: number }; body: (input: { at?: string; percent?: number }) => FeatureChangeInput }) {
    const send = seen(f)
    dialog.value = {
      title: options.title, target: w.name(f.feature), description: options.description, submit: options.submit, danger: options.danger,
      fields: {
        ...(options.date ? { date: { label: options.date, initial: options.initial } } : {}),
        ...(options.percent ? { value: { label: t('ff.steps.percent'), suffix: '%', inputmode: 'numeric' as const, valid: (v: string) => /^\d{1,3}$/.test(v.trim()) && Number(v) > options.percent!.min && Number(v) <= 100, invalid: t('ff.steps.percentInvalid', { p: w.percent(options.percent.min) }) } } : {}),
      },
      preview: ({ value, at, with_needs }) => preview(f.feature, options.body({ at, percent: value ? Number(value) : undefined }), with_needs),
      run: async ({ reason, at, value, with_needs }) => done((await send((expected_version) => adminCall(() => api.PATCH('/admin/features/{feature}', { params: path(f.feature), body: { ...options.body({ at, percent: value ? Number(value) : undefined }), ...(with_needs ? { with_needs } : {}), reason, expected_version } })))).data, 'ff.done.saved'),
    }
  }

  return { dialog, explain: w.explain, preview, seen, emergency, pause, rollback, pick, move, cancel, change }
}
