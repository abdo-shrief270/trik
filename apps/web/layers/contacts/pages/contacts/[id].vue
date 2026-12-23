<script setup lang="ts">
import { attributePatch, attributeText, attributeValueError, isMasked, manualFlag, shownPhone, type ContactProfile } from '../../utils/customers'

/**
 * A customer's page (W11; #73): who they are, what they are worth (#74), their orders, the team's notes, everything
 * that happened with them (#77), their consent, risk flags (#79), block (#72), conversation and possible duplicate.
 * The team edits the name, email, language and the workspace's custom fields; the phone never changes.
 */
const { t, locale } = useI18n()
const route = useRoute()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const when = useWhen()
const { defs, reload: reloadDefs } = useContactAttributes()

const id = computed(() => String(route.params.id ?? ''))
const timelineKey = ref(0)
const wide = useBreakpoint('lg')

const allowed = computed(() => can('contacts.contacts.view'))
const mayEdit = computed(() => can('contacts.contacts.update') && !session.suspended)
const mayBlock = computed(() => can('contacts.contacts.block') && !session.suspended)
const mayChat = computed(() => can('inbox.conversations.view'))
const { profile, loading, error, load } = useCustomerProfile(() => id.value, () => allowed.value)

const name = computed(() => profile.value?.name || t('contacts.noName'))
useHead({ title: () => `${profile.value ? name.value : t('customers.title')} · ${t('brand.name')}` })

watch([() => session.workspaceId, allowed], () => void reloadDefs(), { immediate: true })

/** A change the team made: the page shows the answer, and the activity reads it again. */
function apply(next: ContactProfile | null) {
  if (!next) return false
  profile.value = next
  timelineKey.value++
  return true
}

/** After a merge this customer may be the one that went into the other: their page is gone, the kept one opens. */
function merged(keeper: string) {
  if (keeper !== id.value) return void navigateTo(`/contacts/${keeper}`, { replace: true })
  void load()
  timelineKey.value++
}

// ---- the team (names in the notes and the activity) ----
const { members, nameOf } = useInboxPeople()
const people = computed(() => members.value.flatMap((m) => (m.user_id && m.name ? [{ id: m.user_id, name: m.name }] : [])))

// ---- the conversation: its tags and who holds it ----
const { conversation, mayTag, saving: tagging, setTags } = useCustomerConversation(() => profile.value?.conversations[0]?.id)
const { tags, reload: reloadTags } = useInboxTags()
const picking = ref(false)
async function applyTags(ids: string[]) {
  picking.value = false
  await setTags(ids)
}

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

// ---- block, flag, merge (the dialogs of W62 and W63) ----
const blocking = ref(false)
const flagging = ref(false)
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
const date = (iso: string | null | undefined) => when(iso) || '—'
</script>

