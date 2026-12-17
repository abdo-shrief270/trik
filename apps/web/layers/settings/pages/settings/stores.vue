<script setup lang="ts">
import type { components } from '~/types/api'
import { CONNECTOR_FEATURE, STORE_SETTINGS, backfillView, claimProblem, healthKey, platformName, returnNotice, type Platform } from '../../utils/stores'

type Store = components['schemas']['Store']

// Connected stores: connect Shopify, EasyOrders, WooCommerce, Google Sheets or a custom store; follow the import and the
// store's health; choose what Trik writes back; API keys and webhooks for developers.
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

const { data: stores, status, refresh } = useAsyncData(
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
onMounted(() => {
  const notice = returnNotice(route.query)
  if (notice?.kind === 'success') toast.success(t(notice.key))
  if (notice?.kind === 'error') toast.error(t(notice.key))
  if (notice?.kind === 'connect') {
    arriving.value = notice.shop
    claimPending.value = notice.claim
  }
  if (notice?.kind === 'sheet') {
    toast.success(t('stores.connected.sheets'))
    void refresh().then(() => openSheet(stores.value.find((s) => s.id === notice.store) ?? null))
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
const sheetStore = ref<Store | null>(null)
const sheetOpen = ref(false)
function openSheet(s: Store | null) {
  sheetStore.value = s
  sheetOpen.value = !!s
}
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
    if (res.data) developer.value = res.data.id
  } catch (e) {
    toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
  }
  connecting.value = null
}
// which store's developer tools are open
const developer = ref<string | null>(null)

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

const statusTone = (s: string) => (s === 'active' ? 'success' : s === 'uninstalled' ? 'warning' : 'neutral')
const when = (iso?: string | null) => formatDateTime(iso, locale.value)
const day = (iso?: string | null) => formatDate(iso, locale.value)
const settingsOf = (s: Store) => STORE_SETTINGS[s.platform as Platform] ?? []
// Shopify stores have a name and a domain; an EasyOrders store may only have an id
const brandOf = (s: Store) => (s.platform === 'custom' ? t('stores.custom.platform') : platformName(s.platform))
const nameOf = (s: Store) => s.name || (s.platform === 'shopify' ? s.shop_domain : t('stores.unnamed', { platform: brandOf(s) }))
const domainShown = (s: Store) => s.platform === 'shopify' || s.platform === 'woocommerce' || (!s.name && s.platform === 'easyorders')
const canBackfill = (s: Store) => s.capabilities.includes('backfill') || (s.platform === 'sheets' && !!s.sheet)
const hasCounts = (s: Store) => s.counts.products + s.counts.customers + s.counts.open_carts > 0
const num = (n: number) => formatNumber(n, locale.value)
const settingValue = (s: Store, key: string) => (s.settings as Record<string, boolean | undefined>)[key] ?? false
</script>

<template>
  <SettingsFrame>
    <UiEmptyState v-if="unavailable" icon="store" :title="t('stores.unavailable.title')" :body="t('stores.unavailable.body')" />

    <template v-else>
      <!-- arrived from Shopify's install link -->
      <section v-if="arriving && canManage" class="mb-6 rounded-2xl border-2 border-indigo/30 bg-indigo/5 p-6" aria-live="polite">
        <h2 class="text-lg font-bold">{{ t('stores.arriving.title', { shop: arriving }) }}</h2>
        <p class="mt-1 text-[15px] text-muted">{{ t('stores.arriving.body', { workspace: session.workspace?.name ?? '' }) }}</p>
        <p v-if="claimIssue" class="mt-3 rounded-lg bg-warning-bg px-3 py-2 text-sm text-warning" role="alert" data-testid="claim-issue">{{ t(claimIssue.key) }}</p>
        <div class="mt-4 flex gap-2">
          <UiButton v-if="!claimIssue || claimIssue.retry" :loading="connecting === 'shopify'" @click="connectArriving(arriving)">{{ t(claimIssue ? 'stores.claim.again' : 'stores.arriving.connect') }}</UiButton>
          <UiButton variant="ghost" @click="dismissArriving">{{ t(claimIssue && !claimIssue.retry ? 'stores.claim.close' : 'stores.arriving.notNow') }}</UiButton>
        </div>
      </section>

      <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 class="text-2xl font-bold">{{ t('stores.title') }}</h2>
          <p class="mt-1 text-[15px] text-muted">{{ t('stores.sub') }}</p>
        </div>
      </header>

      <UiSkeleton v-if="status === 'pending' && !stores.length" class="mt-6 h-40 w-full" />

      <ul v-else-if="stores.length" class="mt-6 space-y-4">
        <li v-for="s in stores" :key="s.id" class="rounded-2xl border border-line bg-white p-6">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-muted">{{ brandOf(s) }}</p>
              <h3 class="truncate text-lg font-bold"><bdi>{{ nameOf(s) }}</bdi></h3>
              <p v-if="domainShown(s)" class="truncate text-sm text-muted" dir="ltr">{{ s.shop_domain }}</p>
              <p v-if="s.platform === 'sheets' && s.account" class="truncate text-sm text-muted">{{ t('stores.sheet.account') }} <bdi dir="ltr">{{ s.account }}</bdi></p>
              <a v-if="s.platform === 'sheets' && s.url" :href="s.url" target="_blank" rel="noopener noreferrer" class="text-sm font-semibold text-indigo underline-offset-2 hover:underline">{{ s.sheet?.title || t('stores.sheet.open') }}</a>
            </div>
            <UiBadge :tone="statusTone(s.status)">{{ t(`stores.status.${s.status}`) }}</UiBadge>
          </div>

          <p v-if="s.status === 'uninstalled'" class="mt-3 rounded-lg bg-warning-bg px-3 py-2 text-sm text-warning">{{ t('stores.uninstalledHint') }}</p>
          <div v-else-if="s.status === 'active' && healthKey(s.health)" class="mt-3 rounded-lg bg-danger-bg px-3 py-2 text-sm text-danger" role="status">
            <p class="font-semibold">{{ t(healthKey(s.health)!) }}</p>
            <p v-if="s.health.last_error === 'sheet-invalid-status' && s.health.last_error_detail" class="mt-0.5" dir="auto">{{ t('stores.health.rows', { rows: s.health.last_error_detail }) }}</p>
            <p v-if="s.health.last_error_at" class="mt-0.5 opacity-80">{{ when(s.health.last_error_at) }}</p>
          </div>
          <p v-if="s.platform === 'sheets' && s.status === 'active' && !s.sheet" class="mt-3 rounded-lg bg-info-bg px-3 py-2 text-sm text-info">{{ t('stores.sheet.notSetUp') }}</p>

          <dl class="mt-4 grid gap-3 text-[15px] sm:grid-cols-2">
            <div v-if="s.platform !== 'sheets' && s.platform !== 'custom'">
              <dt class="text-sm text-muted">{{ t('stores.import') }}</dt>
              <dd class="mt-0.5 flex items-center gap-2">
                <UiSpinner v-if="backfillView(s.backfill).busy" :size="14" />
                <span :class="{ 'text-danger': backfillView(s.backfill).tone === 'danger' }">
                  {{ t(`stores.backfill.${backfillView(s.backfill).key}`, { ...backfillView(s.backfill).params, since: day(s.backfill.since) }) }}
                </span>
              </dd>
              <dd v-if="s.backfill.status === 'failed' && s.backfill.error" class="mt-0.5 text-sm text-muted">{{ s.backfill.error }}</dd>
            </div>
            <div v-if="s.platform !== 'sheets'">
              <dt class="text-sm text-muted">{{ t('stores.lastHeard') }}</dt>
              <dd class="mt-0.5">{{ s.last_webhook_at ? when(s.last_webhook_at) : t('stores.notYet') }}</dd>
            </div>
            <div v-if="s.platform === 'sheets' || s.health.last_sync_at">
              <dt class="text-sm text-muted">{{ t('stores.lastSync') }}</dt>
              <dd class="mt-0.5 flex items-center gap-2">
                <UiSpinner v-if="s.platform === 'sheets' && backfillView(s.backfill).busy" :size="14" />
                {{ s.health.last_sync_at ? when(s.health.last_sync_at) : t('stores.notYet') }}
              </dd>
            </div>
            <div v-if="hasCounts(s)">
              <dt class="text-sm text-muted">{{ t('stores.counts.title') }}</dt>
              <dd class="mt-0.5">{{ t('stores.counts.line', { products: num(s.counts.products), customers: num(s.counts.customers), carts: num(s.counts.open_carts) }) }}</dd>
            </div>
          </dl>

          <fieldset v-if="s.status === 'active'" class="mt-5 border-t border-line pt-4">
            <legend class="sr-only">{{ t('stores.writeBack') }}</legend>
            <p class="text-sm font-semibold text-muted">{{ t('stores.writeBack') }}</p>
            <div v-for="key in settingsOf(s)" :key="key" class="mt-3 flex items-start justify-between gap-4">
              <div>
                <p class="text-[15px] font-semibold">{{ t(`stores.settings.${s.platform}.${key}.label`) }}</p>
                <p class="text-sm text-muted">{{ t(`stores.settings.${s.platform}.${key}.hint`) }}</p>
              </div>
              <label class="relative inline-flex shrink-0 cursor-pointer items-center">
                <input
                  type="checkbox" role="switch" class="peer sr-only"
                  :checked="settingValue(s, key)" :disabled="!canManage || saving === `${s.id}:${key}`"
                  :aria-label="t(`stores.settings.${s.platform}.${key}.label`)"
                  @change="setSetting(s, key, ($event.target as HTMLInputElement).checked)"
                >
                <span class="h-7 w-12 rounded-full bg-line transition-colors peer-checked:bg-indigo peer-focus-visible:ring-4 peer-focus-visible:ring-indigo/30 peer-disabled:opacity-50" />
                <span class="absolute start-1 size-5 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5 rtl:peer-checked:-translate-x-5" />
              </label>
            </div>
          </fieldset>

          <div v-if="canManage" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4">
            <UiButton v-if="s.status === 'active' && canBackfill(s) && !backfillView(s.backfill).busy" size="sm" variant="secondary" @click="backfill(s)">{{ t(s.platform === 'sheets' ? 'stores.syncNow' : 'stores.reimport') }}</UiButton>
            <UiButton v-if="s.status === 'active' && s.platform === 'sheets'" size="sm" variant="secondary" @click="openSheet(s)">{{ t(s.sheet ? 'stores.sheet.change' : 'stores.sheet.setUp') }}</UiButton>
            <UiButton v-if="s.status !== 'active' && s.platform === 'shopify'" size="sm" variant="secondary" @click="connectShopify(s.shop_domain)">{{ t('stores.reconnect') }}</UiButton>
            <UiButton
              v-if="(s.platform === 'custom' || s.platform === 'woocommerce') && connectorOn(s.platform as Platform)" size="sm" variant="ghost"
              :aria-expanded="developer === s.id" @click="developer = developer === s.id ? null : s.id"
            >{{ t('stores.dev.title') }}</UiButton>
            <UiButton v-if="s.status === 'active'" size="sm" variant="ghost" class="!text-danger" @click="disconnecting = s">{{ t('stores.disconnect') }}</UiButton>
          </div>
          <div v-if="developer === s.id" class="mt-5 border-t border-line pt-4">
            <StoreDeveloperPanel :store="s" :can-manage="canManage" />
          </div>
        </li>
      </ul>

      <UiEmptyState v-else icon="store" :title="t('stores.empty.title')" :body="t('stores.empty.body')" class="mt-6" />

      <!-- connect -->
      <section v-if="canManage" class="mt-8 grid gap-4 sm:grid-cols-2" :aria-label="t('stores.connect')">
        <form class="rounded-2xl border border-line bg-white p-6" novalidate @submit.prevent="connectShopify()">
          <h3 class="text-lg font-bold">Shopify</h3>
          <p class="mt-1 text-sm text-muted">{{ t('stores.shopifyHint') }}</p>
          <div class="mt-4"><UiInput v-model="shop" dir="ltr" :label="t('stores.shopLabel')" :hint="t('stores.shopHint')" :error="shopError || undefined" autocomplete="off" /></div>
          <UiButton type="submit" class="mt-4 w-full" :loading="connecting === 'shopify'" :disabled="!shop.trim()">{{ t('stores.connectShopify') }}</UiButton>
        </form>
        <div class="flex flex-col rounded-2xl border border-line bg-white p-6">
          <h3 class="text-lg font-bold">EasyOrders</h3>
          <p class="mt-1 flex-1 text-sm text-muted">{{ t('stores.easyordersHint') }}</p>
          <UiButton class="mt-4 w-full" :loading="connecting === 'easyorders'" @click="connectEasyOrders">{{ t('stores.connectEasyOrders') }}</UiButton>
        </div>
        <form v-if="connectorOn('woocommerce')" class="rounded-2xl border border-line bg-white p-6" novalidate @submit.prevent="connectWoo">
          <h3 class="text-lg font-bold">WooCommerce</h3>
          <p class="mt-1 text-sm text-muted">{{ t('stores.woo.hint') }}</p>
          <div class="mt-4 space-y-3">
            <UiInput v-model="woo.url" dir="ltr" type="url" :label="t('stores.woo.url')" :hint="t('stores.woo.urlHint')" :error="woo.errors.url" autocomplete="off" />
            <UiCheckbox v-model="wooWithKeys" :label="t('stores.woo.withKeys')" />
            <template v-if="wooWithKeys">
              <UiInput v-model="woo.key" dir="ltr" :label="t('stores.woo.key')" :error="woo.errors.key" autocomplete="off" placeholder="ck_…" />
              <UiInput v-model="woo.secret" dir="ltr" type="password" :label="t('stores.woo.secret')" autocomplete="off" placeholder="cs_…" />
            </template>
          </div>
          <UiButton type="submit" class="mt-4 w-full" :loading="connecting === 'woocommerce'">{{ t('stores.woo.connect') }}</UiButton>
        </form>
        <div v-if="connectorOn('sheets')" class="flex flex-col rounded-2xl border border-line bg-white p-6">
          <h3 class="text-lg font-bold">Google Sheets</h3>
          <p class="mt-1 flex-1 text-sm text-muted">{{ t('stores.sheetsHint') }}</p>
          <UiButton class="mt-4 w-full" :loading="connecting === 'sheets'" @click="connectSheets">{{ t('stores.connectSheets') }}</UiButton>
        </div>
        <form v-if="connectorOn('custom')" class="rounded-2xl border border-line bg-white p-6 sm:col-span-2" novalidate @submit.prevent="createCustom">
          <h3 class="text-lg font-bold">{{ t('stores.custom.title') }}</h3>
          <p class="mt-1 text-sm text-muted">{{ t('stores.custom.hint') }} <a :href="helpUrl('custom-store-api', locale)" target="_blank" rel="noopener" class="font-semibold text-indigo underline-offset-2 hover:underline">{{ t('stores.custom.guide') }}</a></p>
          <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
            <div class="flex-1"><UiInput v-model="customName" :label="t('stores.custom.name')" maxlength="80" autocomplete="off" /></div>
            <UiButton type="submit" :loading="connecting === 'custom'" :disabled="!customName.trim()">{{ t('stores.custom.create') }}</UiButton>
          </div>
        </form>
      </section>
      <p v-else class="mt-6 text-sm text-muted">{{ t('stores.readOnly') }}</p>
    </template>

    <SheetSetupModal v-model="sheetOpen" :store="sheetStore" @saved="replaceStore" />

    <UiModal v-model="confirmOpen" size="sm" :title="t('stores.disconnectTitle', { name: disconnecting ? nameOf(disconnecting) : '' })">
      <p class="text-[15px] leading-relaxed text-muted">{{ t('stores.disconnectBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="disconnecting = null">{{ t('stores.keep') }}</UiButton>
        <UiButton variant="danger" @click="disconnect">{{ t('stores.disconnect') }}</UiButton>
      </template>
    </UiModal>
  </SettingsFrame>
</template>
