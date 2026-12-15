<script setup lang="ts">
import type { components } from '~/types/api'
import { KEY_SCOPES, WEBHOOK_EVENTS, deliveryError, deliveryTone } from '../utils/stores'

type Store = components['schemas']['Store']
type ApiKey = components['schemas']['StoreApiKey']
type Endpoint = components['schemas']['StoreWebhookEndpoint']
type Delivery = components['schemas']['StoreWebhookDelivery']

// A store's developer tools (#121): API keys (shown once) and signed webhooks with their delivery log.
const props = defineProps<{ store: Store; canManage: boolean }>()
const { t, locale } = useI18n()
const toast = useToast()
const when = (iso?: string | null) => formatDateTime(iso, locale.value)
const path = computed(() => ({ ...inWorkspace(), path: { store: props.store.id } }))
const fail = (e: unknown) => toast.error(e instanceof ApiError ? t(`stores.dev.problem.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))

const { data: keys, refresh: refreshKeys } = useAsyncData(`store-keys:${props.store.id}`, async () => (await call(useApi().GET('/commerce/stores/{store}/api-keys', { params: path.value }))).data ?? [], { default: () => [] as ApiKey[] })
const { data: endpoints, refresh: refreshEndpoints } = useAsyncData(`store-hooks:${props.store.id}`, async () => (await call(useApi().GET('/commerce/stores/{store}/webhooks', { params: path.value }))).data ?? [], { default: () => [] as Endpoint[] })

const keyState = (k: ApiKey) => (k.revoked_at ? 'revoked' : k.expires_at && new Date(k.expires_at) < new Date() ? 'expired' : k.expires_at ? 'expiring' : 'active')

// the secret shown once
const secret = ref<{ title: string; value: string; hint: string } | null>(null)
const secretOpen = computed({ get: () => !!secret.value, set: (v) => !v && (secret.value = null) })
async function copySecret() {
  try {
    await navigator.clipboard.writeText(secret.value?.value ?? '')
    toast.success(t('stores.dev.copied'))
  } catch {
    toast.error(t('stores.dev.copyFailed'))
  }
}

// new key
const keyOpen = ref(false)
const keyName = ref('')
const keyScopes = ref<Record<string, boolean>>(Object.fromEntries(KEY_SCOPES.map((s) => [s, s.startsWith('orders')])))
const busy = ref<string | null>(null)
async function createKey() {
  const scopes = KEY_SCOPES.filter((s) => keyScopes.value[s])
  if (!keyName.value.trim() || !scopes.length) return
  busy.value = 'key'
  try {
    const res = await call(useApi().POST('/commerce/stores/{store}/api-keys', { params: path.value, body: { name: keyName.value.trim(), scopes: [...scopes] } }))
    keyOpen.value = false
    keyName.value = ''
    secret.value = { title: t('stores.dev.keyCreated'), value: res.data?.key ?? '', hint: t('stores.dev.keyOnce') }
    await refreshKeys()
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
async function rotateKey(k: ApiKey) {
  busy.value = `rotate:${k.id}`
  try {
    const res = await call(useApi().POST('/commerce/stores/{store}/api-keys/{key}/rotate', { params: { ...inWorkspace(), path: { store: props.store.id, key: k.id } } }))
    secret.value = { title: t('stores.dev.keyRotated'), value: res.data?.key ?? '', hint: t('stores.dev.rotateHint') }
    await refreshKeys()
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
const revoking = ref<ApiKey | null>(null)
const revokeOpen = computed({ get: () => !!revoking.value, set: (v) => !v && (revoking.value = null) })
async function revoke() {
  const k = revoking.value
  revoking.value = null
  if (!k) return
  try {
    await call(useApi().DELETE('/commerce/stores/{store}/api-keys/{key}', { params: { ...inWorkspace(), path: { store: props.store.id, key: k.id } } }))
    toast.success(t('stores.dev.revoked'))
    await refreshKeys()
  } catch (e) {
    fail(e)
  }
}

// webhooks
const hookOpen = ref(false)
const hookUrl = ref('')
const hookUrlError = ref('')
const hookEvents = ref<Record<string, boolean>>(Object.fromEntries(WEBHOOK_EVENTS.map((e) => [e, e !== 'order.delivery_changed'])))
async function createHook() {
  hookUrlError.value = ''
  const events = WEBHOOK_EVENTS.filter((e) => hookEvents.value[e])
  if (!/^https:\/\//i.test(hookUrl.value.trim())) {
    hookUrlError.value = t('stores.dev.httpsOnly')
    return
  }
  if (!events.length) return
  busy.value = 'hook'
  try {
    const res = await call(useApi().POST('/commerce/stores/{store}/webhooks', { params: path.value, body: { url: hookUrl.value.trim(), events: [...events] } }))
    hookOpen.value = false
    hookUrl.value = ''
    secret.value = { title: t('stores.dev.hookCreated'), value: res.data?.secret ?? '', hint: t('stores.dev.secretOnce') }
    await refreshEndpoints()
  } catch (e) {
    if (e instanceof ApiError && e.problem.status === 422) hookUrlError.value = t(`stores.dev.unsafe.${(e.problem as { reason?: string }).reason ?? 'invalid'}`, t('stores.dev.unsafe.invalid'))
    else fail(e)
  } finally {
    busy.value = null
  }
}
async function toggle(ep: Endpoint, active: boolean) {
  busy.value = `toggle:${ep.id}`
  try {
    await call(useApi().PATCH('/commerce/stores/{store}/webhooks/{endpoint}', { params: { ...inWorkspace(), path: { store: props.store.id, endpoint: ep.id } }, body: { active } }))
    await refreshEndpoints()
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
async function sendTest(ep: Endpoint) {
  busy.value = `test:${ep.id}`
  try {
    await call(useApi().POST('/commerce/stores/{store}/webhooks/{endpoint}/test', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() }, path: { store: props.store.id, endpoint: ep.id } } }))
    toast.success(t('stores.dev.testSent'))
    if (logFor.value === ep.id) await loadLog(ep.id)
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
async function rotateSecret(ep: Endpoint) {
  try {
    const res = await call(useApi().POST('/commerce/stores/{store}/webhooks/{endpoint}/rotate-secret', { params: { ...inWorkspace(), path: { store: props.store.id, endpoint: ep.id } } }))
    secret.value = { title: t('stores.dev.secretRotated'), value: res.data?.secret ?? '', hint: t('stores.dev.secretOnce') }
  } catch (e) {
    fail(e)
  }
}
const removing = ref<Endpoint | null>(null)
const removeOpen = computed({ get: () => !!removing.value, set: (v) => !v && (removing.value = null) })
async function removeHook() {
  const ep = removing.value
  removing.value = null
  if (!ep) return
  try {
    await call(useApi().DELETE('/commerce/stores/{store}/webhooks/{endpoint}', { params: { ...inWorkspace(), path: { store: props.store.id, endpoint: ep.id } } }))
    if (logFor.value === ep.id) logFor.value = null
    await refreshEndpoints()
  } catch (e) {
    fail(e)
  }
}

// the delivery log of one endpoint
const logFor = ref<string | null>(null)
const log = ref<Delivery[]>([])
const logNext = ref<string | null>(null)
const logLoading = ref(false)
async function loadLog(endpoint: string, cursor?: string) {
  logLoading.value = true
  try {
    const res = await call(useApi().GET('/commerce/stores/{store}/webhooks/{endpoint}/deliveries', { params: { ...inWorkspace(), path: { store: props.store.id, endpoint }, query: { per_page: 20, ...(cursor ? { cursor } : {}) } } }))
    log.value = cursor ? [...log.value, ...(res.data ?? [])] : (res.data ?? [])
    logNext.value = res.meta?.next_cursor ?? null
  } catch (e) {
    fail(e)
  } finally {
    logLoading.value = false
  }
}
function toggleLog(ep: Endpoint) {
  logFor.value = logFor.value === ep.id ? null : ep.id
  if (logFor.value) void loadLog(ep.id)
}
async function replay(ep: Endpoint, d: Delivery) {
  busy.value = `replay:${d.id}`
  try {
    await call(useApi().POST('/commerce/stores/{store}/webhooks/{endpoint}/deliveries/{delivery}/replay', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() }, path: { store: props.store.id, endpoint: ep.id, delivery: d.id } } }))
    toast.success(t('stores.dev.replayed'))
    await loadLog(ep.id)
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <div class="space-y-6">
    <!-- API keys -->
    <section :aria-label="t('stores.dev.keys')">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h4 class="text-[15px] font-bold">{{ t('stores.dev.keys') }}</h4>
          <p class="text-sm text-muted">{{ t(store.platform === 'woocommerce' ? 'stores.dev.keysHintWoo' : 'stores.dev.keysHint') }}</p>
        </div>
        <UiButton v-if="canManage && store.status === 'active'" size="sm" variant="secondary" @click="keyOpen = true">{{ t('stores.dev.newKey') }}</UiButton>
      </div>
      <ul v-if="keys.length" class="mt-3 divide-y divide-line rounded-xl border border-line">
        <li v-for="k in keys" :key="k.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
          <div class="min-w-0">
            <p class="font-semibold"><bdi>{{ k.name }}</bdi> <span class="ms-1 font-mono text-sm text-muted" dir="ltr">{{ k.prefix }}…</span></p>
            <p class="text-sm text-muted">
              <span dir="ltr">{{ k.scopes.join(' · ') }}</span>
              · {{ k.last_used_at ? t('stores.dev.lastUsed', { when: when(k.last_used_at) }) : t('stores.dev.neverUsed') }}
              <template v-if="keyState(k) === 'expiring'"> · {{ t('stores.dev.expires', { when: when(k.expires_at) }) }}</template>
            </p>
          </div>
          <div class="flex items-center gap-2">
            <UiBadge v-if="keyState(k) !== 'active'" :tone="keyState(k) === 'expiring' ? 'warning' : 'neutral'">{{ t(`stores.dev.keyState.${keyState(k)}`) }}</UiBadge>
            <template v-if="canManage && keyState(k) === 'active'">
              <UiButton size="sm" variant="ghost" :loading="busy === `rotate:${k.id}`" @click="rotateKey(k)">{{ t('stores.dev.rotate') }}</UiButton>
              <UiButton size="sm" variant="ghost" class="!text-danger" @click="revoking = k">{{ t('stores.dev.revoke') }}</UiButton>
            </template>
          </div>
        </li>
      </ul>
      <p v-else class="mt-3 text-sm text-muted">{{ t('stores.dev.noKeys') }}</p>
    </section>

    <!-- webhooks -->
    <section :aria-label="t('stores.dev.webhooks')">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h4 class="text-[15px] font-bold">{{ t('stores.dev.webhooks') }}</h4>
          <p class="text-sm text-muted">{{ t('stores.dev.webhooksHint') }}</p>
        </div>
        <UiButton v-if="canManage && store.status === 'active' && endpoints.length < 5" size="sm" variant="secondary" @click="hookOpen = true">{{ t('stores.dev.newHook') }}</UiButton>
      </div>
      <ul v-if="endpoints.length" class="mt-3 space-y-3">
        <li v-for="ep in endpoints" :key="ep.id" class="rounded-xl border border-line p-4">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="truncate font-mono text-sm" dir="ltr">{{ ep.url }}</p>
              <p class="mt-0.5 text-sm text-muted" dir="ltr">{{ ep.events.join(' · ') }}</p>
              <p v-if="ep.consecutive_failures" class="mt-1 text-sm text-danger">{{ t('stores.dev.failing', { n: ep.consecutive_failures }) }}</p>
            </div>
            <UiSwitch :model-value="ep.active" :label="t('stores.dev.active')" hide-label :disabled="!canManage" :loading="busy === `toggle:${ep.id}`" @update:model-value="(v: boolean) => toggle(ep, v)" />
          </div>
          <div class="mt-3 flex flex-wrap gap-2">
            <UiButton size="sm" variant="ghost" :aria-expanded="logFor === ep.id" @click="toggleLog(ep)">{{ t(logFor === ep.id ? 'stores.dev.hideLog' : 'stores.dev.showLog') }}</UiButton>
            <template v-if="canManage">
              <UiButton size="sm" variant="ghost" :disabled="!ep.active" :loading="busy === `test:${ep.id}`" @click="sendTest(ep)">{{ t('stores.dev.test') }}</UiButton>
              <UiButton size="sm" variant="ghost" @click="rotateSecret(ep)">{{ t('stores.dev.rotateSecret') }}</UiButton>
              <UiButton size="sm" variant="ghost" class="!text-danger" @click="removing = ep">{{ t('stores.dev.remove') }}</UiButton>
            </template>
          </div>

          <div v-if="logFor === ep.id" class="mt-3 border-t border-line pt-3">
            <UiSpinner v-if="logLoading && !log.length" :size="16" />
            <p v-else-if="!log.length" class="text-sm text-muted">{{ t('stores.dev.noDeliveries') }}</p>
            <ul v-else class="space-y-2">
              <li v-for="d in log" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <div class="min-w-0">
                  <span class="font-mono" dir="ltr">{{ d.event }}</span>
                  <span class="ms-2 text-muted">{{ when(d.created_at) }}</span>
                  <span v-if="d.response_status" class="ms-2 text-muted" dir="ltr">HTTP {{ d.response_status }}</span>
                  <p v-if="deliveryError(d.error)" class="text-muted">{{ t(deliveryError(d.error)!.key, deliveryError(d.error)!.params) }}<template v-if="d.status === 'pending' && d.next_attempt_at"> · {{ t('stores.dev.nextTry', { when: when(d.next_attempt_at) }) }}</template></p>
                </div>
                <div class="flex items-center gap-2">
                  <UiBadge :tone="deliveryTone(d.status)">{{ t(`stores.dev.delivery.${d.status}`) }}</UiBadge>
                  <UiButton v-if="canManage && d.status !== 'pending'" size="sm" variant="ghost" :loading="busy === `replay:${d.id}`" @click="replay(ep, d)">{{ t('stores.dev.replay') }}</UiButton>
                </div>
              </li>
            </ul>
            <UiButton v-if="logNext" size="sm" variant="ghost" class="mt-2" :loading="logLoading" @click="loadLog(ep.id, logNext)">{{ t('stores.dev.more') }}</UiButton>
          </div>
        </li>
      </ul>
      <p v-else class="mt-3 text-sm text-muted">{{ t('stores.dev.noHooks') }}</p>
    </section>

    <UiModal v-model="keyOpen" :title="t('stores.dev.newKey')">
      <form id="new-key" class="space-y-4" novalidate @submit.prevent="createKey">
        <UiInput v-model="keyName" :label="t('stores.dev.keyName')" :hint="t('stores.dev.keyNameHint')" maxlength="80" autocomplete="off" />
        <fieldset class="space-y-2">
          <legend class="text-[15px] font-semibold">{{ t('stores.dev.scopes') }}</legend>
          <UiCheckbox v-for="s in KEY_SCOPES" :key="s" v-model="keyScopes[s]" :label="s" :description="t(`stores.dev.scope.${s.replace(':', '_')}`)" />
        </fieldset>
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="keyOpen = false">{{ t('stores.cancel') }}</UiButton>
        <UiButton type="submit" form="new-key" :loading="busy === 'key'" :disabled="!keyName.trim() || !KEY_SCOPES.some((s) => keyScopes[s])">{{ t('stores.dev.create') }}</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="hookOpen" :title="t('stores.dev.newHook')">
      <form id="new-hook" class="space-y-4" novalidate @submit.prevent="createHook">
        <UiInput v-model="hookUrl" dir="ltr" type="url" :label="t('stores.dev.url')" :hint="t('stores.dev.urlHint')" :error="hookUrlError || undefined" autocomplete="off" />
        <fieldset class="space-y-2">
          <legend class="text-[15px] font-semibold">{{ t('stores.dev.events') }}</legend>
          <UiCheckbox v-for="e in WEBHOOK_EVENTS" :key="e" v-model="hookEvents[e]" :label="e" :description="t(`stores.dev.event.${e.replace('.', '_')}`)" />
        </fieldset>
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="hookOpen = false">{{ t('stores.cancel') }}</UiButton>
        <UiButton type="submit" form="new-hook" :loading="busy === 'hook'" :disabled="!hookUrl.trim() || !WEBHOOK_EVENTS.some((e) => hookEvents[e])">{{ t('stores.dev.create') }}</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="secretOpen" :title="secret?.title ?? ''" :dismissible="false">
      <p class="text-[15px] text-muted">{{ secret?.hint }}</p>
      <p class="mt-3 select-all break-all rounded-lg bg-paper px-3 py-2 font-mono text-sm" dir="ltr">{{ secret?.value }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="copySecret">{{ t('stores.dev.copy') }}</UiButton>
        <UiButton @click="secret = null">{{ t('stores.dev.savedIt') }}</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="revokeOpen" size="sm" :title="t('stores.dev.revokeTitle', { name: revoking?.name ?? '' })">
      <p class="text-[15px] text-muted">{{ t('stores.dev.revokeBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="revoking = null">{{ t('stores.cancel') }}</UiButton>
        <UiButton variant="danger" @click="revoke">{{ t('stores.dev.revoke') }}</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="removeOpen" size="sm" :title="t('stores.dev.removeTitle')">
      <p class="text-[15px] text-muted">{{ t('stores.dev.removeBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="removing = null">{{ t('stores.cancel') }}</UiButton>
        <UiButton variant="danger" @click="removeHook">{{ t('stores.dev.remove') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
