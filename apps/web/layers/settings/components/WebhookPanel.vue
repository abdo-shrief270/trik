<script setup lang="ts">
import { grouped, hostOf, type Delivery, type Webhook } from '../utils/developers'

/** S28's end panel for a webhook endpoint: its address and events, a test, a new secret, and what was delivered. */
const props = defineProps<{ webhook: Webhook | null; events: string[] }>()
const emit = defineEmits<{ close: []; saved: [webhook: Webhook]; secret: [secret: string]; remove: [webhook: Webhook]; dirty: [boolean] }>()
const { t, te, locale } = useI18n()
const confirm = useConfirm()
const when = useWhen()
const hook = computed(() => props.webhook?.source === 'hook')
const blank = () => ({ url: props.webhook?.url ?? '', description: props.webhook?.description ?? '', events: [...(props.webhook?.events ?? [])].sort() as string[] })
const form = ref(blank())
const original = ref(JSON.stringify(form.value))
const dirty = computed(() => JSON.stringify(form.value) !== original.value)
watch(dirty, (v) => emit('dirty', v))
const groups = computed(() => grouped(props.events))
const toggle = (names: string[], on: boolean) => { form.value.events = [...new Set(on ? [...form.value.events, ...names] : form.value.events.filter((e) => !names.includes(e)))].sort() }
const picked = (names: string[]) => names.filter((n) => form.value.events.includes(n)).length
const errors = reactive<{ url?: string; events?: string }>({})
const problem = ref('')
const { busy, run, message } = useSettingsAction()
const once = inWorkspaceOnce()
const explain = (e: unknown): true => {
  const code = e instanceof ApiError ? e.code : ''
  if (code === 'unsafe-url') errors.url = t('developers.errors.unsafe-url')
  else problem.value = te(`developers.errors.${code}`) ? t(`developers.errors.${code}`) : message(e)
  return true
}
async function save() {
  errors.url = /^https:\/\/[^\s/]+\.[^\s/]+/i.test(form.value.url.trim()) ? undefined : t('developers.errors.unsafe-url')
  errors.events = form.value.events.length ? undefined : t('developers.errors.no-events')
  problem.value = ''
  if (errors.url || errors.events) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    const body = { url: form.value.url.trim(), events: form.value.events, description: form.value.description.trim() || null }
    const res = props.webhook
      ? await call(useApi().PATCH('/developer/webhooks/{subscription}', { params: { ...inWorkspace(), path: { subscription: props.webhook.id } }, body }))
      : await call(useApi().POST('/developer/webhooks', { params: once, body }))
    original.value = JSON.stringify(form.value)
    emit('dirty', false)
    emit('saved', res.data)
  }, t(props.webhook ? 'settingsUi.saved' : 'developers.hookMade'), explain)
}
async function rotate() {
  if (!props.webhook || !(await confirm({ title: t('connect.rotateTitle'), body: t('developers.rotateSecretBody'), confirmLabel: t('connect.rotate'), tone: 'danger' }))) return
  await run('rotate', async () => {
    const res = await call(useApi().POST('/developer/webhooks/{subscription}/rotate-secret', { params: { ...inWorkspace(), path: { subscription: props.webhook!.id } } }))
    if (res.data.secret) emit('secret', res.data.secret)
  }, undefined, explain)
}

// ---- the delivery log
const log = ref<Delivery[]>([])
const next = ref<string | null>(null)
const status = ref('all')
const loading = ref(false)
const failed = ref(false)
async function load(more = false) {
  if (!props.webhook) return
  const wanted = status.value
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/developer/webhooks/{subscription}/deliveries', { params: { ...inWorkspace(), path: { subscription: props.webhook.id }, query: { per_page: 10, ...(wanted === 'all' ? {} : { status: wanted as Delivery['status'] }), ...(more && next.value ? { cursor: next.value } : {}) } } }))
    if (wanted !== status.value) return
    log.value = more ? [...log.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = !more
  } finally {
    loading.value = false
  }
}
watch(status, () => void load(), { immediate: true })
useLive('developer', async () => {
  if (!props.webhook || loading.value) return
  const wanted = status.value
  const res = await call(useApi().GET('/developer/webhooks/{subscription}/deliveries', { params: { ...inWorkspace(), path: { subscription: props.webhook.id }, query: { per_page: 10, ...(wanted === 'all' ? {} : { status: wanted as Delivery['status'] }) } } }))
  if (wanted !== status.value) return
  if (log.value.length <= res.data.length) next.value = res.meta?.next_cursor ?? null
  log.value = firstPageOver(log.value, res.data, !!res.meta?.next_cursor)
}, { gap: 2_000 })
const test = () => run('test', async () => {
  const res = await call(useApi().POST('/developer/webhooks/{subscription}/test', { params: { ...inWorkspaceOnce(), path: { subscription: props.webhook!.id } } }))
  log.value = [res.data, ...log.value]
  setTimeout(() => void load(), 2500)
}, t('developers.testSent'), explain)
const again = (d: Delivery) => run(d.id, async () => {
  await call(useApi().POST('/developer/webhooks/{subscription}/deliveries/{delivery}/replay', { params: { ...inWorkspaceOnce(), path: { subscription: props.webhook!.id, delivery: d.id } } }))
  await load()
}, t('developers.replayed'), explain)
const TONE = { delivered: 'ok', pending: 'warn', failed: 'bad' } as const
const label = (d: Delivery) => (d.status === 'pending' && d.attempts > 0 ? t('developers.retrying') : t(`developers.delivery.${d.status}`))
const detail = (d: Delivery) => [when(d.created_at, true), d.response_status ? `${d.response_status}` : d.error, d.duration_ms != null && d.status === 'delivered' ? t('developers.ms', { n: d.duration_ms }) : '', d.status === 'pending' && d.next_attempt_at ? t('developers.nextTry', { at: when(d.next_attempt_at) }) : ''].filter(Boolean).join(' · ')
</script>

