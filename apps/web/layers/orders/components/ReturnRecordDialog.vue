<script setup lang="ts">
import type { components } from '~/types/api'
import { MAX_RETURN_PHOTOS, RETURN_REASONS, photosOk, returnBody } from '../utils/returns'
import { phoneSearch } from '../../contacts/utils/contacts'

/**
 * Record a return or exchange a customer asked for (#197). Opened from an order it starts with the form; opened from
 * the returns page the delivered order is picked first (the latest ones, or by the customer's phone).
 */
type Order = components['schemas']['Order']
type Return = components['schemas']['ReturnRequest']
const props = withDefaults(defineProps<{ order?: Order | null }>(), { order: null })
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ recorded: [Return | null] }>()
const { t, locale } = useI18n()
const toast = useToast()
const { can } = usePermissions()
const explain = useReturnError()

const chosen = ref<Order | null>(null)
const order = computed(() => props.order ?? chosen.value)
const kind = ref<'return' | 'exchange'>('return')
const reasonCode = ref<(typeof RETURN_REASONS)[number]>('size')
const words = ref('')
const quantities = ref<number[]>([])
const photos = ref<File[]>([])
const photosError = ref(false)
const itemsError = ref(false)
const failure = ref('')

watch(open, (on) => {
  if (!on) return
  chosen.value = null
  kind.value = 'return'
  reasonCode.value = 'size'
  words.value = ''
  photos.value = []
  photosError.value = itemsError.value = false
  failure.value = ''
  phone.value = ''
  allItems()
  if (!props.order) void find()
})
// Everything comes back until someone says otherwise. By the order's id: a live update of the same order (a new object)
// must not tick again what was unticked.
const allItems = () => { quantities.value = (order.value?.items ?? []).map((i) => i.quantity ?? 1) }
watch(() => order.value?.id, allItems, { immediate: true })

// ---- picking the order ----
const phone = ref('')
const found = ref<Order[]>([])
const finding = ref(false)
const findError = ref('')
let turn = 0
async function find() {
  const mine = ++turn
  const s = phoneSearch(phone.value)
  finding.value = true
  findError.value = ''
  try {
    const res = await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { status: 'delivered', per_page: 20, ...(s.state === 'ready' ? { phone: s.phone } : {}) } } }))
    if (mine === turn) found.value = res.data ?? []
  } catch (e) {
    if (mine === turn) { found.value = []; findError.value = explain(e) }
  } finally {
    if (mine === turn) finding.value = false
  }
}

function pick(e: Event) {
  const files = [...((e.target as HTMLInputElement).files ?? [])]
  photosError.value = !photosOk(files)
  photos.value = photosError.value ? [] : files
}
const record = useAttempt(async (key: string, id: string, body: NonNullable<ReturnType<typeof returnBody>>, files: File[]) => {
  const params = { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { order: id } }
  if (!files.length) return (await call(useApi().POST('/orders/{order}/returns', { params, body }))).data ?? null
  return (await call(useApi().POST('/orders/{order}/returns', {
    params,
    body,
    bodySerializer: () => {
      const form = new FormData()
      form.append('kind', body.kind)
      form.append('reason_code', body.reason_code)
      if (body.reason) form.append('reason', body.reason)
      body.items?.forEach((i, n) => { form.append(`items[${n}][title]`, i.title); form.append(`items[${n}][quantity]`, String(i.quantity)) })
      files.forEach((f) => form.append('photos[]', f, f.name))
      return form
    },
  }))).data ?? null
})
async function submit() {
  if (!order.value) return
  const body = returnBody({ kind: kind.value, reason_code: reasonCode.value, reason: words.value, quantities: quantities.value }, order.value.items ?? [])
  itemsError.value = !body
  failure.value = ''
  if (!body || photosError.value) return
  try {
    const done = await record.run(order.value.id, body, photos.value)
    if (done === undefined) return
    toast.success(t('returns.record.done'))
    open.value = false
    emit('recorded', done)
  } catch (e) {
    failure.value = explain(e)
  }
}
const setQuantity = (n: number, to: number) => { quantities.value = quantities.value.map((q, i) => (i === n ? to : q)) }
const kinds = computed(() => (['return', 'exchange'] as const).map((k) => ({ value: k, label: t(`returns.kind.${k}`) })))
const reasons = computed(() => RETURN_REASONS.map((r) => ({ value: r, label: t(`returns.reason.${r}`) })))
const formId = useId() // more than one of these can be in the document
</script>

