import { plainName } from '../utils/bidi'
import { attachErrorKey, type MediaFile } from '../utils/attachments'

/**
 * One file waiting in the reply box (feature `media`): uploaded as soon as it is picked, so sending is instant. The
 * API scans it on its queue and holds the message until the scan is clean, so nobody waits for the scan here.
 */
export function useAttachment() {
  const { t } = useI18n()
  const name = ref('')
  const file = ref<MediaFile | null>(null)
  const uploading = ref(false)
  const error = ref('')
  let run = 0

  async function pick(picked: File) {
    const mine = ++run
    name.value = plainName(picked.name)
    file.value = null
    error.value = ''
    uploading.value = true
    try {
      const res = await call(useApi().POST('/media', {
        params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() } },
        body: { file: picked } as never,
        bodySerializer: () => {
          const form = new FormData()
          form.append('file', picked)
          return form
        },
      }))
      if (mine === run) file.value = res.data ?? null
    } catch (e) {
      if (mine !== run) return
      const known = e instanceof ApiError ? attachErrorKey(e.code) : null
      error.value = t(known ?? (e instanceof ApiError && e.status !== 413 ? problemMessageKey(e.problem) : 'inbox.attach.errors.media-too-large'))
    } finally {
      if (mine === run) uploading.value = false
    }
  }
  function clear() {
    run++
    name.value = ''
    file.value = null
    error.value = ''
    uploading.value = false
  }
  /** A file whose message was refused (a teammate answered first): back in the box, already uploaded. */
  function restore(f: MediaFile) {
    clear()
    name.value = plainName(f.filename) || t(`inbox.kind.${f.kind}`)
    file.value = f
  }
  return { restore, name, file, uploading, error, active: computed(() => !!name.value), pick, clear }
}
