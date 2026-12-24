<script setup lang="ts">
import { addressBody, addressLooksComplete, draftTotals, addPicked, emptyAddress, phoneBody, validateDraft, type DraftErrors, type DraftItem } from '../../utils/orders'

/**
 * A new order typed by an agent, from a call or a chat (W7). While the phone is typed Trik says whether it is a known
 * customer, and what the refusal risk would be. Needs orders.orders.create.
 */
const { t, locale } = useI18n()
const router = useRouter()
const route = useRoute()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
const { view } = useFeatures()
useHead({ title: () => `${t('create.title')} · ${t('brand.name')}` })

const phone = ref(typeof route.query.phone === 'string' ? route.query.phone : '')
const name = ref(typeof route.query.name === 'string' ? route.query.name : '')
const items = ref<DraftItem[]>([{ title: '', variant: '', quantity: '1', price: '' }])
const shipping = ref('')
const discount = ref('')
const method = ref<'cod' | 'prepaid'>('cod')
const note = ref('')
const address = ref(emptyAddress())
const { currency, currencyKnown } = useWorkspaceSettings()

const errors = ref<DraftErrors>({})
const tried = ref(false)
const saving = ref(false)
const serverError = ref('')

// One key per draft: a retried submit (timeout, double click) can't create the order twice.
// Any edit makes it a different order, so it gets a new key.
let key = crypto.randomUUID()
watch([phone, name, items, shipping, discount, method, note, address], () => {
  key = crypto.randomUUID()
  if (tried.value) errors.value = validateDraft({ phone: phone.value, items: items.value, shipping: shipping.value, discount: discount.value }, currency.value)
}, { deep: true })

const totals = computed(() => draftTotals(items.value, shipping.value, discount.value, method.value, currency.value))
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const err = (k: keyof DraftErrors) => (errors.value[k] ? t(`create.err.${errors.value[k]}`) : undefined)

async function submit() {
  if (saving.value || !currencyKnown.value) return
  tried.value = true
  serverError.value = ''
  errors.value = validateDraft({ phone: phone.value, items: items.value, shipping: shipping.value, discount: discount.value }, currency.value)
  if (Object.keys(errors.value).length) {
    await nextTick()
    return void document.querySelector<HTMLElement>('#new-order [aria-invalid=true]')?.focus()
  }
  saving.value = true
  const a = addressBody(address.value)
  const hasAddress = Object.values(a).some((v) => v !== null)
  try {
    const res = await call(useApi().POST('/orders', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } },
      body: {
        customer_phone: phoneBody(phone.value),
        customer_name: name.value.trim() || null,
        items: items.value.map((i) => ({ title: i.title.trim(), variant: i.variant.trim() || null, ...(i.sku ? { sku: i.sku } : {}), quantity: Number(i.quantity), unit_price: parseMinorUnits(i.price, undefined, currency.value) ?? 0 })),
        shipping: totals.value.shipping,
        discount: totals.value.discount,
        payment_method: method.value,
        note: note.value.trim() || null,
        ...(hasAddress ? { address: a } : {}),
      },
    }))
    toast.success(t('create.done', { n: orderNo(res.data?.number) }))
    await router.push(res.data ? `/orders/${res.data.id}` : '/orders')
  } catch (e) {
    if (e instanceof ApiError) {
      const field = Object.keys(e.problem.errors ?? {})[0]
      serverError.value = field?.startsWith('customer_phone') ? t('create.err.phone') : t(problemMessageKey(e.problem))
    } else {
      serverError.value = t('errors.generic')
    }
  } finally {
    saving.value = false
  }
}

// A known customer's name fills an empty box, never one that was typed, and leaves with the number that brought it.
let filled = ''
function known(c: { name?: string | null } | null) {
  if (filled && name.value === filled) name.value = ''
  filled = ''
  if (c?.name && !name.value.trim()) name.value = filled = c.name
}
const canPick = computed(() => view('chat_commerce') === 'on' && can('commerce.catalog.view'))
const picking = ref(false)
function pick(item: DraftItem) {
  items.value = addPicked(items.value, item)
  toast.success(t('create.picked', { name: [item.title, item.variant].filter(Boolean).join(' · ') }))
}
</script>

