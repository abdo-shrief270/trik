<script setup lang="ts">
import type { components } from '~/types/api'
import { backfillView, healthKey, platformName, returnNotice, type Platform } from '../../settings/utils/stores'
import { numberName, numberPhone } from '../../settings/utils/whatsappSetup'
import { connectedStores, nextOnboardingStep, saveOrigin, shopifyHandle, storeOptions, type OnboardingStep } from '../utils/onboarding'

type Store = components['schemas']['Store']

/**
 * Onboarding, step "Connect your store" (W50), and what follows once one is connected: the first confirmed order
 * (W52). Connecting uses the same requests as Settings › Stores; a platform that needs more than one field
 * (API keys, a spreadsheet, a custom store) is finished there.
 */
const props = defineProps<{ steps: OnboardingStep[]; step: OnboardingStep }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn } = useFeatures()
const { active: numbers } = useWhatsAppNumbers()

const canManage = computed(() => can('commerce.stores.manage'))
const canView = computed(() => can('commerce.stores.view'))
const failed = ref(false)

const { data: stores, status, refresh } = useAsyncData(
  () => `onboarding-stores:${session.workspaceId}`,
  async () => {
    failed.value = false
    try {
      return (await call(useApi().GET('/commerce/stores', { params: inWorkspace() }))).data ?? []
    } catch (e) {
      // not rolled out (404) or not allowed (403): the step says so from its state; anything else is a failed load
      if (!(e instanceof ApiError) || (e.status !== 404 && e.status !== 403)) failed.value = true
      return []
    }
  },
  { default: () => [] as Store[], watch: [() => session.workspaceId] },
)
const waiting = useDelayedLoading(() => status.value === 'pending' && !stores.value.length)
const store = computed(() => connectedStores(stores.value)[0] ?? null)
const next = computed(() => nextOnboardingStep(props.steps, 'store'))
const number = computed(() => numbers.value.find((n) => !n.test) ?? null)

// keep the import line fresh while it runs
const importing = computed(() => (store.value ? backfillView(store.value.backfill) : null))
let timer: ReturnType<typeof setInterval> | undefined
watch(() => importing.value?.busy, (busy) => {
  clearInterval(timer)
  if (busy) timer = setInterval(() => document.visibilityState === 'visible' && void refresh(), 8000)
}, { immediate: true })
onBeforeUnmount(() => clearInterval(timer))

// back from the store platform (the return lands in Settings; onboarding's middleware brings it here)
onMounted(() => {
  const notice = returnNotice(route.query)
  if (!notice) return
  if (notice.kind === 'success') {
    toast.success(t(notice.key))
    void refresh().then(() => emit('changed'))
  }
  if (notice.kind === 'error') toast.error(t(notice.key))
  void router.replace({ query: {} })
})

// ---- connect
const options = computed(() => storeOptions(optIn))
const picked = ref<Platform>('shopify')
const option = computed(() => options.value.find((o) => o.platform === picked.value) ?? options.value[0]!)
const connecting = ref(false)
const leave = (url: string | undefined) => {
  if (!url) return
  saveOrigin(window.sessionStorage, session.workspaceId ?? '', 'store')
  window.location.assign(url)
}
const problem = (e: unknown) => toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))

const shop = ref('')
const shopError = ref('')
async function connectShopify() {
  const handle = shopifyHandle(shop.value)
  shopError.value = handle ? '' : t('stores.shopInvalid')
  if (!handle || connecting.value) return
  connecting.value = true
  try {
    const res = await call(useApi().POST('/commerce/shopify/install', { params: inWorkspace(), body: { shop: `${handle}.myshopify.com` } }))
    return leave(res.data?.authorize_url)
  } catch (e) {
    if (e instanceof ApiError && e.problem.status === 422) shopError.value = t('stores.shopInvalid')
    else problem(e)
  }
  connecting.value = false
}

const wooUrl = ref('')
const wooError = ref('')
async function connectWoo() {
  wooError.value = wooUrl.value.trim() ? '' : t('stores.woo.urlRequired')
  if (wooError.value || connecting.value) return
  connecting.value = true
  try {
    const res = await call(useApi().POST('/commerce/woocommerce/authorize', { params: inWorkspace(), body: { url: wooUrl.value.trim() } }))
    return leave(res.data?.authorize_url)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'unsafe-url') wooError.value = t(`stores.woo.unsafe.${(e.problem as { reason?: string }).reason ?? 'invalid'}`, t('stores.woo.unsafe.invalid'))
    else problem(e)
  }
  connecting.value = false
}

