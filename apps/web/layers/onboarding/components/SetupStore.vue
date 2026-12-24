<script setup lang="ts">
import type { components } from '~/types/api'
import { backfillView, platformName } from '../../settings/utils/stores'

/**
 * Setup, step 2 (W50, W52): choose the store and connect it; then what it imported, and the first order a customer
 * confirmed. Shopify and EasyOrders start here; the others need more than one field and open in Settings › Stores.
 */
type Store = components['schemas']['Store']
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, optIn } = useFeatures()
const emit = defineEmits<{ changed: [] }>()
const { settings, refresh: refreshSettings } = useWorkspaceSettings()
const maySayNone = computed(() => can('workspace.workspace.update'))
const withoutStore = computed(() => !!settings.value?.without_store)
const saying = ref(false)
/** "I don't have a store": the step is done, and orders are added by the team or come from chats. */
async function sayNone(none: boolean) {
  if (saying.value) return
  saying.value = true
  try {
    await call(useApi().PATCH('/workspace/settings', { params: inWorkspace(), body: { without_store: none } }))
    await refreshSettings()
    emit('changed')
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    saying.value = false
  }
}
const mayManage = computed(() => can('commerce.stores.manage'))

const { data: stores, status, error, refresh } = useAsyncData(
  () => `setup-stores:${session.workspaceId}`,
  async (): Promise<Store[]> => (session.workspaceId && can('commerce.stores.view') ? ((await call(useApi().GET('/commerce/stores', { params: inWorkspace() }))).data ?? []).filter((s) => s.status === 'active') : []),
  { watch: [() => session.workspaceId, () => can('commerce.stores.view')], default: () => [] },
)
const importing = computed(() => stores.value.some((s) => backfillView(s.backfill).busy))
let timer: ReturnType<typeof setInterval> | undefined
watch(importing, (b) => { clearInterval(timer); if (b) timer = setInterval(() => document.visibilityState === 'visible' && void refresh(), 8000) }, { immediate: true })
onBeforeUnmount(() => clearInterval(timer))
const nameOf = (s: Store) => s.name || s.shop_domain || platformName(s.platform)
const line = (s: Store) => { const b = backfillView(s.backfill); return s.platform === 'custom' || s.platform === 'sheets' ? '' : t(`stores.backfill.${b.key}`, { ...b.params, since: formatDate(s.backfill.since, locale.value) }) }

