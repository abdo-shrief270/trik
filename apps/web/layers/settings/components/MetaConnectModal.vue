<script setup lang="ts">
import { metaErrorKey, metaLoginUrl, rememberMeta, takeMeta, type ChannelAccount, type MetaPage } from '../utils/social'
import { loadFacebookSdk } from '../utils/facebookSdk'

/**
 * S11, connecting a Facebook Page: Facebook's own login (its page, or its window where the app has no return
 * address), then the Page and which of its channels. Trik never sees the Facebook password; the login code goes to
 * the API with the one-time state and is dropped from the address at once.
 */
const props = defineProps<{ instagram: boolean; messenger: boolean }>()
const emit = defineEmits<{ connected: [ChannelAccount[]] }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { busy, run, message } = useSettingsAction()
const open = ref(false)
const problem = ref('')
const current = ref<{ id: string; state: string } | null>(null)
const pages = ref<MetaPage[] | null>(null)
const pageId = ref('')
const channels = reactive({ messenger: true, instagram: true })
const page = computed(() => pages.value?.find((p) => p.id === pageId.value) ?? null)
const picked = computed(() => [...(props.messenger && channels.messenger ? ['messenger' as const] : []), ...(props.instagram && channels.instagram && page.value?.instagram ? ['instagram' as const] : [])])
const store = () => (import.meta.client ? window.sessionStorage : null)
const refused = (e: unknown) => { const k = metaErrorKey(e instanceof ApiError ? e.code : undefined); problem.value = k ? t(k) : message(e); return true as const }

async function start() {
  problem.value = ''
  pages.value = null
  open.value = true
  await run('start', async () => {
    const { data } = await call(useApi().POST('/channels/meta/connect', { params: inWorkspace() }))
    if (!data.id || !data.state) throw new Error('no session')
    current.value = { id: data.id, state: data.state }
    const url = metaLoginUrl(data.launch)
    if (url) {
      rememberMeta(store(), session.workspaceId ?? '', current.value)
      window.location.assign(url)
      return
    }
    if (!data.launch?.app_id) { problem.value = t('settingsUi.social.errors.not-ready'); return }
    let code: string | null = null
    try {
      const sdk = await loadFacebookSdk()
      sdk.init({ appId: data.launch.app_id, version: 'v24.0', autoLogAppEvents: false, xfbml: false })
      code = await new Promise((resolve) => sdk.login((r) => resolve(r.authResponse?.code ?? null), { config_id: String(data.launch?.config_id ?? ''), response_type: 'code', override_default_response_type: true, extras: {} }))
    } catch {
      problem.value = t('settingsUi.social.errors.blocked')
      return
    }
    if (code) await authorize(code)
    else problem.value = t('settingsUi.social.errors.cancelled')
  }, undefined, refused)
}
async function authorize(code: string) {
  const c = current.value
  if (!c) return
  const res = await call(useApi().POST('/channels/meta/connect/{session}/authorize', { params: { ...inWorkspace(), path: { session: c.id } }, body: { state: c.state, code } }))
  pages.value = res.data?.pages ?? []
  pageId.value = pages.value[0]?.id ?? ''
}
async function connect() {
  const c = current.value
  if (!c || !page.value?.id || !picked.value.length) return
  problem.value = ''
  await run('connect', async () => {
    const res = await call(useApi().POST('/channels/meta/connect/{session}/accounts', { params: { ...inWorkspace(), path: { session: c.id } }, body: { state: c.state, page_id: page.value!.id!, channels: picked.value } }))
    current.value = null
    open.value = false
    emit('connected', res.data)
  }, t('settingsUi.social.connected'), refused)
}
// back from Facebook: ?code=…&state=… (or error=…), only for the session this tab started
onMounted(() => {
  const q = route.query
  if (typeof q.state !== 'string' || (typeof q.code !== 'string' && typeof q.error !== 'string')) return
  const { code, state } = q
  void router.replace({ query: {} })
  open.value = true
  const mine = takeMeta(store(), session.workspaceId ?? '', state)
  if (!mine) return void (problem.value = t('settingsUi.social.errors.connect-expired'))
  current.value = mine
  if (typeof code !== 'string') return void (problem.value = t('settingsUi.social.errors.cancelled'))
  void run('start', () => authorize(code), undefined, refused)
})
defineExpose({ start })
</script>

<template>
  <UiModal v-model="open" :title="t('settingsUi.social.connect')" :dismissible="!busy">
    <UiAlert v-if="problem" tone="danger" live="assertive" class="mb-4">{{ problem }}</UiAlert>
    <div v-if="busy === 'start'" class="flex items-center gap-2 text-muted"><UiSpinner />{{ t('settingsUi.social.opening') }}</div>
    <UiEmptyState v-else-if="pages && !pages.length" compact :title="t('settingsUi.social.noPages')" :body="t('settingsUi.social.noPagesBody')" />
    <form v-else-if="pages" id="meta-connect" class="flex flex-col gap-4" @submit.prevent="connect">
      <SettingsChoice v-model="pageId" :label="t('settingsUi.social.page')" :options="pages.filter((p) => p.id).map((p) => ({ value: p.id!, label: p.name ?? p.id!, hint: p.instagram?.username ? `@${p.instagram.username}` : t('settingsUi.social.noInstagram') }))" />
      <fieldset class="flex flex-col gap-2.5">
        <legend class="mb-1.5 text-caption font-medium">{{ t('settingsUi.social.channels') }}</legend>
        <UiCheckbox v-if="messenger" v-model="channels.messenger" label="Messenger" />
        <UiCheckbox v-if="instagram" v-model="channels.instagram" label="Instagram" :disabled="!page?.instagram" :description="page && !page.instagram ? t('settingsUi.social.noInstagramHint') : undefined" />
      </fieldset>
    </form>
    <template #footer>
      <UiButton variant="secondary" :disabled="!!busy" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="pages?.length" type="submit" form="meta-connect" :disabled="!picked.length" :loading="busy === 'connect'">{{ t('settingsUi.connect') }}</UiButton>
      <UiButton v-else-if="busy !== 'start'" @click="start">{{ t('settingsUi.tryAgain') }}</UiButton>
    </template>
  </UiModal>
</template>