<template>
  <UiFrame :side-label="t('customers.menu')">
    <template #side><CustomersSide current="all" /></template>
    <template #topbar>
      <NuxtLink to="/contacts" class="relative inline-flex items-center gap-1 text-muted hit-44 hover:text-ink"><UiIcon name="arrowStart" :size="14" />{{ t('customers.title') }}</NuxtLink>
      <span class="text-muted max-md:hidden" aria-hidden="true">/</span>
      <h1 class="min-w-0 truncate font-display text-h1 font-bold tracking-[-0.01em] max-md:basis-full max-md:text-h2"><bdi>{{ profile ? name : t('customers.profile.title') }}</bdi></h1>
      <span v-if="profile" class="flex flex-wrap items-center gap-1.5">
        <ContactTierBadge v-if="profile.value" :tier="profile.value.tier" />
        <UiChip v-if="profile.blocked" tone="bad" icon="ban">{{ t('customers.blocked.badge') }}</UiChip>
        <ContactFlagList v-if="profile.flags.length" :flags="profile.flags" compact />
      </span>
      <div v-if="profile" class="ms-auto flex items-center gap-2 max-md:hidden">
        <UiHelp :title="t('customers.title')" :text="t('customers.profile.help')" :href="helpUrl('customers', locale)" />
        <UiButton v-if="mayEdit" size="sm" variant="secondary" data-edit @click="startEdit"><UiIcon name="edit" :size="14" />{{ t('customers.profile.edit') }}</UiButton>
        <UiButton v-if="mayEdit" size="sm" variant="secondary" data-flag @click="flagging = true"><UiIcon name="flag" :size="14" />{{ t(manual ? 'customers.flag.remove' : 'customers.flag.short') }}</UiButton>
        <UiButton v-if="mayBlock" size="sm" :variant="profile.blocked ? 'secondary' : 'danger-quiet'" data-block @click="blocking = true"><UiIcon name="ban" :size="14" />{{ t(profile.blocked ? 'customers.block.undo' : 'customers.block.action') }}</UiButton>
        <UiButton v-if="mayChat && chat" size="sm" :to="`/inbox?c=${chat.id}`"><UiIcon name="chat" :size="14" />{{ t('customers.openChat') }}</UiButton>
      </div>
      <div v-if="profile && (mayEdit || mayBlock)" class="ms-auto flex items-center gap-1 md:hidden">
        <UiButton v-if="mayEdit" icon="edit" variant="ghost" :label="t('customers.profile.edit')" data-edit @click="startEdit" />
        <UiMenu :label="t('customers.more')" placement="end">
          <template #trigger="{ toggle, attrs }"><UiButton icon="more" variant="ghost" :label="t('customers.more')" v-bind="attrs" @click="toggle" /></template>
          <template #default="{ close }">
            <UiMenuItem v-if="mayEdit" icon="flag" @click="close(); flagging = true">{{ t(manual ? 'customers.flag.remove' : 'customers.flag.action') }}</UiMenuItem>
            <UiMenuItem v-if="mayBlock" icon="ban" :tone="profile.blocked ? 'default' : 'danger'" @click="close(); blocking = true">{{ t(profile.blocked ? 'customers.block.undo' : 'customers.block.action') }}</UiMenuItem>
          </template>
        </UiMenu>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !allowed" kind="permission" centered class="m-auto" :title="t('contacts.noAccess.title')" :body="t('contacts.noAccess.body')" />
    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <template v-else-if="error">
      <UiProblemState v-if="error.status === 404" kind="not-found" centered class="m-auto" :title="t('customers.profile.notFoundTitle')" :body="t('customers.profile.notFoundBody')">
        <UiButton to="/contacts" variant="secondary" size="sm">{{ t('customers.profile.backToList') }}</UiButton>
      </UiProblemState>
      <UiErrorState v-else class="m-auto" centered :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" support-to="/support" @retry="load" />
    </template>

    <template v-else-if="!profile">
      <div class="grid gap-4 px-gutter py-4 lg:grid-cols-[minmax(0,1fr)_20rem] desk:grid-cols-[minmax(0,1fr)_21rem]" aria-hidden="true">
        <div class="space-y-4"><UiSkeleton class="h-20 w-full !rounded-card" /><UiSkeleton class="h-72 w-full !rounded-card" /></div>
        <UiSkeleton class="h-80 w-full !rounded-card" />
      </div>
      <p class="sr-only" role="status">{{ t('ui.loading') }}</p>
    </template>

    <template v-else>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-gutter py-3 max-md:border-0">
        <UiAvatar :id="profile.id" :name="name" size="lg" />
        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-x-1.5">
            <bdi dir="ltr" class="font-semibold tabular-nums">{{ shownPhone(profile.phone, formatPhone) }}</bdi>
            <UiButton v-if="!masked" icon="copy" variant="ghost" size="sm" :label="t('customers.profile.copyPhone')" @click="copyPhone" />
            <span v-else class="inline-flex items-center gap-1 text-caption text-muted"><UiIcon name="eyeOff" :size="14" />{{ t('customers.profile.masked') }}</span>
          </p>
          <p class="text-caption text-muted">{{ [conversation?.channel ? t(`customers.channel.${conversation.channel}`) : '', t('customers.profile.since', { when: date(profile.first_seen_at) }), profile.last_seen_at ? t('customers.conversations.last', { when: relativeTime(profile.last_seen_at, locale) }) : t('customers.profile.neverWrote')].filter(Boolean).join(' · ') }}</p>
        </div>
        <div v-if="conversation?.tags?.length || mayTag" class="flex flex-wrap items-center gap-1.5 max-md:basis-full" role="group" :aria-label="t('inbox.tags.label')">
          <InboxTagChip v-for="tag in conversation?.tags" :key="tag.id" :tag="tag" />
          <UiButton v-if="mayTag" size="sm" variant="ghost" :loading="tagging" data-add-tag @click="picking = true"><UiIcon name="plus" :size="14" />{{ t(conversation?.tags?.length ? 'customers.tags.change' : 'customers.tags.add') }}</UiButton>
        </div>
      </div>

      <div class="px-gutter py-4">
        <UiAlert v-if="profile.blocked" tone="danger" icon="ban" class="mb-4" :title="t('customers.blocked.title')">
          {{ t('customers.blocked.body', { when: date(profile.blocked.at) }) }}
          <span v-if="profile.blocked.reason" class="mt-1 block"><bdi>{{ t('customers.blocked.reason', { reason: profile.blocked.reason }) }}</bdi></span>
          <template v-if="mayBlock" #action><UiButton size="sm" variant="secondary" @click="blocking = true">{{ t('customers.block.undo') }}</UiButton></template>
        </UiAlert>

        <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start desk:grid-cols-[minmax(0,1fr)_21rem]">
          <div class="min-w-0 space-y-4">
            <ContactValueStats v-if="profile.value" :value="profile.value" />
            <p v-else class="rounded-card border border-line px-4 py-3 text-muted">{{ t('customers.value.hidden') }}</p>

            <CustomerOrders :contact-id="profile.id" :total="profile.value?.counts.orders ?? null" :phone="masked ? null : profile.phone" />
            <template v-if="wide">
              <CustomerNotes v-if="mayChat && chat" :conversation-id="chat.id" :people="people" @added="timelineKey++" />
              <UiCard :title="t('customers.timeline.title')"><ContactTimeline :contact-id="profile.id" :refresh-key="timelineKey" :members="people" /></UiCard>
            </template>
          </div>

          <div class="min-w-0 space-y-4">
            <UiCard :title="t('customers.profile.details')">
              <template v-if="mayEdit" #actions><button type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" @click="startEdit">{{ t('customers.profile.edit') }}</button></template>
              <dl class="space-y-2.5">
                <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.col.email') }}</dt><dd class="min-w-0 text-end"><bdi v-if="profile.email" dir="ltr" class="break-all">{{ profile.email }}</bdi><span v-else class="text-muted">—</span></dd></div>
                <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.language') }}</dt><dd class="text-end">{{ profile.language ? t(`customers.profile.languages.${profile.language}`) : '—' }}</dd></div>
                <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.firstSeen') }}</dt><dd class="text-end">{{ date(profile.first_seen_at) }}</dd></div>
                <template v-if="profile.value?.first_order_at">
                  <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.value.firstOrderAt') }}</dt><dd class="text-end">{{ date(profile.value.first_order_at) }}</dd></div>
                  <div class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.value.lastOrderAt') }}</dt><dd class="text-end">{{ date(profile.value.last_order_at) }}</dd></div>
                </template>
                <div v-if="nameOf(conversation?.assignee_id)" class="flex items-start justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.owner') }}</dt><dd class="text-end"><bdi>{{ nameOf(conversation?.assignee_id) }}</bdi></dd></div>
                <div v-for="d in defs" :key="d.key" class="flex items-start justify-between gap-3">
                  <dt class="text-muted"><bdi>{{ d.label }}</bdi></dt>
                  <dd class="min-w-0 text-end"><bdi v-if="attributeShown(d.key)" class="break-words">{{ attributeShown(d.key) }}</bdi><span v-else class="text-muted">—</span></dd>
                </div>
              </dl>
              <p v-if="!defs.length && can('contacts.attributes.manage')" class="mt-3 text-caption text-muted">
                {{ t('customers.fields.noneYet') }} <NuxtLink to="/settings/custom-fields" class="font-medium text-indigo hover:underline">{{ t('customers.fields.add') }}</NuxtLink>
              </p>
            </UiCard>

            <div v-if="profile.consent" class="overflow-hidden rounded-card border border-line"><ContactConsent :contact-id="profile.id" class="!border-b-0" /></div>

            <UiCard :title="t('customers.flags.title')">
              <template #help><UiHelp :title="t('customers.flags.title')" :text="t('customers.flags.help')" :href="helpUrl('customer-flags', locale)" /></template>
              <template v-if="mayEdit" #actions><UiButton variant="secondary" size="sm" @click="flagging = true"><UiIcon name="flag" :size="14" />{{ t(manual ? 'customers.flag.remove' : 'customers.flag.action') }}</UiButton></template>
              <ContactFlagList v-if="profile.flags.length" :flags="profile.flags" />
              <p v-else class="text-muted">{{ t('customers.flags.none') }}</p>
            </UiCard>

            <section v-if="mayChat" class="overflow-hidden rounded-card border border-line" :aria-label="t('customers.conversations.title')">
              <h2 class="px-4 pt-3 font-semibold">{{ t('customers.conversations.title') }}</h2>
              <p v-if="!profile.conversations.length" class="px-4 pt-1 pb-3 text-muted">{{ t('customers.conversations.none') }}</p>
              <ul v-else class="divide-y divide-line-soft py-1">
                <li v-for="c in profile.conversations" :key="c.id">
                  <NuxtLink :to="`/inbox?c=${c.id}`" class="block px-4 py-2 hover:bg-surface-hover">
                    <span class="flex items-center gap-2">
                      <UiIcon name="chat" :size="15" class="text-muted" />
                      <span class="min-w-0 flex-1 truncate">{{ t(`customers.conversations.${c.status}`) }}<span v-if="c.id === conversation?.id && nameOf(conversation.assignee_id)" class="text-caption text-muted"> · <bdi>{{ nameOf(conversation.assignee_id) }}</bdi></span></span>
                      <template v-if="c.unread_count"><UiBadge :count="c.unread_count" tone="indigo" /><span class="sr-only">{{ t('customers.conversations.unread') }}</span></template>
                      <span class="text-caption text-muted">{{ sentenceStart(relativeTime(c.last_message_at, locale)) }}</span>
                    </span>
                    <span v-if="c.id === conversation?.id && conversation.last_message?.preview" class="mt-1 block truncate text-caption text-muted"><bdi>{{ conversation.last_message.preview }}</bdi></span>
                  </NuxtLink>
                </li>
              </ul>
            </section>

            <CustomerDuplicate :contact="profile" @merged="merged" />
            <!-- one column: who they are comes before what happened (W11-M) -->
            <template v-if="!wide">
              <CustomerNotes v-if="mayChat && chat" :conversation-id="chat.id" :people="people" @added="timelineKey++" />
              <UiCard :title="t('customers.timeline.title')"><ContactTimeline :contact-id="profile.id" :refresh-key="timelineKey" :members="people" /></UiCard>
            </template>
          </div>
        </div>
      </div>

      <UiBottomBar v-if="!masked || (mayChat && chat)" phone-only :label="t('customers.more')">
        <UiButton v-if="mayChat && chat" size="lg" :to="`/inbox?c=${chat.id}`" class="order-last"><UiIcon name="chat" :size="16" />{{ t('customers.openChat') }}</UiButton>
        <a v-if="!masked" :href="`tel:+${profile.phone.replace(/\D/g, '')}`" class="inline-flex h-11 items-center justify-center gap-1.5 rounded-control border border-outline bg-surface px-4 font-medium"><UiIcon name="call" :size="16" />{{ t('customers.profile.call') }}</a>
      </UiBottomBar>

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

      <TagPicker v-if="mayTag" v-model="picking" :tags="tags" :selected="(conversation?.tags ?? []).map((x) => x.id)" :can-manage="can('inbox.tags.manage')" :busy="tagging" @apply="applyTags" @created="reloadTags" />
      <CustomerBlockDialog v-model="blocking" :contact="profile" @done="apply" />
      <CustomerFlagDialog v-model="flagging" :contact="profile" @done="apply" />
    </template>
  </UiFrame>
</template>