const CHOICES = [['shopify', 'SH', null], ['easyorders', 'EO', null], ['woocommerce', 'WC', 'commerce_woocommerce'], ['sheets', 'GS', 'commerce_sheets']] as const
const choices = computed(() => CHOICES.filter(([, , flag]) => !flag || optIn(flag)))
const picked = ref<string>('shopify')
const adding = ref(false)
const shop = ref('')
const shopError = ref('')
const busy = ref(false)
async function connect() {
  shopError.value = ''
  if (busy.value) return
  busy.value = true
  try {
    if (picked.value === 'shopify') {
      const name = shop.value.trim().toLowerCase().replace(/^https?:\/\//, '').replace(/\/.*$/, '').replace(/\.myshopify\.com$/, '')
      if (!/^[a-z0-9][a-z0-9-]*$/.test(name)) return void (shopError.value = t('stores.shopInvalid'))
      const url = (await call(useApi().POST('/commerce/shopify/install', { params: inWorkspace(), body: { shop: `${name}.myshopify.com` } }))).data?.authorize_url
      if (url) window.location.assign(url)
    } else if (picked.value === 'easyorders') {
      const url = (await call(useApi().POST('/commerce/easyorders/install', { params: inWorkspace() }))).data?.install_url
      if (url) window.location.assign(url)
    } else await navigateTo('/settings/stores')
  } catch (e) {
    if (e instanceof ApiError && e.status === 422 && picked.value === 'shopify') shopError.value = t('stores.shopInvalid')
    else toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <section v-for="s in stores" :key="s.id" class="flex flex-wrap items-center gap-3 rounded-card border border-line bg-surface p-4">
      <span class="grid size-9 shrink-0 place-items-center rounded-control bg-success-bg text-success"><UiIcon name="store" :size="18" /></span>
      <div class="min-w-0 flex-1"><p class="font-semibold">{{ s.platform === 'custom' ? t('stores.custom.platform') : platformName(s.platform) }}</p><p class="text-caption break-words text-muted"><bdi>{{ nameOf(s) }}</bdi><template v-if="line(s)"> · {{ line(s) }}</template></p></div>
      <UiSpinner v-if="line(s) && backfillView(s.backfill).busy" :size="16" /><UiChip v-else tone="ok" icon="check">{{ t('stores.status.active') }}</UiChip>
    </section>

    <section class="rounded-card border-line bg-surface md:border md:p-6">
      <template v-if="!stores.length && withoutStore && !adding">
        <slot name="head" />
        <UiAlert class="mt-4" tone="success" :title="t('setup.store.noneTitle')">{{ t('setup.store.noneBody') }}</UiAlert>
        <div class="mt-4 flex flex-wrap items-center gap-3">
          <slot name="next" />
          <UiButton v-if="enabled('orders') && can('orders.orders.create')" to="/orders/new" variant="secondary">{{ t('setup.first.create') }}</UiButton>
          <UiButton v-if="maySayNone" variant="ghost" :loading="saying" data-has-store @click="sayNone(false)">{{ t('setup.store.haveOne') }}</UiButton>
        </div>
      </template>
      <template v-else-if="!stores.length || adding">
        <slot name="head" />
        <UiSkeletonRows v-if="status === 'pending'" class="mt-4" shape="cards" :rows="4" />
        <UiErrorState v-else-if="error" compact class="mt-4" :message="t('errors.generic')" @retry="refresh()" />
        <UiAlert v-else-if="!mayManage" class="mt-4">{{ t('setup.askAdmin') }}</UiAlert>
        <form v-else class="mt-4" novalidate @submit.prevent="connect">
          <fieldset>
            <legend class="sr-only">{{ t('setup.store.which') }}</legend>
            <div class="grid grid-cols-2 gap-2.5 md:grid-cols-3">
              <label v-for="[id, short] in choices" :key="id" class="flex cursor-pointer items-center gap-3 rounded-card border p-3 has-focus-visible:shadow-focus" :class="picked === id ? 'border-indigo bg-surface-selected' : 'border-line hover:bg-surface-hover'">
                <input v-model="picked" type="radio" name="setup-store" :value="id" class="sr-only">
                <span class="grid size-9 shrink-0 place-items-center rounded-control bg-surface-sunken text-caption font-semibold text-soft" aria-hidden="true">{{ short }}</span>
                <span class="min-w-0 font-semibold">{{ platformName(id) }}</span>
              </label>
            </div>
          </fieldset>
          <div v-if="picked === 'shopify'" class="mt-4 flex flex-col gap-2 md:flex-row md:items-start">
            <div class="flex-1"><UiInput v-model="shop" dir="ltr" :label="t('setup.store.shopify')" :hint="t('setup.store.shopifyHint')" placeholder="laila-fashion.myshopify.com" :error="shopError || undefined" autocomplete="off" /></div>
            <UiButton type="submit" class="md:mt-[1.6875rem]" :loading="busy">{{ t('stores.connectShopify') }}</UiButton>
          </div>
          <div v-else class="mt-4">
            <p class="text-muted">{{ t(picked === 'easyorders' ? 'stores.easyordersHint' : picked === 'woocommerce' ? 'stores.woo.hint' : 'stores.sheetsHint') }}</p>
            <UiButton type="submit" class="mt-3" :loading="busy">{{ t(picked === 'easyorders' ? 'stores.connectEasyOrders' : picked === 'woocommerce' ? 'stores.woo.connect' : 'stores.connectSheets') }}</UiButton>
          </div>
        </form>
        <UiButton v-if="!stores.length && maySayNone" class="mt-4" variant="secondary" size="sm" :loading="saying" data-no-store @click="sayNone(true)">{{ t('setup.store.dontHave') }}</UiButton>
        <p v-if="enabled('orders') && can('orders.orders.create')" class="mt-3 text-caption text-muted">
          {{ t('setup.store.none') }} <NuxtLink to="/orders/new" class="text-indigo hover:underline">{{ t('setup.store.manual') }}</NuxtLink>
          <template v-if="optIn('commerce_custom') && mayManage">{{ ' ' }}{{ t('setup.store.or') }} <NuxtLink to="/settings/stores" class="text-indigo hover:underline">{{ t('setup.store.api') }}</NuxtLink></template>.
        </p>
      </template>
      <template v-else>
        <SetupFirstOrder><template #next><slot name="next" /></template></SetupFirstOrder>
        <button v-if="mayManage" type="button" class="relative mt-3 text-caption text-indigo hit-44 hover:underline" @click="adding = true">{{ t('setup.store.another') }}</button>
      </template>
    </section>
  </div>
</template>