<template>
  <UiEndPanel :title="webhook?.description || (webhook ? hostOf(webhook.url) : t('developers.newHook'))" @close="emit('close')">
    <template v-if="webhook" #subtitle><bdi dir="ltr">{{ hostOf(webhook.url) }}</bdi></template>
    <UiAlert v-if="webhook?.disabled_reason === 'failing'" tone="danger">{{ t('developers.stopped') }}</UiAlert>
    <UiAlert v-else-if="hook" tone="info">{{ t('developers.byKeyHint') }}</UiAlert>
    <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
    <SettingsCard :title="t('developers.endpoint')" :level="3" padded>
      <form id="hook-form" class="flex flex-col gap-3" novalidate @submit.prevent="save">
        <UiInput v-model="form.url" type="url" inputmode="url" dir="ltr" placeholder="https://" :label="t('developers.address')" :hint="t('developers.addressHint')" :error="errors.url" required />
        <UiInput v-model="form.description" :label="t('developers.whatFor')" maxlength="120" dir="auto" />
        <div>
          <p class="text-caption font-medium">{{ t('developers.events') }}</p>
          <p v-if="errors.events" class="text-caption text-danger" role="alert">{{ errors.events }}</p>
          <ul class="mt-2 flex flex-col gap-2.5">
            <li v-for="g in groups" :key="g.group">
              <UiCheckbox :model-value="picked(g.names) === g.names.length" :indeterminate="picked(g.names) > 0 && picked(g.names) < g.names.length" :label="te(`developers.groups.${g.group}`) ? t(`developers.groups.${g.group}`) : g.group" @update:model-value="toggle(g.names, $event)" />
              <ul v-if="picked(g.names) || g.names.length === 1" class="ms-6 mt-1.5 flex flex-col gap-1.5"><li v-for="e in g.names" :key="e"><UiCheckbox :model-value="form.events.includes(e)" :label="e" @update:model-value="toggle([e], $event)" /></li></ul>
            </li>
          </ul>
        </div>
      </form>
      <div v-if="webhook" class="mt-3.5 flex flex-wrap gap-2">
        <UiButton size="sm" variant="secondary" :disabled="!webhook.active" :loading="busy === 'test'" @click="test">{{ t('developers.test') }}</UiButton>
        <UiButton size="sm" variant="secondary" :loading="busy === 'rotate'" @click="rotate">{{ t('connect.rotate') }}</UiButton>
      </div>
    </SettingsCard>
    <SettingsCard v-if="webhook" :title="t('developers.log')" :level="3">
      <template #actions><UiSelect v-model="status" class="w-32" :label="t('settingsUi.status')" hide-label :options="[{ value: 'all', label: t('quickPage.all') }, ...(['delivered', 'pending', 'failed'] as const).map((s) => ({ value: s, label: t(`developers.delivery.${s}`) }))]" /></template>
      <div v-if="loading && !log.length" class="p-4"><UiSkeletonRows :rows="3" /></div>
      <UiErrorState v-else-if="failed" compact :message="t('errors.generic')" @retry="load()" />
      <p v-else-if="!log.length" class="p-4 text-caption text-muted">{{ t('developers.noLog') }}</p>
      <div v-for="d in log" :key="d.id" class="flex items-center gap-2.5 px-4 py-2.5" data-delivery>
        <div class="min-w-0 flex-1"><p class="truncate font-medium" dir="ltr" :class="locale === 'ar' ? 'text-end' : ''">{{ d.event }}</p><p class="text-caption break-words text-muted"><bdi>{{ detail(d) }}</bdi></p></div>
        <UiChip :tone="TONE[d.status]">{{ label(d) }}</UiChip>
        <UiButton icon="refresh" size="sm" variant="ghost" :label="t('developers.sendAgain', { event: d.event })" :disabled="d.status === 'pending' || !webhook.active" :loading="busy === d.id" @click="again(d)" />
      </div>
      <template v-if="log.length" #footer><span class="flex items-center justify-between gap-2"><button v-if="next" type="button" class="relative text-indigo hit-44 hover:underline" :disabled="loading" @click="load(true)">{{ t('developers.more') }}</button><span class="ms-auto">{{ t('developers.kept') }}</span></span></template>
    </SettingsCard>
    <template #footer>
      <UiButton size="sm" type="submit" form="hook-form" :disabled="!!webhook && !dirty" :loading="busy === 'save'">{{ t(webhook ? 'developers.saveHook' : 'developers.addHook') }}</UiButton>
      <UiButton v-if="!webhook" size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-else class="ms-auto" size="sm" variant="danger-quiet" @click="emit('remove', webhook)">{{ t('developers.remove') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
