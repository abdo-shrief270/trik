<script setup lang="ts">
import type { components } from '~/types/api'
import type { ContactProfile } from '../utils/customers'

/**
 * The inbox's customer panel (#61): tier, risk flags, value and the block, from one call
 * (GET /inbox/conversations/{id}/customer), with a quick block and the way to the full profile. Renders nothing
 * where the member can't see contacts or the contacts feature is off; the panel then shows what it always did.
 */
const props = defineProps<{ conversationId: string | null | undefined }>()
const emit = defineEmits<{ loaded: [customer: components['schemas']['InboxCustomer'] | null] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()

const profile = ref<ContactProfile | null>(null)
const state = ref<'loading' | 'ready' | 'hidden'>('loading')
const blocking = ref(false)
const actions = useContactActions(() => profile.value?.id)
const mayBlock = computed(() => can('contacts.contacts.block'))

async function load() {
  const conversation = props.conversationId
  profile.value = null
  emit('loaded', null)
  if (!conversation || !can('contacts.contacts.view')) return void (state.value = 'hidden')
  state.value = 'loading'
  const before = { ...lastProblem }
  try {
    const data = (await call(useApi().GET('/inbox/conversations/{conversation}/customer', { params: { ...inWorkspace(), path: { conversation } } }))).data
    if (props.conversationId !== conversation) return
    profile.value = data.contact
    state.value = 'ready'
    emit('loaded', data)
  } catch {
    if (props.conversationId !== conversation) return
    state.value = 'hidden'
    // an older API or a switched-off feature is an answer, not a problem to send along with a support request
    Object.assign(lastProblem, before)
  }
}
watch(() => [props.conversationId, can('contacts.contacts.view')], load, { immediate: true })

async function block(reason: string) {
  const next = await actions.block(reason)
  if (!next) return
  profile.value = next
  blocking.value = false
}
async function unblock() {
  const next = await actions.unblock()
  if (next) profile.value = next
}
</script>

<template>
  <section v-if="state !== 'hidden'" class="space-y-3 border-b border-line p-4 md:p-5" :aria-label="t('customers.panel.title')" data-customer-summary>
    <UiSkeleton v-if="state === 'loading'" class="h-28 w-full" />
    <template v-else-if="profile">
      <UiAlert v-if="profile.blocked" tone="danger" icon="ban" :title="t('customers.blocked.title')">
        {{ t('customers.blocked.panel') }}
        <span v-if="profile.blocked.reason" class="mt-1 block" dir="auto">{{ t('customers.blocked.reason', { reason: profile.blocked.reason }) }}</span>
        <template v-if="mayBlock" #action><UiButton size="sm" variant="secondary" :loading="actions.busy.value === 'unblock'" @click="unblock">{{ t('customers.block.undo') }}</UiButton></template>
      </UiAlert>

      <div v-if="profile.value || profile.flags.length" class="flex flex-wrap items-center gap-1.5">
        <ContactTierBadge v-if="profile.value" :tier="profile.value.tier" />
        <ContactFlagList v-if="profile.flags.length" :flags="profile.flags" compact />
      </div>
      <ContactValueStats v-if="profile.value" :value="profile.value" compact />
      <p v-if="profile.value?.last_order_at" class="text-caption text-muted">{{ t('customers.value.lastOrder', { when: formatDate(profile.value.last_order_at, locale, 'medium') }) }}</p>

      <div class="flex flex-wrap items-center gap-2">
        <UiButton :to="`/contacts/${profile.id}`" variant="secondary" size="sm"><UiIcon name="user" :size="15" />{{ t('customers.panel.profile') }}</UiButton>
        <UiButton v-if="mayBlock && !profile.blocked" variant="ghost" size="sm" data-quick-block @click="blocking = true"><UiIcon name="ban" :size="15" />{{ t('customers.block.action') }}</UiButton>
      </div>
      <ContactReasonDialog v-model="blocking" mode="block" :name="profile.name || t('contacts.noName')" :loading="actions.busy.value === 'block'" @submit="block" />
    </template>
  </section>
</template>