<template>
  <UiFrame>
    <template #topbar>
      <NuxtLink to="/orders" class="relative inline-flex items-center gap-1 text-muted hit-44 hover:text-ink"><UiIcon name="arrowStart" :size="14" />{{ t('nav.orders') }}</NuxtLink>
      <span class="text-muted" aria-hidden="true">/</span>
      <h1 class="font-display text-h1 font-bold">{{ t('create.title') }}</h1>
      <div class="ms-auto flex items-center gap-2">
        <a :href="helpUrl('orders', locale)" target="_blank" rel="noopener" class="relative inline-flex items-center gap-1.5 text-caption font-medium hit-44 hover:text-indigo"><UiIcon name="help" :size="14" />{{ t('create.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
        <UiButton to="/orders" size="sm" variant="secondary" class="max-md:hidden">{{ t('ui.cancel') }}</UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !can('orders.orders.create')" kind="permission" centered class="m-gutter" :title="t('create.denied')"><UiButton to="/orders" size="sm" variant="secondary">{{ t('orders.back') }}</UiButton></UiProblemState>

    <form v-else id="new-order" class="flex flex-1 flex-col bg-surface-page" novalidate @submit.prevent="submit">
      <div class="mx-auto grid w-full max-w-[75rem] flex-1 content-start items-start gap-3 px-gutter py-4 md:gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] desk:grid-cols-[minmax(0,1fr)_23.75rem]">
        <div class="flex min-w-0 flex-col gap-3 md:gap-4">
          <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="new-customer">
            <h2 id="new-customer" class="flex flex-wrap items-baseline gap-x-2 text-title font-semibold">{{ t('inbox.customer') }}<span class="text-caption font-normal text-muted">{{ t('create.customerSub') }}</span></h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
              <UiInput v-model="phone" type="tel" dir="ltr" autocomplete="off" required :label="t('create.phone')" :hint="t('create.phoneHint')" :error="err('phone')" />
              <UiInput v-model="name" dir="auto" autocomplete="off" :label="t('create.name')" />
            </div>
            <KnownCustomer class="mt-3 empty:hidden" :phone="phone" @found="known" />
          </section>

          <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="new-items">
            <h2 id="new-items" class="text-title font-semibold">{{ t('orders.items') }}</h2>
            <OrderItemsEditor v-model="items" :errors="errors" class="mt-3">
              <template v-if="canPick" #actions><UiButton variant="secondary" size="sm" aria-haspopup="dialog" @click="picking = true"><UiIcon name="box" :size="14" />{{ t('create.pick') }}</UiButton></template>
            </OrderItemsEditor>
          </section>

          <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="new-address">
            <h2 id="new-address" class="flex flex-wrap items-baseline gap-x-2 text-title font-semibold">{{ t('order.address') }}<span class="text-caption font-normal text-muted">{{ t('create.optional') }} {{ t('create.addressSub') }}</span></h2>
            <div class="mt-3">
              <AddressFields v-model="address" wide />
              <p v-if="tried && !addressLooksComplete(address)" class="mt-3 text-caption text-warning">{{ t('create.addressLater') }}</p>
            </div>
          </section>
        </div>

        <div class="flex min-w-0 flex-col gap-3 md:gap-4 lg:sticky lg:top-4">
          <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="new-payment">
            <h2 id="new-payment" class="text-title font-semibold">{{ t('create.payment') }}</h2>
            <fieldset class="mt-3 grid grid-cols-2 gap-2">
              <legend class="sr-only">{{ t('create.payment') }}</legend>
              <label v-for="m in (['cod', 'prepaid'] as const)" :key="m" class="flex min-h-9 cursor-pointer items-center gap-2 rounded-control border px-2.5 py-1.5 transition-colors duration-fast max-md:min-h-11" :class="method === m ? 'border-indigo bg-surface-selected font-medium' : 'border-outline hover:bg-surface-hover'">
                <input v-model="method" type="radio" name="payment" :value="m" class="accent-indigo">{{ m === 'cod' ? t('order.cod') : t('board.prepaid') }}
              </label>
            </fieldset>
            <div class="mt-3 grid grid-cols-2 gap-2.5">
              <UiInput v-model="shipping" dir="ltr" inputmode="decimal" :suffix="currency" :disabled="!currencyKnown" :label="t('orders.shipping')" :error="err('shipping')" />
              <UiInput v-model="discount" dir="ltr" inputmode="decimal" :suffix="currency" :disabled="!currencyKnown" :label="t('orders.discount')" :error="err('discount')" />
            </div>
            <dl class="mt-3 space-y-1.5 border-t border-line-soft pt-3">
              <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.subtotal') }}</dt><dd><bdi>{{ money(totals.subtotal) }}</bdi></dd></div>
              <div v-if="totals.shipping" class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.shipping') }}</dt><dd><bdi>{{ money(totals.shipping) }}</bdi></dd></div>
              <div v-if="totals.discount" class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.discount') }}</dt><dd dir="ltr">−<bdi>{{ money(totals.discount) }}</bdi></dd></div>
              <div class="flex justify-between gap-3 font-semibold"><dt>{{ t('order.total') }}</dt><dd><bdi>{{ money(totals.total) }}</bdi></dd></div>
              <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('order.cod') }}</dt><dd><bdi>{{ money(totals.cod) }}</bdi></dd></div>
            </dl>
          </section>

          <RiskEstimate :phone="phone" :total="totals.total" :method="method" :address="address" />

          <section class="rounded-card border border-line bg-surface p-4"><UiTextarea v-model="note" dir="auto" :rows="3" :maxlength="2000" :label="t('orders.note')" :hint="t('create.noteHint')" /></section>

          <UiAlert v-if="serverError" tone="danger" live="assertive">{{ serverError }}</UiAlert>
          <p v-else-if="tried && Object.keys(errors).length" role="alert" class="text-danger">{{ t('create.fixErrors') }}</p>
          <div class="max-md:hidden">
            <UiButton type="submit" size="lg" block :disabled="!currencyKnown" :loading="saving">{{ t('create.submit') }}</UiButton>
            <p class="mt-2 text-center text-caption text-muted">{{ t('create.joins') }}</p>
          </div>
        </div>
      </div>
      <UiBottomBar :label="t('create.title')" phone-only><UiButton type="submit" size="lg" :disabled="!currencyKnown" :loading="saving">{{ t('create.submitTotal', { total: money(totals.total) }) }}</UiButton></UiBottomBar>
    </form>
    <ProductPicker v-model="picking" @pick="pick" />
  </UiFrame>
</template>
