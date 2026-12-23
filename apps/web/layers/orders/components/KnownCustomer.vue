<script setup lang="ts">
import type { components } from '~/types/api'
import { phoneBody, phoneComplete } from '../utils/orders'

/**
 * Under the phone of a new order (W7): is this number already a customer, and how did their orders go? Looked up once
 * the number is complete; needs the customers list and the right to see phones (a masked search is refused).
 */
type Known = components['schemas']['ContactListItem']
const props = defineProps<{ phone: string }>()
const emit = defineEmits<{ found: [Known | null] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const allowed = computed(() => can('contacts.contacts.view') && can('contacts.pii.view'))
const known = ref<Known | null>(null)
const checked = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let turn = 0
watch(() => [props.phone, allowed.value, session.workspaceId], () => {
  clearTimeout(timer)
  turn++
  known.value = null
  checked.value = false
  if (!allowed.value || !phoneComplete(props.phone)) return void emit('found', null)
  const mine = turn
  timer = setTimeout(async () => {
    try {
      const res = await call(useApi().GET('/contacts', { params: { ...inWorkspace(), query: { phone: phoneBody(props.phone), per_page: 2 } } }))
      if (mine !== turn) return
      // the search is by prefix: only a number that ends the same way is this person
      const digits = phoneBody(props.phone).replace(/\D/g, '').replace(/^0+/, '')
      known.value = res.data?.find((c) => c.phone.endsWith(digits)) ?? null
      checked.value = !res.data?.length
      emit('found', known.value)
    } catch {
      // a courtesy: the order can be made without it
    }
  }, 450)
}, { immediate: true })
onBeforeUnmount(() => { clearTimeout(timer); turn++ })
const facts = computed(() => {
  const v = known.value?.value
  if (!v) return ''
  return [t('create.history.orders', { n: formatNumber(v.orders, locale.value) }, v.orders), v.delivery_success_rate === null ? '' : t('create.history.delivered', { share: formatPercent(v.delivery_success_rate, locale.value, 0) })].filter(Boolean).join(' · ')
})
</script>

<template>
  <div role="status">
    <div v-if="known" class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-card border border-line bg-surface-page px-3 py-2.5">
      <UiAvatar :id="known.id" :name="known.name || '?'" size="sm" />
      <span class="min-w-0 flex-1"><span class="block font-medium"><bdi>{{ known.name ? t('create.known', { name: known.name }) : t('create.knownNoName') }}</bdi></span><span class="block text-caption text-muted">{{ facts }}</span></span>
      <UiChip v-if="known.blocked" tone="bad">{{ t('create.history.blocked') }}</UiChip>
      <UiChip v-if="known.value.refusal_rate" tone="bad">{{ t('create.history.refused', { share: formatPercent(known.value.refusal_rate, locale, 0) }) }}</UiChip>
      <UiChip v-else-if="known.value.refusal_rate === 0" tone="ok">{{ t('create.history.noRefusals') }}</UiChip>
      <NuxtLink :to="`/contacts/${known.id}`" target="_blank" class="relative text-caption font-medium text-indigo hit-44 hover:underline">{{ t('create.profile') }}<span class="sr-only">{{ t('ui.newTab') }}</span></NuxtLink>
    </div>
    <p v-else-if="checked" class="text-caption text-muted">{{ t('create.newCustomer') }}</p>
  </div>
</template>