<template>
  <UiModal v-model="open" :title="order ? t('returns.record.titleFor', { n: orderNo(order.number) }) : t('returns.record.title')" :dismissible="!record.busy.value">
    <template v-if="!order">
      <p class="font-medium">{{ t('returns.record.pick') }}</p>
      <UiSearchField v-if="can('contacts.pii.view')" v-model="phone" class="mt-2" :label="t('returns.record.search')" :placeholder="t('returns.record.search')" :debounce="350" @search="find" />
      <UiSkeletonRows v-if="finding && !found.length" shape="lines" :rows="4" class="mt-3" />
      <UiErrorState v-else-if="findError" compact class="mt-3" :message="findError" @retry="find" />
      <UiEmptyState v-else-if="!found.length" compact class="mt-3" icon="orders" :title="t('returns.record.none')" />
      <ul v-else class="mt-3 max-h-80 divide-y divide-line-soft overflow-y-auto rounded-card border border-line">
        <li v-for="o in found" :key="o.id">
          <button type="button" class="flex min-h-11 w-full items-center gap-3 px-3 py-2 text-start hover:bg-surface-hover" @click="chosen = o">
            <bdi dir="ltr" class="font-semibold text-indigo">#{{ orderNo(o.number) }}</bdi>
            <bdi class="min-w-0 flex-1 truncate">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi>
            <bdi class="text-caption text-muted">{{ formatMoney(o.total, locale) }}</bdi>
          </button>
        </li>
      </ul>
    </template>

    <form v-else :id="formId" class="space-y-4" novalidate @submit.prevent="submit">
      <UiSegmented v-model="kind" :label="t('returns.record.kind')" :options="kinds" />
      <UiSelect v-model="reasonCode" :label="t('returns.record.reason')" :options="reasons" />
      <fieldset v-if="order.items?.length">
        <legend class="font-medium">{{ t('returns.record.items') }}</legend>
        <ul class="mt-1.5 divide-y divide-line-soft rounded-card border border-line">
          <li v-for="(i, n) in order.items" :key="n" class="flex items-center gap-3 px-3 py-2">
            <UiCheckbox class="min-w-0 flex-1" :model-value="(quantities[n] ?? 0) > 0" :label="[i.title, i.variant].filter(Boolean).join(' · ')" @update:model-value="setQuantity(n, $event ? i.quantity ?? 1 : 0)" />
            <QuantityField v-if="(i.quantity ?? 1) > 1" :model-value="quantities[n] ?? 0" :min="0" :max="i.quantity ?? 1" :label="i.title ?? ''" @update:model-value="setQuantity(n, $event)" />
            <bdi v-else dir="ltr" class="text-muted">×1</bdi>
          </li>
        </ul>
        <p v-if="itemsError" role="alert" class="mt-1.5 text-caption text-danger">{{ t('returns.record.itemsNeeded') }}</p>
      </fieldset>
      <UiTextarea v-model="words" dir="auto" :rows="2" :maxlength="500" :label="t('returns.record.words')" />
      <div>
        <label for="return-photos" class="font-medium">{{ t('returns.record.photos') }}</label>
        <input id="return-photos" type="file" multiple accept="image/jpeg,image/png,image/webp" class="mt-1.5 block w-full text-caption" :aria-invalid="photosError || undefined" @change="pick">
        <p v-if="photosError" role="alert" class="mt-1 text-caption text-danger">{{ t('returns.record.photosBad', { n: MAX_RETURN_PHOTOS }) }}</p>
      </div>
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template v-if="order" #footer>
      <UiButton v-if="!props.order" variant="ghost" :disabled="record.busy.value" @click="chosen = null">{{ t('returns.record.another') }}</UiButton>
      <UiButton v-else variant="secondary" :disabled="record.busy.value" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId" :loading="record.busy.value">{{ t('returns.record.save') }}</UiButton>
    </template>
  </UiModal>
</template>
