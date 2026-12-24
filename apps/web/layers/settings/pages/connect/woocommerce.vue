<script setup lang="ts">
import { pluginRequest, pluginReturn } from '../../utils/pluginConnect'

/**
 * The WordPress plugin asks to connect a shop (WC2's button brings the seller here): which site asks, what it will be
 * able to do, and to which workspace. Approving sends the browser back to that site with a one-time code; the key itself
 * goes from Trik to the shop's server and is never in an address.
 */
definePageMeta({ layout: 'auth', authTopLogo: true })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
const { can, settled } = usePermissions()
const { optIn, loaded } = useFeatures()
useHead({
  title: () => `${t('connectPlugin.title')} · ${t('brand.name')}`,
  meta: [{ name: 'referrer', content: 'no-referrer' }],
})

const asked = computed(() => pluginRequest(route.query))
const workspaces = computed(() => session.workspaces.map((w) => ({ value: w.id ?? '', label: w.name ?? '' })))
/** What the plugin's key will do, the person who approves must be able to do in the app (the API checks it too). */
const NEEDED = ['commerce.stores.manage', 'orders.orders.view', 'orders.orders.confirm', 'confirmation.settings.view', 'confirmation.settings.manage', 'whatsapp.numbers.manage']
const allowed = computed(() => NEEDED.every(can))
const open = computed(() => optIn('store_pages') && optIn('commerce_woocommerce'))
/** Everything the plugin's key may do (PluginConnect::KEY_SCOPES), as the plugin's own page lists it. */
const rows = ['orders', 'products', 'carts', 'settings', 'messages'] as const
const hinted: readonly string[] = ['carts', 'settings', 'messages']

const approving = ref(false)
const failure = ref('')
watch(() => session.workspaceId, () => { failure.value = '' })
async function approve() {
  const request = asked.value
  if (!request) return
  failure.value = ''
  approving.value = true
  try {
    const { site, return_url, state, challenge } = request
    const res = await call(useApi().POST('/commerce/woocommerce/plugin/approve', { params: inWorkspace(), body: { site, return_url, state, challenge } }))
    const back = pluginReturn(res.data?.redirect_url, request)
    if (back) return window.location.assign(back) // the button stays busy until the browser leaves
    failure.value = t('errors.generic')
  } catch (e) {
    failure.value = !(e instanceof ApiError) ? t('errors.generic')
      : e.code === 'unsafe-url' ? t(`stores.woo.unsafe.${(e.problem as { reason?: string }).reason ?? 'invalid'}`, t('stores.woo.unsafe.invalid'))
        : e.code === 'invalid-return' ? t('connectPlugin.broken') : t(problemMessageKey(e.problem))
  }
  approving.value = false
}
</script>

<template>
  <div v-if="!asked">
    <h1 class="font-display text-display font-bold tracking-[-0.02em]">{{ t('connectPlugin.brokenTitle') }}</h1>
    <p class="mt-2 text-muted">{{ t('connectPlugin.broken') }}</p>
    <UiButton to="/settings/stores" variant="secondary" size="lg" block class="mt-6">{{ t('connectPlugin.stores') }}</UiButton>
  </div>
  <div v-else>
    <p class="text-caption font-semibold text-indigo">WordPress · WooCommerce</p>
    <h1 class="mt-1 font-display text-display font-bold tracking-[-0.02em]">{{ t('connectPlugin.title') }}</h1>
    <p class="mt-2 text-body font-semibold break-all"><bdi dir="ltr" data-testid="site">{{ asked.host }}</bdi></p>

    <h2 class="mt-5 font-semibold">{{ t('connectPlugin.approve') }}</h2>
    <dl class="mt-1 divide-y divide-line">
      <div v-for="r in rows" :key="r" class="flex items-center justify-between gap-4 py-2.5">
        <dt><span class="font-medium">{{ t(`connectPlugin.${r}.what`) }}</span><span v-if="hinted.includes(r)" class="block text-caption text-muted">{{ t(`connectPlugin.${r}.hint`) }}</span></dt>
        <dd class="shrink-0 text-muted">{{ t(`connectPlugin.${r}.how`) }}</dd>
      </div>
    </dl>

    <UiSelect v-if="workspaces.length > 1" class="mt-4" :model-value="session.workspaceId ?? ''" :label="t('connectPlugin.workspace')" :options="workspaces" @update:model-value="session.selectWorkspace($event)" />
    <p v-else class="mt-4">{{ t('connectPlugin.to', { workspace: session.workspace?.name ?? '' }) }}</p>

    <UiAlert v-if="settled && !allowed" tone="warning" class="mt-4">{{ t('connectPlugin.forbidden') }}</UiAlert>
    <UiAlert v-else-if="loaded && !open" tone="warning" class="mt-4">{{ t('connectPlugin.off') }}</UiAlert>
    <UiAlert v-else-if="failure" tone="danger" live="assertive" class="mt-4">{{ failure }}</UiAlert>

    <UiButton size="lg" block class="mt-5" :loading="approving" :disabled="!settled || !allowed || !loaded || !open" @click="approve">{{ t('connectPlugin.button') }}</UiButton>
    <UiButton to="/settings/stores" variant="ghost" size="lg" block class="mt-2">{{ t('connectPlugin.cancel') }}</UiButton>
    <p class="mt-4 text-caption text-muted">{{ t('connectPlugin.warning') }}</p>
  </div>
</template>