async function connectEasyOrders() {
  if (connecting.value) return
  connecting.value = true
  try {
    const res = await call(useApi().POST('/commerce/easyorders/install', { params: inWorkspace() }))
    return leave(res.data?.install_url)
  } catch (e) {
    problem(e)
  }
  connecting.value = false
}

function connect() {
  if (option.value.mode === 'shop') void connectShopify()
  else if (option.value.mode === 'url') void connectWoo()
  else if (option.value.platform === 'easyorders') void connectEasyOrders()
}
/** Google Sheets and a custom store need more than one step: they are set up in Settings › Stores. */
const inSettings = computed(() => option.value.mode === 'settings' || option.value.platform === 'sheets')
const nameOf = (p: Platform) => (p === 'custom' ? t('stores.custom.platform') : platformName(p))
const storeName = (s: Store) => s.name || s.shop_domain || t('stores.unnamed', { platform: nameOf(s.platform) })
const importLine = computed(() => {
  const s = store.value
  const b = importing.value
  if (!s || !b || b.key === 'none') return ''
  return t(`stores.backfill.${b.key}`, { n: formatNumber(b.params.n ?? 0, locale.value), skipped: formatNumber(b.params.skipped ?? 0, locale.value), since: s.backfill?.since ? formatDate(s.backfill.since, locale.value) : '' })
})
const health = computed(() => (store.value ? healthKey(store.value.health) : null))
</script>

