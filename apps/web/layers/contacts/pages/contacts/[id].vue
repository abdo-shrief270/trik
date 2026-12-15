<script setup lang="ts">
import type { components } from '~/types/api'
import { orderTone } from '../../../inbox/utils/inbox'
import { attributePatch, attributeText, attributeValueError, isMasked, manualFlag, shownPhone, type ContactProfile } from '../../utils/customers'

type Order = components['schemas']['Order']

/**
 * A customer's profile (#73): who they are, what they are worth (#74), their risk flags (#79) and block (#72),
 * their messaging consent, their latest orders and everything that happened with them (#77). The team edits the
 * name, email, language and the workspace's custom fields; the phone never changes.
 */
const { t, locale } = useI18n()
const route = useRoute()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const { defs, reload: reloadDefs } = useContactAttributes()

const id = computed(() => String(route.params.id ?? ''))
const profile = ref<ContactProfile | null>(null)
const loading = ref(true)
const error = ref<ApiError | null>(null)
const timelineKey = ref(0)

const allowed = computed(() => can('contacts.contacts.view'))
const mayEdit = computed(() => can('contacts.contacts.update'))
const mayBlock = computed(() => can('contacts.contacts.block'))
const mayChat = computed(() => can('inbox.conversations.view'))
const mayOrders = computed(() => can('orders.orders.view'))

const name = computed(() => profile.value?.name || t('contacts.noName'))
useHead({ title: () => `${profile.value ? name.value : t('nav.contacts')} · ${t('brand.name')}` })

async function load() {
  if (!allowed.value) return
  loading.value = true
  error.value = null
  const contact = id.value
  try {
    const data = (await call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact } } }))).data
    if (id.value !== contact) return
    profile.value = data
  } catch (e) {
    if (id.value !== contact) return
    profile.value = null
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (id.value === contact) loading.value = false
  }
}
watch([id, () => session.workspaceId, allowed], () => { void load(); void reloadDefs() }, { immediate: true })

/** A change the team made: the page shows the answer, and the activity reads it again. */
function apply(next: ContactProfile | null) {
  if (!next) return false
  profile.value = next
  timelineKey.value++
  return true
}

// ---- the team (names in the activity) and the latest orders ----------------------------------------------------------
const { data: members } = useAsyncData(() => `contact-members:${session.workspaceId}`, async () => {
  try {
    return (await call(useApi().GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } }))).data ?? []
  } catch {
    return []
  }
}, { default: () => [], watch: [() => session.workspaceId] })
const people = computed(() => members.value.map((m) => ({ id: m.user_id, name: m.name })))

const orders = ref<Order[] | null>(null)
const ordersFailed = ref(false)
async function loadOrders() {
  orders.value = null
  ordersFailed.value = false
  if (!mayOrders.value || !id.value) return
  const contact = id.value
  try {
    const res = await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { contact_id: contact, per_page: 5 } } }))
    if (id.value === contact) orders.value = (res.data ?? []).slice(0, 5)
  } catch {
    if (id.value === contact) ordersFailed.value = true
  }
}
watch([id, mayOrders, () => session.workspaceId], loadOrders, { immediate: true })

