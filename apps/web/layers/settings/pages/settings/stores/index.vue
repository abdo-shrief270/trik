<script setup lang="ts">
import type { SettingsColumn } from '../../../utils/phoneTable'
import type { components } from '~/types/api'
import { CONNECTOR_FEATURE, backfillView, storeBrand, claimProblem, healthKey, linkProblem, returnNotice, type Platform } from '../../../utils/stores'

type Store = components['schemas']['Store']

/**
 * S10, connected stores: connect Shopify, EasyOrders, WooCommerce, Google Sheets or a custom store; follow the import
 * and the store's health; one opens in the end panel with what Trik writes back. Google Sheets' set-up (S32) and a
 * store's API keys and webhooks are pages of their own.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn } = useFeatures()
const connectorOn = (p: Platform) => !CONNECTOR_FEATURE[p] || optIn(CONNECTOR_FEATURE[p]!)
useHead({ title: () => `${t('settingsNav.stores')} · ${t('brand.name')}` })

const canManage = computed(() => can('commerce.stores.manage'))
const unavailable = ref(false)

const { data: stores, status, error, refresh } = useAsyncData(
  () => `stores:${session.workspaceId}`,
  async () => {
    try {
      unavailable.value = false
      return (await call(useApi().GET('/commerce/stores', { params: inWorkspace() }))).data ?? []
    } catch (e) {
      if (e instanceof ApiError && e.problem.status === 404) {
        unavailable.value = true // not rolled out for this workspace yet
        return []
      }
      throw e
    }
  },
  { default: () => [] as Store[], watch: [() => session.workspaceId] },
)

// keep the import progress fresh while one runs
const busy = computed(() => stores.value.some((s) => backfillView(s.backfill).busy))
let timer: ReturnType<typeof setInterval> | undefined
watch(busy, (b) => {
  clearInterval(timer)
  if (b) timer = setInterval(() => refresh(), 8000)
}, { immediate: true })
onBeforeUnmount(() => clearInterval(timer))

// back from Shopify or EasyOrders
const arriving = ref<string | null>(null)
// installed from Shopify (App Store, install link): the install waits in this browser until a member claims it
const claimPending = ref(false)
const claimIssue = ref<{ key: string; retry: boolean } | null>(null)
// asked from inside the Shopify admin: agree here, then type the digits back there
const linking = ref<{ shop: string; link: string; digits: string | null; issue: string | null } | null>(null)
onMounted(() => {
  const notice = returnNotice(route.query)
  if (notice?.kind === 'success') toast.success(t(notice.key))
  if (notice?.kind === 'error') toast.error(t(notice.key))
  if (notice?.kind === 'opened') toast.info(t('stores.opened', { shop: notice.shop }))
  if (notice?.kind === 'connect') {
    arriving.value = notice.shop
    claimPending.value = notice.claim
  }
  if (notice?.kind === 'link') linking.value = { shop: notice.shop, link: notice.link, digits: null, issue: null }
  if (notice?.kind === 'sheet') {
    toast.success(t('stores.connected.sheets'))
    return void navigateTo(sheetPage(notice.store), { replace: true })
  }
  if (notice) router.replace({ query: {} })
})

// connect
const shop = ref('')
const shopError = ref('')
const connecting = ref<Platform | null>(null)
async function connectShopify(domain?: string) {
  shopError.value = ''
  connecting.value = 'shopify'
  try {
    const res = await call(useApi().POST('/commerce/shopify/install', { params: inWorkspace(), body: { shop: domain ?? shop.value } }))
    if (res.data?.authorize_url) window.location.assign(res.data.authorize_url)
  } catch (e) {
    if (e instanceof ApiError && e.problem.status === 422) shopError.value = t('stores.shopInvalid')
    else toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
    connecting.value = null
  }
}
// the claim cookie is HttpOnly on the API's host: useApi() sends it (credentials: include); another browser has nothing to claim
async function claimShopify(domain: string) {
  claimIssue.value = null
  connecting.value = 'shopify'
  try {
    await call(useApi().POST('/commerce/shopify/claim', { params: inWorkspace(), body: { shop: domain } }))
    arriving.value = null
    toast.success(t('stores.connected.shopify'))
    await refresh()
  } catch (e) {
    if (!(e instanceof ApiError)) toast.error(t('errors.generic'))
    else if (e.code === 'install-not-found' || e.code === 'shop-mismatch' || e.code === 'store-connected-elsewhere' || e.code === 'forbidden') claimIssue.value = claimProblem(e.code)
    else toast.error(t(problemMessageKey(e.problem)))
  } finally {
    // single use either way: what's left is a fresh connect from this workspace
    claimPending.value = false
    connecting.value = null
  }
}
async function agreeToLink() {
  if (!linking.value) return
  connecting.value = 'shopify'
  linking.value.issue = null
  try {
    const res = await call(useApi().POST('/commerce/shopify/link', { params: inWorkspace(), body: { shop: linking.value.shop, link: linking.value.link } }))
    linking.value.digits = res.data?.digits ?? null
  } catch (e) {
    if (e instanceof ApiError && e.problem.status !== 429) linking.value.issue = linkProblem(e.code)
    else toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  } finally {
    connecting.value = null
  }
}
async function linkTyped() {
  linking.value = null
  await refresh() // the store is here once Shopify had the digits
}
const connectArriving = (domain: string) => (claimPending.value ? claimShopify(domain) : connectShopify(domain))
function dismissArriving() {
  arriving.value = null
  claimIssue.value = null
}

async function connectEasyOrders() {
  connecting.value = 'easyorders'
  try {
    const res = await call(useApi().POST('/commerce/easyorders/install', { params: inWorkspace() }))
    if (res.data?.install_url) window.location.assign(res.data.install_url)
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
    connecting.value = null
  }
}

// WooCommerce (#118): the site and REST API keys, or WooCommerce's approval page
const woo = reactive({ url: '', key: '', secret: '', errors: {} as Record<string, string> })
const wooWithKeys = ref(false)
function wooProblem(e: unknown) {
  if (e instanceof ApiError && e.code === 'unsafe-url') woo.errors = { url: t(`stores.woo.unsafe.${(e.problem as { reason?: string }).reason ?? 'invalid'}`, t('stores.woo.unsafe.invalid')) }
  else if (e instanceof ApiError && e.problem.status === 422) woo.errors = { key: t('stores.woo.keysInvalid') }
  else toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
}
async function connectWoo() {
  woo.errors = {}
  if (!woo.url.trim()) {
    woo.errors = { url: t('stores.woo.urlRequired') }
    return
  }
  connecting.value = 'woocommerce'
  try {
    if (wooWithKeys.value) {
      await call(useApi().POST('/commerce/woocommerce/connect', { params: inWorkspace(), body: { url: woo.url.trim(), consumer_key: woo.key.trim(), consumer_secret: woo.secret.trim() } }))
      Object.assign(woo, { url: '', key: '', secret: '' })
      toast.success(t('stores.connected.woocommerce'))
      await refresh()
    } else {
      const res = await call(useApi().POST('/commerce/woocommerce/authorize', { params: inWorkspace(), body: { url: woo.url.trim() } }))
      if (res.data?.authorize_url) return window.location.assign(res.data.authorize_url)
    }
  } catch (e) {
    wooProblem(e)
  }
  connecting.value = null
}

// Google Sheets (#120): Google's consent page, then the spreadsheet set-up
async function connectSheets() {
  connecting.value = 'sheets'
  try {
    const res = await call(useApi().POST('/commerce/sheets/connect', { params: inWorkspace() }))
    if (res.data?.authorize_url) return window.location.assign(res.data.authorize_url)
  } catch (e) {
    toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
  }
  connecting.value = null
}
const sheetPage = (id: string) => `/settings/stores/${id}/sheet`
const replaceStore = (store: Store) => (stores.value = stores.value.map((s) => (s.id === store.id ? store : s)))

// a custom store (#121)
const customName = ref('')
async function createCustom() {
  if (!customName.value.trim()) return
  connecting.value = 'custom'
  try {
    const res = await call(useApi().POST('/commerce/custom/stores', { params: inWorkspace(), body: { name: customName.value.trim() } }))
    customName.value = ''
    await refresh()
    // its API key is the next thing it needs
    if (res.data) await navigateTo(`/settings/stores/${res.data.id}/developer`)
  } catch (e) {
    toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
  }
  connecting.value = null
}

// a store
const saving = ref<string | null>(null)
async function setSetting(store: Store, key: string, value: boolean) {
  saving.value = `${store.id}:${key}`
  try {
    const res = await call(useApi().PATCH('/commerce/stores/{store}', { params: { ...inWorkspace(), path: { store: store.id } }, body: { settings: { [key]: value } } }))
    if (res.data) replaceStore(res.data)
    toast.success(t('stores.saved'))
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  } finally {
    saving.value = null
  }
}
async function backfill(store: Store) {
  try {
    await call(useApi().POST('/commerce/stores/{store}/backfill', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() }, path: { store: store.id } } }))
    toast.success(t(store.platform === 'sheets' ? 'stores.syncStarted' : 'stores.backfillStarted'))
    await refresh()
  } catch (e) {
    toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
  }
}
// one store in the end panel
const openId = ref<string | null>(null)
const opened = computed(() => stores.value.find((s) => s.id === openId.value) ?? null)
const panel = ref(false)
function openStore(id: string | null) {
  openId.value = id
  panel.value = id !== null
}
const disconnecting = ref<Store | null>(null)
const confirmOpen = computed({ get: () => !!disconnecting.value, set: (v) => !v && (disconnecting.value = null) })
async function disconnect() {
  const store = disconnecting.value
  if (!store) return
  disconnecting.value = null
  try {
    await call(useApi().DELETE('/commerce/stores/{store}', { params: { ...inWorkspace(), path: { store: store.id } } }))
    toast.success(t('stores.disconnected', { name: nameOf(store) }))
    await refresh()
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  }
}

const when = useWhen()
const brandOf = (s: Store) => storeBrand(s.platform) ?? t('stores.custom.platform')
// Shopify stores have a name and a domain; an EasyOrders store may only have an id
const nameOf = (s: Store) => s.name || (s.platform === 'shopify' ? s.shop_domain : t('stores.unnamed', { platform: brandOf(s) }))
const detailOf = (s: Store) => (s.platform === 'shopify' || s.platform === 'woocommerce' || (!s.name && s.platform === 'easyorders') ? s.shop_domain : s.platform === 'sheets' ? s.account ?? '' : '')
const num = (n: number) => formatNumber(n, locale.value)
const counts = (s: Store) => [s.counts.products ? t('settingsUi.stores.products', { n: num(s.counts.products) }, s.counts.products) : '', s.counts.customers ? t('settingsUi.stores.customers', { n: num(s.counts.customers) }, s.counts.customers) : ''].filter(Boolean).join(' · ')
const broken = computed(() => stores.value.filter((s) => s.status === 'active' && healthKey(s.health)))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'store', label: t('settingsUi.stores.store'), primary: true },
  { id: 'status', phone: 'end', label: t('settingsUi.status') },
  { id: 'import', label: t('stores.import'), class: 'unstacked:max-w-32', phoneEmpty: (s) => ['sheets', 'custom'].includes((s as Store).platform) },
  { id: 'heard', phoneLabel: true, label: t('settingsUi.stores.heard'), class: 'whitespace-nowrap' },
  { id: 'counts', label: t('stores.counts.title'), phoneEmpty: (s) => !counts(s as Store) },
])
/** Connect again where there is a way to: Shopify's own page, WooCommerce's approval, Google's. */
function reconnect(s: Store) {
  if (s.platform === 'shopify') void connectShopify(s.shop_domain)
  else if (s.platform === 'easyorders') void connectEasyOrders()
  else if (s.platform === 'sheets') void connectSheets()
  else if (s.platform === 'woocommerce') { wooWithKeys.value = false; woo.url = s.url ?? `https://${s.shop_domain}`; void connectWoo() }
}
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('settingsUi.stores.sub')" wide panel feature="commerce" permission="commerce.stores.view" :aside-label="t('settingsUi.stores.store')">
    <UiProblemState v-if="unavailable" kind="hidden" :title="t('stores.unavailable.title')" :body="t('stores.unavailable.body')" />
    <template v-else>
      <!-- asked from inside the Shopify admin: agree, then the digits to type back there -->
      <section v-if="linking && canManage" class="rounded-card border border-indigo bg-surface-selected p-4" aria-live="polite" data-testid="shopify-link">
        <template v-if="linking.digits">
          <h2 class="text-title font-semibold">{{ t('stores.link.digits') }}</h2>
          <p class="mt-1 text-caption text-muted">{{ t('stores.link.digitsBody', { shop: linking.shop, workspace: session.workspace?.name ?? '' }) }}</p>
          <p class="mt-3 text-display font-semibold tracking-widest tabular-nums" data-testid="link-digits"><bdi dir="ltr">{{ linking.digits }}</bdi></p>
        </template>
        <template v-else>
          <h2 class="text-title font-semibold">{{ t('stores.arriving.title', { shop: linking.shop }) }}</h2>
          <p class="mt-1 text-caption text-muted">{{ t('stores.link.body', { workspace: session.workspace?.name ?? '' }) }}</p>
        </template>
        <p v-if="linking.issue" class="mt-3 rounded-control bg-warning-bg px-3 py-2 text-caption text-warning" role="alert">{{ t(linking.issue) }}</p>
        <p v-else class="mt-3 rounded-control bg-warning-bg px-3 py-2 text-caption text-warning">{{ t('stores.link.warning') }}</p>
        <div class="mt-3 flex gap-2">
          <UiButton v-if="linking.digits" size="sm" @click="linkTyped">{{ t('stores.link.done') }}</UiButton>
          <template v-else>
            <UiButton v-if="!linking.issue" size="sm" :loading="connecting === 'shopify'" @click="agreeToLink">{{ t('stores.arriving.connect') }}</UiButton>
            <UiButton size="sm" variant="secondary" @click="linking = null">{{ t(linking.issue ? 'stores.claim.close' : 'stores.arriving.notNow') }}</UiButton>
          </template>
        </div>
      </section>

      <!-- arrived from Shopify's install link -->
      <section v-if="arriving && canManage" class="rounded-card border border-indigo bg-surface-selected p-4" aria-live="polite">
        <h2 class="text-title font-semibold">{{ t('stores.arriving.title', { shop: arriving }) }}</h2>
        <p class="mt-1 text-caption text-muted">{{ t('stores.arriving.body', { workspace: session.workspace?.name ?? '' }) }}</p>
        <p v-if="claimIssue" class="mt-3 rounded-control bg-warning-bg px-3 py-2 text-caption text-warning" role="alert" data-testid="claim-issue">{{ t(claimIssue.key) }}</p>
        <div class="mt-3 flex gap-2">
          <UiButton v-if="!claimIssue || claimIssue.retry" size="sm" :loading="connecting === 'shopify'" @click="connectArriving(arriving)">{{ t(claimIssue ? 'stores.claim.again' : 'stores.arriving.connect') }}</UiButton>
          <UiButton size="sm" variant="secondary" @click="dismissArriving">{{ t(claimIssue && !claimIssue.retry ? 'stores.claim.close' : 'stores.arriving.notNow') }}</UiButton>
        </div>
      </section>

      <UiAlert v-for="s in broken" :key="`bad-${s.id}`" tone="danger" :title="t('settingsUi.stores.stopped', { name: nameOf(s) })">
        {{ t(healthKey(s.health)!) }} <template v-if="s.health.last_error_at">{{ when(s.health.last_error_at) }}</template>
        <template #action><UiButton size="sm" variant="secondary" @click="openStore(s.id)">{{ t('settingsUi.stores.look') }}</UiButton></template>
      </UiAlert>

      <SettingsCard :title="t('settingsUi.stores.yours')" :description="t('settingsUi.stores.yoursSub')">
        <SettingsTable :caption="t('settingsUi.stores.yours')" :columns="columns" :rows="stores" :stack-below="700" clickable :current="openId" :loading="status === 'pending' && !stores.length" :skeleton-rows="2" :error="!!error" @row-click="openStore($event.id)">
          <template #cell-store="{ row }">
            <span class="flex min-w-0 items-center gap-2.5">
              <StoreMark :platform="row.platform" />
              <span class="min-w-0">
                <button type="button" class="relative block max-w-full truncate text-start font-medium hit-44 hover:text-indigo" data-store @click="openStore(row.id)"><bdi>{{ nameOf(row) }}</bdi></button>
                <span class="block text-caption font-normal break-words text-muted md:truncate">{{ brandOf(row) }}<template v-if="detailOf(row)"> · <bdi dir="ltr">{{ detailOf(row) }}</bdi></template></span>
              </span>
            </span>
          </template>
          <template #cell-status="{ row }">
            <UiChip v-if="row.status === 'active' && healthKey(row.health)" tone="bad">{{ t('settingsUi.stores.problem') }}</UiChip>
            <UiChip v-else-if="row.platform === 'sheets' && row.status === 'active' && !row.sheet" tone="warn">{{ t('settingsUi.stores.unfinished') }}</UiChip>
            <UiChip v-else :tone="row.status === 'active' ? 'ok' : row.status === 'uninstalled' ? 'warn' : 'mute'">{{ t(`stores.status.${row.status}`) }}</UiChip>
          </template>
          <template #cell-import="{ row }">
            <span v-if="row.platform === 'sheets' || row.platform === 'custom'" class="text-muted">{{ t('settingsUi.stores.notNeeded') }}</span>
            <span v-else class="inline-flex items-center gap-1.5" :class="backfillView(row.backfill).tone === 'danger' ? 'text-danger' : ''"><UiSpinner v-if="backfillView(row.backfill).busy" :size="14" />{{ row.backfill.status === 'done' ? t('settingsUi.stores.orders', { n: num(row.backfill.imported) }, row.backfill.imported) : t(`stores.backfill.${backfillView(row.backfill).key}`, { ...backfillView(row.backfill).params, since: formatDate(row.backfill.since, locale) }) }}</span>
          </template>
          <template #cell-heard="{ row }">{{ (row.platform === 'sheets' ? row.health.last_sync_at : row.last_webhook_at) ? relativeTime((row.platform === 'sheets' ? row.health.last_sync_at : row.last_webhook_at)!, locale) : t('stores.notYet') }}</template>
          <template #cell-counts="{ row }">{{ counts(row) || '—' }}</template>
          <template #empty><UiEmptyState compact icon="store" :title="t('stores.empty.title')" :body="t('stores.empty.body')" /></template>
          <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
        </SettingsTable>
      </SettingsCard>

      <SettingsCard v-if="canManage" :title="t('settingsUi.stores.another')" :description="t('settingsUi.stores.anotherSub')">
        <form class="flex flex-wrap items-start gap-x-4 gap-y-2.5 px-4 py-3" novalidate @submit.prevent="connectShopify()">
          <StoreConnectText platform="shopify" name="Shopify" :hint="t('stores.shopifyHint')" />
          <div class="flex w-full items-start gap-2 md:w-88">
            <UiInput v-model="shop" class="min-w-0 flex-1" dir="ltr" :label="t('stores.shopLabel')" hide-label placeholder="yourshop.myshopify.com" :error="shopError || undefined" autocomplete="off" />
            <UiButton type="submit" variant="secondary" :aria-label="t('stores.connectShopify')" :loading="connecting === 'shopify'" :disabled="!shop.trim()">{{ t('settingsUi.connect') }}</UiButton>
          </div>
        </form>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2.5 px-4 py-3">
          <StoreConnectText platform="easyorders" name="EasyOrders" :hint="t('stores.easyordersHint')" />
          <UiButton class="max-md:w-full" variant="secondary" :loading="connecting === 'easyorders'" @click="connectEasyOrders">{{ t('stores.connectEasyOrders') }}</UiButton>
        </div>
        <form v-if="connectorOn('woocommerce')" class="flex flex-wrap items-start gap-x-4 gap-y-2.5 px-4 py-3" novalidate @submit.prevent="connectWoo">
          <StoreConnectText platform="woocommerce" name="WooCommerce" :hint="t('stores.woo.hint')"><button type="button" class="relative text-indigo hit-44 hover:underline" :aria-expanded="wooWithKeys" @click="wooWithKeys = !wooWithKeys">{{ t('stores.woo.withKeys') }}</button></StoreConnectText>
          <div class="flex w-full flex-col gap-2 md:w-88">
            <div class="flex items-start gap-2">
              <UiInput v-model="woo.url" class="min-w-0 flex-1" dir="ltr" type="url" :label="t('stores.woo.url')" hide-label placeholder="https://yourshop.com" :error="woo.errors.url" autocomplete="off" />
              <UiButton type="submit" variant="secondary" :aria-label="t('stores.woo.connect')" :loading="connecting === 'woocommerce'">{{ t('settingsUi.connect') }}</UiButton>
            </div>
            <template v-if="wooWithKeys">
              <UiInput v-model="woo.key" dir="ltr" :label="t('stores.woo.key')" :error="woo.errors.key" autocomplete="off" placeholder="ck_…" />
              <UiInput v-model="woo.secret" dir="ltr" type="password" :label="t('stores.woo.secret')" autocomplete="off" placeholder="cs_…" />
            </template>
          </div>
          <p class="w-full text-caption text-muted md:ps-9">
            <a href="/downloads/trik-woocommerce.zip" download class="relative font-medium text-indigo hit-44 hover:underline" data-testid="plugin-download">{{ t('stores.woo.plugin') }}</a> · {{ t('stores.woo.pluginHint') }}
          </p>
        </form>
        <div v-if="connectorOn('sheets')" class="flex flex-wrap items-center gap-x-4 gap-y-2.5 px-4 py-3">
          <StoreConnectText platform="sheets" name="Google Sheets" :hint="t('stores.sheetsHint')" />
          <UiButton class="max-md:w-full" variant="secondary" :loading="connecting === 'sheets'" @click="connectSheets">{{ t('stores.connectSheets') }}</UiButton>
        </div>
        <form v-if="connectorOn('custom')" class="flex flex-wrap items-start gap-x-4 gap-y-2.5 px-4 py-3" novalidate @submit.prevent="createCustom">
          <StoreConnectText platform="custom" :name="t('stores.custom.title')" :hint="t('stores.custom.hint')"><a :href="helpUrl('custom-store-api', locale)" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('stores.custom.guide') }}</a></StoreConnectText>
          <div class="flex w-full items-start gap-2 md:w-88">
            <UiInput v-model="customName" class="min-w-0 flex-1" :label="t('stores.custom.name')" hide-label :placeholder="t('stores.custom.name')" maxlength="80" autocomplete="off" />
            <UiButton type="submit" variant="secondary" :loading="connecting === 'custom'" :disabled="!customName.trim()">{{ t('stores.custom.create') }}</UiButton>
          </div>
        </form>
      </SettingsCard>
      <p v-else class="text-caption text-muted">{{ t('stores.readOnly') }}</p>
    </template>

    <UiModal v-model="confirmOpen" size="sm" :title="t('stores.disconnectTitle', { name: disconnecting ? nameOf(disconnecting) : '' })">
      <p class="text-muted">{{ t('stores.disconnectBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="disconnecting = null">{{ t('stores.keep') }}</UiButton>
        <UiButton variant="danger" @click="disconnect">{{ t('stores.disconnect') }}</UiButton>
      </template>
    </UiModal>

    <template v-if="opened" #aside>
      <StorePanel
        :key="opened.id" :store="opened" :name="nameOf(opened)" :brand="brandOf(opened)" :detail="detailOf(opened)" :can-manage="canManage" :saving="saving" :connecting="connecting !== null" :developer="(opened.platform === 'custom' || opened.platform === 'woocommerce') && connectorOn(opened.platform as Platform)"
        @close="openStore(null)" @set="(key, value) => setSetting(opened!, key, value)" @backfill="backfill(opened)" @reconnect="reconnect(opened)" @disconnect="disconnecting = opened"
      />
    </template>
  </SettingsFrame>
</template>