<template>
  <div class="space-y-4" data-step-panel="store" :data-connected="store ? 'yes' : 'no'">
    <UiSkeleton v-if="waiting" class="h-72 w-full !rounded-card" />
    <UiCard v-else-if="failed"><UiErrorState :message="t('onboarding.store.failed')" :retrying="status === 'pending'" @retry="refresh()" /></UiCard>

    <!-- a store is connected: the first confirmed order (W52) -->
    <template v-else-if="store">
      <OnboardingBanner icon="store" :title="t('onboarding.store.connectedTitle', { platform: nameOf(store.platform) })">
        <bdi>{{ storeName(store) }}</bdi>
        <template v-if="store.counts?.products"> · {{ t('onboarding.store.products', { n: formatNumber(store.counts.products, locale) }, store.counts.products) }}</template>
        <template v-if="importLine"> · {{ importLine }}</template>
      </OnboardingBanner>
      <UiAlert v-if="health" tone="warning" :title="t(health)">
        <template #action><UiButton to="/settings/stores" variant="secondary" size="sm">{{ t('onboarding.store.manage') }}</UiButton></template>
      </UiAlert>
      <OnboardingFirstOrder :steps="steps" :step="step" :next="next" />
    </template>

    <!-- nothing connected yet (W50) -->
    <template v-else>
      <OnboardingBanner v-if="number" icon="chat" :title="t('onboarding.whatsapp.connectedTitle')">
        <bdi>{{ numberName(number) }}</bdi><template v-if="number.label || number.verified_name"> · <bdi dir="ltr">{{ numberPhone(number) }}</bdi></template>
      </OnboardingBanner>

      <section class="rounded-card border border-line bg-surface p-4 md:p-6 max-md:border-transparent max-md:bg-transparent max-md:p-0" aria-labelledby="onboarding-step-title">
        <p class="text-caption text-muted">{{ t('onboarding.stepOf', { n: formatNumber(step.n, locale), total: formatNumber(steps.length, locale) }) }}</p>
        <h1 id="onboarding-step-title" class="mt-1 font-display text-h1 font-bold tracking-tight">{{ t('onboarding.store.title') }}</h1>
        <p class="mt-1.5 max-w-2xl text-muted">{{ t('onboarding.store.sub') }}</p>

        <UiAlert v-if="step.state === 'needsEmail'" class="mt-5" tone="warning" :title="t('whatsapp.onboard.email.title')">
          {{ t('onboarding.store.needsEmail') }}
          <template #action><UiButton to="/settings" variant="secondary" size="sm">{{ t('whatsapp.onboard.email.action') }}</UiButton></template>
        </UiAlert>
        <UiAlert v-else-if="!canManage" class="mt-5" tone="info" :title="t('onboarding.noAccess.title')" data-no-access>{{ t(canView ? 'stores.readOnly' : 'onboarding.store.noAccess') }}</UiAlert>

        <form v-else class="mt-5" novalidate @submit.prevent="connect">
          <fieldset>
            <legend class="sr-only">{{ t('onboarding.store.platform') }}</legend>
            <div class="grid grid-cols-2 gap-2.5 desk:grid-cols-3">
              <label
                v-for="o in options"
                :key="o.platform"
                class="relative flex min-h-14 cursor-pointer items-center gap-3 rounded-card border bg-surface px-3.5 py-2.5 transition-colors duration-fast has-[:focus-visible]:shadow-focus max-md:px-3"
                :class="picked === o.platform ? 'border-indigo bg-surface-selected' : 'border-line hover:bg-surface-hover'"
              >
                <input v-model="picked" type="radio" name="platform" :value="o.platform" class="sr-only">
                <span class="grid size-9 shrink-0 place-items-center rounded-control bg-surface-sunken text-micro font-bold text-soft max-md:size-7" aria-hidden="true">{{ o.mono }}</span>
                <span class="min-w-0 font-semibold break-words">{{ nameOf(o.platform) }}</span>
              </label>
            </div>
          </fieldset>

          <div class="mt-5">
            <div v-if="option.mode === 'shop'" class="flex flex-wrap items-start gap-2.5">
              <UiInput v-model="shop" class="min-w-0 flex-1 basis-64" dir="ltr" autocomplete="off" :label="t('onboarding.store.shopLabel')" :hint="shopError ? undefined : t('stores.shopifyHint')" :error="shopError || undefined" placeholder="laila-fashion" suffix=".myshopify.com" :maxlength="255" />
              <div class="mt-[1.6875rem] max-md:hidden">
                <OnboardingCta><UiButton type="submit" size="lg" icon="link" :loading="connecting" data-connect-store @click="connect">{{ t('stores.connectShopify') }}</UiButton></OnboardingCta>
              </div>
            </div>
            <div v-else-if="option.mode === 'url'" class="flex flex-wrap items-start gap-2.5">
              <UiInput v-model="wooUrl" class="min-w-0 flex-1 basis-64" type="url" inputmode="url" dir="ltr" autocomplete="off" :label="t('stores.woo.url')" :hint="wooError ? undefined : t('stores.woo.urlHint')" :error="wooError || undefined" :maxlength="255" />
              <div class="mt-[1.6875rem] max-md:hidden">
                <OnboardingCta><UiButton type="submit" size="lg" icon="link" :loading="connecting" data-connect-store @click="connect">{{ t('stores.woo.connect') }}</UiButton></OnboardingCta>
              </div>
              <p class="basis-full text-caption text-muted">{{ t('onboarding.store.wooKeys') }} <NuxtLink to="/settings/stores" class="font-medium text-indigo hover:underline">{{ t('onboarding.store.inSettings') }}</NuxtLink></p>
            </div>
            <div v-else-if="inSettings">
              <p class="max-w-2xl text-body text-muted">{{ t(option.platform === 'sheets' ? 'stores.sheetsHint' : 'stores.custom.hint') }}</p>
              <div class="mt-3 max-md:hidden">
                <OnboardingCta><UiButton to="/settings/stores" size="lg" data-connect-store>{{ t('onboarding.store.setUpIn', { platform: nameOf(option.platform) }) }}</UiButton></OnboardingCta>
              </div>
            </div>
            <div v-else>
              <p class="max-w-2xl text-body text-muted">{{ t('stores.easyordersHint') }}</p>
              <div class="mt-3 max-md:hidden">
                <OnboardingCta><UiButton type="submit" size="lg" icon="link" :loading="connecting" data-connect-store @click="connect">{{ t('stores.connectEasyOrders') }}</UiButton></OnboardingCta>
              </div>
            </div>
          </div>
        </form>

        <p v-if="can('orders.orders.create')" class="mt-4 text-caption text-muted">
          {{ t('onboarding.store.noStore') }}
          <NuxtLink to="/orders/new" class="font-medium text-indigo hover:underline">{{ t('onboarding.store.manual') }}</NuxtLink>
        </p>
      </section>

      <OnboardingMetaNote />
    </template>
  </div>
</template>