// ---- phone: copy and call, only for a number shown in full (#85) ------------------------------------------------------
const masked = computed(() => isMasked(profile.value?.phone))
const chat = computed(() => profile.value?.conversations[0] ?? null)
async function copyPhone() {
  try {
    await navigator.clipboard.writeText(`+${profile.value!.phone.replace(/\D/g, '')}`)
    toast.success(t('customers.profile.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}

// ---- edit ----------------------------------------------------------------------------------------------------------------
const editing = ref(false)
const saving = ref(false)
const form = reactive({ name: '', email: '', language: '' as '' | 'ar' | 'en', attributes: {} as Record<string, string> })
const attempted = ref(false)
const failure = ref('')
const emailMasked = computed(() => isMasked(profile.value?.email))
function startEdit() {
  const p = profile.value
  if (!p) return
  form.name = p.name ?? ''
  form.email = emailMasked.value ? '' : p.email ?? ''
  form.language = p.language ?? ''
  form.attributes = Object.fromEntries(defs.value.map((d) => [d.key, attributeText(p.attributes[d.key])]))
  attempted.value = false
  failure.value = ''
  editing.value = true
}
const errors = computed(() => {
  const out: Record<string, string | undefined> = {}
  if (!attempted.value) return out
  if ([...form.name.trim()].length > 255) out.name = t('forms.tooLong')
  const email = form.email.trim()
  if (email && (checkEmail(email) || email.length > 254)) out.email = t('forms.email')
  for (const d of defs.value) {
    const problem = attributeValueError(d, form.attributes[d.key] ?? '')
    if (problem) out[`attr:${d.key}`] = t(`customers.fields.valueErrors.${problem}`)
  }
  return out
})
async function save() {
  const p = profile.value
  attempted.value = true
  await nextTick()
  if (!p || saving.value) return
  if (Object.values(errors.value).some(Boolean)) return void focusFirstInvalid(document.getElementById('contact-form') ?? document)
  const body: { name?: string | null; email?: string | null; language?: 'ar' | 'en' | null; attributes?: Record<string, string | number | null> } = {}
  const nextName = form.name.trim() || null
  if (nextName !== (p.name ?? null)) body.name = nextName
  // a masked email can't be edited by someone who doesn't see it: it is only sent when they typed a new one
  const nextEmail = form.email.trim().toLowerCase() || null
  if (emailMasked.value ? nextEmail !== null : nextEmail !== (p.email ?? null)) body.email = nextEmail
  const nextLanguage = form.language || null
  if (nextLanguage !== (p.language ?? null)) body.language = nextLanguage
  const attributes = attributePatch(defs.value, p.attributes, form.attributes)
  if (attributes) body.attributes = attributes
  if (!Object.keys(body).length) return void (editing.value = false)
  saving.value = true
  failure.value = ''
  try {
    apply((await call(useApi().PATCH('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact: p.id } }, body }))).data)
    editing.value = false
    toast.success(t('customers.profile.saved'))
  } catch (e) {
    failure.value = e instanceof ApiError && e.status === 422 ? t('customers.profile.invalid') : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}

// ---- block and flag --------------------------------------------------------------------------------------------------
const actions = useContactActions(() => profile.value?.id)
const dialogMode = ref<'block' | 'flag'>('block')
const dialogOpen = ref(false)
function ask(mode: 'block' | 'flag') {
  dialogMode.value = mode
  dialogOpen.value = true
}
async function submitDialog(reason: string) {
  if (apply(await (dialogMode.value === 'block' ? actions.block(reason) : actions.flag(reason)))) dialogOpen.value = false
}
async function unblock() {
  apply(await actions.unblock())
}
async function unflag() {
  if (!(await confirm({ title: t('customers.flag.removeTitle'), body: t('customers.flag.removeBody'), confirmLabel: t('customers.flag.remove'), tone: 'danger' }))) return
  apply(await actions.unflag())
}
const manual = computed(() => manualFlag(profile.value?.flags))

const languageOptions = computed(() => [{ value: '', label: t('customers.profile.languageNone') }, { value: 'ar', label: t('customers.profile.languages.ar') }, { value: 'en', label: t('customers.profile.languages.en') }])
const attributeShown = (key: string) => {
  const def = defs.value.find((d) => d.key === key)
  const v = profile.value?.attributes[key]
  if (v === undefined || v === null || v === '') return ''
  if (def?.type === 'date') return formatDate(String(v), locale.value, 'medium') || String(v)
  if (def?.type === 'number' && typeof v === 'number') return formatNumber(v, locale.value, { maximumFractionDigits: 6 })
  return String(v)
}
const date = (iso: string | null | undefined) => formatDate(iso, locale.value, 'medium', timeZone.value) || '—'
</script>

<template>
  <UiPage width="page">
    <template v-if="permsLoaded && !allowed">
      <UiPageHeader :title="t('nav.contacts')" />
      <UiCard><UiEmptyState icon="eyeOff" :title="t('contacts.noAccess.title')" :body="t('contacts.noAccess.body')" /></UiCard>
    </template>

    <template v-else-if="error">
      <UiPageHeader :title="t('customers.profile.title')" back-to="/contacts" :back-label="t('nav.contacts')" />
      <UiCard>
        <UiEmptyState v-if="error.status === 404" icon="user" :title="t('customers.profile.notFoundTitle')" :body="t('customers.profile.notFoundBody')">
          <UiButton to="/contacts" variant="secondary" size="sm">{{ t('customers.profile.backToList') }}</UiButton>
        </UiEmptyState>
        <UiErrorState v-else :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" support-to="/support" @retry="load" />
      </UiCard>
    </template>

    <template v-else-if="!profile">
      <UiPageHeader :title="t('customers.profile.title')" back-to="/contacts" :back-label="t('nav.contacts')" />
      <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]" aria-hidden="true">
        <div class="space-y-6"><UiSkeleton class="h-44 w-full !rounded-card" /><UiSkeleton class="h-72 w-full !rounded-card" /></div>
        <UiSkeleton class="h-80 w-full !rounded-card" />
      </div>
      <p class="sr-only" role="status">{{ t('ui.loading') }}</p>
    </template>

    <template v-else>
      <UiPageHeader :title="name" back-to="/contacts" :back-label="t('nav.contacts')" :help-href="helpUrl('customers', locale)">
        <template #badge>
          <ContactTierBadge v-if="profile.value" :tier="profile.value.tier" />
          <UiBadge v-if="profile.blocked" tone="danger"><UiIcon name="ban" :size="12" />{{ t('customers.blocked.badge') }}</UiBadge>
          <ContactFlagList v-if="profile.flags.length" :flags="profile.flags" compact />
        </template>
        <template #actions>
          <UiButton v-if="mayChat && chat" :to="`/inbox?c=${chat.id}`"><UiIcon name="inbox" :size="16" />{{ t('customers.openChat') }}</UiButton>
          <UiButton v-if="mayEdit" variant="secondary" data-edit @click="startEdit">{{ t('customers.profile.edit') }}</UiButton>
          <UiButton v-if="mayBlock && !profile.blocked" variant="secondary" data-block @click="ask('block')"><UiIcon name="ban" :size="16" />{{ t('customers.block.action') }}</UiButton>
        </template>
        <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-body">
          <bdi dir="ltr" class="font-semibold tabular-nums">{{ shownPhone(profile.phone, formatPhone) }}</bdi>
          <template v-if="!masked">
            <UiButton icon="copy" variant="ghost" size="sm" :label="t('customers.profile.copyPhone')" @click="copyPhone" />
            <a :href="`tel:+${profile.phone.replace(/\D/g, '')}`" class="relative inline-flex h-9 items-center gap-1.5 rounded-control px-2 text-sm font-semibold text-indigo hit-44 hover:bg-ink/5 md:hidden"><UiIcon name="phone" :size="15" />{{ t('customers.profile.call') }}</a>
          </template>
          <span v-else class="inline-flex items-center gap-1 text-caption text-muted"><UiIcon name="eyeOff" :size="14" />{{ t('customers.profile.masked') }}</span>
        </p>
      </UiPageHeader>

      <UiAlert v-if="profile.blocked" tone="danger" icon="ban" class="mb-6" :title="t('customers.blocked.title')">
        {{ t('customers.blocked.body', { when: date(profile.blocked.at) }) }}
        <span v-if="profile.blocked.reason" class="mt-1 block" dir="auto">{{ t('customers.blocked.reason', { reason: profile.blocked.reason }) }}</span>
        <template v-if="mayBlock" #action><UiButton size="sm" variant="secondary" :loading="actions.busy.value === 'unblock'" @click="unblock">{{ t('customers.block.undo') }}</UiButton></template>
      </UiAlert>

      <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start">
        <div class="min-w-0 space-y-6">
          <UiCard :title="t('customers.value.title')" :description="profile.value ? t('customers.value.sub') : undefined">
            <template v-if="profile.value">
              <ContactValueStats :value="profile.value" />
              <p v-if="profile.value.first_order_at" class="mt-3 text-caption text-muted">
                {{ t('customers.value.firstOrder', { when: date(profile.value.first_order_at) }) }} · {{ t('customers.value.lastOrder', { when: date(profile.value.last_order_at) }) }}
              </p>
            </template>
            <p v-else class="text-body text-muted">{{ t('customers.value.hidden') }}</p>
          </UiCard>

          <UiCard v-if="mayOrders" :title="t('customers.orders.title')" flush>
            <template v-if="!masked && orders?.length" #actions>
              <UiButton :to="{ path: '/orders', query: { phone: profile.phone } }" variant="ghost" size="sm">{{ t('customers.orders.all') }}</UiButton>
            </template>
            <p v-if="ordersFailed" class="flex flex-wrap items-center justify-between gap-2 px-5 py-4 sm:px-6 text-body text-muted">{{ t('customers.orders.failed') }}<UiButton variant="secondary" size="sm" @click="loadOrders">{{ t('ui.error.retry') }}</UiButton></p>
            <div v-else-if="orders === null" class="px-5 py-4 sm:px-6"><UiSkeleton class="h-20 w-full" /></div>
            <p v-else-if="!orders.length" class="px-5 py-4 sm:px-6 text-body text-muted">{{ t('customers.orders.none') }}</p>
            <ul v-else class="divide-y divide-line">
              <li v-for="o in orders" :key="o.id">
                <NuxtLink :to="`/orders/${o.id}`" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 sm:px-6 hover:bg-paper">
                  <span class="font-semibold" dir="ltr">#{{ orderNo(o.number) }}</span>
                  <UiBadge :tone="orderTone(o.status)"><BrandMark v-if="o.status === 'confirmed'" tone="ink" :size="18" />{{ t(`order.status.${o.status}`) }}</UiBadge>
                  <span class="flex-1" />
                  <bdi class="font-semibold tabular-nums">{{ formatMoney(o.total, locale) }}</bdi>
                  <span class="text-caption text-muted">{{ date(o.placed_at) }}</span>
                </NuxtLink>
              </li>
            </ul>
          </UiCard>

          <UiCard :title="t('customers.timeline.title')" :description="t('customers.timeline.sub')">
            <ContactTimeline :contact-id="profile.id" :refresh-key="timelineKey" :members="people" />
          </UiCard>
        </div>

        <div class="min-w-0 space-y-6">
          <UiCard :title="t('customers.profile.details')">
            <template v-if="mayEdit" #actions><UiButton variant="ghost" size="sm" @click="startEdit">{{ t('customers.profile.edit') }}</UiButton></template>
            <dl class="space-y-3 text-body">
              <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.col.email') }}</dt><dd class="min-w-0 text-end"><bdi v-if="profile.email" dir="ltr" class="break-all">{{ profile.email }}</bdi><span v-else class="text-muted">—</span></dd></div>
              <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.language') }}</dt><dd class="text-end">{{ profile.language ? t(`customers.profile.languages.${profile.language}`) : '—' }}</dd></div>
              <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.firstSeen') }}</dt><dd class="text-end">{{ date(profile.first_seen_at) }}</dd></div>
              <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.lastSeen') }}</dt><dd class="text-end">{{ profile.last_seen_at ? relativeTime(profile.last_seen_at, locale) : t('customers.profile.neverWrote') }}</dd></div>
              <div v-for="d in defs" :key="d.key" class="flex items-start justify-between gap-3">
                <dt class="text-muted" dir="auto">{{ d.label }}</dt>
                <dd class="min-w-0 text-end"><bdi v-if="attributeShown(d.key)" class="break-words">{{ attributeShown(d.key) }}</bdi><span v-else class="text-muted">—</span></dd>
              </div>
            </dl>
            <p v-if="!defs.length && can('contacts.attributes.manage')" class="mt-4 text-caption text-muted">
              {{ t('customers.fields.noneYet') }} <NuxtLink to="/settings/custom-fields" class="font-semibold text-indigo hover:underline">{{ t('customers.fields.add') }}</NuxtLink>
            </p>
          </UiCard>

          <UiCard :title="t('customers.flags.title')">
            <template #help><UiHelp :title="t('customers.flags.title')" :text="t('customers.flags.help')" :href="helpUrl('customer-flags', locale)" /></template>
            <ContactFlagList v-if="profile.flags.length" :flags="profile.flags">
              <template #default="{ flag }"><UiButton v-if="flag.code === 'manual' && mayEdit" icon="trash" variant="ghost" size="sm" :label="t('customers.flag.remove')" :loading="actions.busy.value === 'unflag'" @click="unflag" /></template>
            </ContactFlagList>
            <p v-else class="text-body text-muted">{{ t('customers.flags.none') }}</p>
            <UiButton v-if="mayEdit && !manual" class="mt-4" variant="secondary" size="sm" data-flag @click="ask('flag')"><UiIcon name="flag" :size="15" />{{ t('customers.flag.action') }}</UiButton>
          </UiCard>

          <UiCard v-if="profile.consent" flush>
            <ContactConsent :contact-id="profile.id" class="!border-b-0" />
          </UiCard>

          <UiCard v-if="mayChat" :title="t('customers.conversations.title')" flush>
            <p v-if="!profile.conversations.length" class="px-5 py-4 sm:px-6 text-body text-muted">{{ t('customers.conversations.none') }}</p>
            <ul v-else class="divide-y divide-line">
              <li v-for="c in profile.conversations" :key="c.id">
                <NuxtLink :to="`/inbox?c=${c.id}`" class="flex items-center gap-3 px-5 py-3 sm:px-6 hover:bg-paper">
                  <UiIcon name="inbox" :size="16" class="text-muted" />
                  <span class="min-w-0 flex-1">
                    <span class="block text-body font-semibold">{{ t(`customers.conversations.${c.status}`) }}</span>
                    <span class="block text-caption text-muted">{{ t('customers.conversations.last', { when: relativeTime(c.last_message_at, locale) }) }}</span>
                  </span>
                  <UiBadge v-if="c.unread_count" :count="c.unread_count" tone="indigo" /><span v-if="c.unread_count" class="sr-only">{{ t('customers.conversations.unread') }}</span>
                  <UiIcon name="chevronRight" :size="16" class="text-muted" />
                </NuxtLink>
              </li>
            </ul>
          </UiCard>
        </div>
      </div>

      <UiModal v-model="editing" :title="t('customers.profile.editTitle')" size="md" :dismissible="!saving">
        <form id="contact-form" class="space-y-4" novalidate @submit.prevent="save">
          <UiInput v-model="form.name" :label="t('contacts.col.name')" :error="errors.name" dir="auto" autocomplete="off" maxlength="255" />
          <UiInput v-model="form.email" type="email" inputmode="email" :label="t('customers.col.email')" :error="errors.email" :hint="emailMasked ? t('customers.profile.emailMasked') : undefined" dir="ltr" autocomplete="off" />
          <UiSelect v-model="form.language" :label="t('customers.profile.language')" :hint="t('customers.profile.languageHint')" :options="languageOptions" />
          <template v-if="defs.length">
            <h3 class="pt-2 text-sm font-semibold text-muted">{{ t('settingsNav.customFields') }}</h3>
            <template v-for="d in defs" :key="d.key">
              <UiSelect v-if="d.type === 'select'" v-model="form.attributes[d.key]!" :label="d.label" :error="errors[`attr:${d.key}`]" :options="[{ value: '', label: t('customers.fields.noValue') }, ...d.options.map((o) => ({ value: o, label: o }))]" />
              <UiDateField v-else-if="d.type === 'date'" v-model="form.attributes[d.key]" :label="d.label" :error="errors[`attr:${d.key}`]" />
              <UiInput v-else v-model="form.attributes[d.key]" :label="d.label" :error="errors[`attr:${d.key}`]" :inputmode="d.type === 'number' ? 'decimal' : undefined" :dir="d.type === 'number' ? 'ltr' : 'auto'" :maxlength="d.type === 'text' ? 500 : 40" autocomplete="off" />
            </template>
          </template>
          <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
        </form>
        <template #footer>
          <UiButton variant="ghost" :disabled="saving" @click="editing = false">{{ t('ui.cancel') }}</UiButton>
          <UiButton type="submit" form="contact-form" :loading="saving">{{ t('customers.profile.save') }}</UiButton>
        </template>
      </UiModal>

      <ContactReasonDialog v-model="dialogOpen" :mode="dialogMode" :name="name" :loading="actions.busy.value === dialogMode" @submit="submitDialog" />
    </template>
  </UiPage>
</template>
